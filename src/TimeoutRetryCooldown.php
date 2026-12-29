<?php

declare(strict_types=1);

namespace Publicala\ResilientRedis;

use Closure;
use Throwable;

/**
 * Remembers the servers a connect spent its timeout retry on, so the next connect that times out on one of them
 * within a minute gives up after one attempt. A long-running process then pays the extra attempt at most once a
 * minute while a server stays down, not once per connect.
 *
 * A connection that turns the timeout retry on also shares that memory with the PHP processes that run as the same
 * user and see the same temporary directory, through an empty file per server whose modification time is the spend.
 * PHP-FPM clears the process's own memory with each request, so without the file every request would pay the retry.
 */
final class TimeoutRetryCooldown
{
    /**
     * How long, in milliseconds, a timed-out attempt is not retried after the retry was spent on the same server.
     */
    public const float MILLISECONDS = 60_000.0;

    /**
     * The file's time has a resolution of a second, so a marker counts for the whole second it was written in and the
     * minute after it, between 60 and 61 seconds.
     */
    private const int MARKER_SECONDS = 60;

    /**
     * When this process last spent a timeout retry on each server (its endpoint and port), or gave up on a connect to it
     * that timed out, on the connector's clock. Static, so a queue worker or an Octane worker keeps it across the
     * containers it boots. PHP-FPM clears it with each request.
     *
     * @var array<string, float>
     */
    private static array $spentAt = [];

    /**
     * @param  string|null  $directory  Where the markers live, which the cooldown creates when absent. Null is a directory
     *                                  of the effective user's own in sys_get_temp_dir().
     * @param  (Closure(): int)|null  $wallClock  Seconds since the Unix epoch, which every process reads alike.
     */
    public function __construct(
        private readonly ?string $directory = null,
        private readonly ?Closure $wallClock = null,
    ) {}

    /**
     * Whether this process spent the retry on the server within the last minute and none of its connects to it succeeded
     * since, or the server's file says a process sharing the cooldown did and no connect removed the file.
     */
    public function spentRecently(string $server, float $now, bool $shared): bool
    {
        $this->forgetExpired($now);

        return isset(self::$spentAt[$server]) || ($shared && $this->markerIsRecent($server));
    }

    public function spend(string $server, float $now, bool $shared): void
    {
        self::$spentAt[$server] = $now;

        if ($shared) {
            $this->writeMarker($server);
        }
    }

    /**
     * Forget the server, which answers again, so its next timeout is a fresh one.
     */
    public function clear(string $server, float $now, bool $shared): void
    {
        if ($shared) {
            $this->removeMarker($server);
        }

        if (self::$spentAt === []) {
            return;
        }

        unset(self::$spentAt[$server]);
        $this->forgetExpired($now);
    }

    /**
     * Drop the servers whose minute ran out, so a worker that met many of them does not keep them all.
     */
    private function forgetExpired(float $now): void
    {
        self::$spentAt = array_filter(self::$spentAt, fn (float $spentAt): bool => $now - $spentAt < self::MILLISECONDS);
    }

    private function markerIsRecent(string $server): bool
    {
        return $this->quietly(false, function () use ($server): bool {
            $directory = $this->privateDirectory(create: false);
            $marker = $directory === null ? null : $this->stat($this->markerPath($directory, $server));

            if ($marker === null || ! $this->isRegularFile($marker)) {
                return false;
            }

            // A marker from the future is a clock that went back, which would otherwise hold the retry back for as long.
            $age = $this->wallNow() - $marker['mtime'];

            return $age >= 0 && $age <= self::MARKER_SECONDS;
        });
    }

    private function writeMarker(string $server): void
    {
        $this->quietly(null, function () use ($server): void {
            $directory = $this->privateDirectory(create: true);

            if ($directory === null) {
                return;
            }

            $path = $this->markerPath($directory, $server);
            $marker = $this->stat($path);

            // touch() follows a link, and nothing here writes anything but a plain file.
            if ($marker === null || $this->isRegularFile($marker)) {
                @touch($path, $this->wallNow());
            }
        });
    }

    private function removeMarker(string $server): void
    {
        $this->quietly(null, function () use ($server): void {
            $path = $this->markerPath($this->directoryPath(), $server);

            // A connect that succeeds usually finds no marker, and this lookup is all it pays.
            $marker = $this->stat($path);

            // Through a link in the path, unlink() would remove a file elsewhere, so the directory must be the private one.
            // The cooldown runs inside a connect, which needs no application container, so it does not go through a facade.
            if ($marker !== null && $this->isRegularFile($marker) && $this->privateDirectory(create: false) !== null) {
                @unlink($path);
            }
        });
    }

    /**
     * The marker directory, when it is a directory (not a link to one) that the effective user owns and nobody else can
     * enter, in a parent where nobody but that user or root can rename it. Null otherwise, or when it cannot be created.
     */
    private function privateDirectory(bool $create): ?string
    {
        $directory = $this->directoryPath();
        $user = $this->effectiveUser();
        $parent = @stat(dirname($directory));

        // Whoever can write to the parent can swap the directory for another, unless the sticky bit leaves that to the
        // directory's owner and the parent's, which must be trusted then too.
        $parentIsSafe = $parent !== false
            && in_array($parent['uid'], [0, $user], true)
            && (($parent['mode'] & 0022) === 0 || ($parent['mode'] & 01000) !== 0);

        $stat = $this->stat($directory);

        // Another process may create it first, so it is checked however it came to exist.
        if ($stat === null && $create && $parentIsSafe && $user !== null) {
            @mkdir($directory, 0700);
            $stat = $this->stat($directory);
        }

        return $parentIsSafe
            && $stat !== null
            && ($stat['mode'] & 0170000) === 0040000
            && ($stat['mode'] & 0077) === 0
            && $stat['uid'] === $user
                ? $directory
                : null;
    }

    /**
     * Without its trailing slash, which would make lstat() follow a link at the end of the path.
     */
    private function directoryPath(): string
    {
        return $this->directory !== null ? mb_rtrim($this->directory, '/') : sys_get_temp_dir().'/laravel-resilient-redis-'.$this->effectiveUser();
    }

    /**
     * The user this process runs as, or null without the posix extension, which no directory's owner matches, so the
     * cooldown is not shared.
     */
    private function effectiveUser(): ?int
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : null;
    }

    private function markerPath(string $directory, string $server): string
    {
        return $directory.'/'.hash('xxh128', $server);
    }

    /**
     * The file's own status, never a link's target, read past PHP's stat cache, which another process's write leaves stale.
     *
     * @return array<int|string, int>|null
     */
    private function stat(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return $stat === false ? null : $stat;
    }

    /**
     * @param  array<int|string, int>  $stat
     */
    private function isRegularFile(array $stat): bool
    {
        return ($stat['mode'] & 0170000) === 0100000;
    }

    private function wallNow(): int
    {
        return $this->wallClock instanceof Closure ? ($this->wallClock)() : time();
    }

    /**
     * Run a filesystem step whose failure only costs the sharing, never the connect.
     *
     * @template T
     *
     * @param  T  $fallback
     * @param  Closure(): T  $step
     * @return T
     */
    private function quietly(mixed $fallback, Closure $step): mixed
    {
        try {
            return $step();
        } catch (Throwable) {
            return $fallback;
        }
    }
}
