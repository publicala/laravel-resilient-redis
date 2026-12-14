<?php

declare(strict_types=1);

namespace Publicala\ResilientRedis;

use Closure;
use Illuminate\Support\Facades\File;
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
     * Whether the retry was spent on the server within the last minute, and no connect to it succeeded since.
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

            // Through a link in the path, the delete would remove a file elsewhere, so the directory must be the private one.
            if ($marker !== null && $this->isRegularFile($marker) && $this->privateDirectory(create: false) !== null) {
                File::delete($path);
            }
        });
    }

    /**
     * The marker directory, when the effective user owns it, nobody else can enter it, it is no link, and it sits in a
     * parent where nobody else can replace it. Null otherwise, or when it cannot be created.
     */
    private function privateDirectory(bool $create): ?string
    {
        $directory = $this->directoryPath();
        $stat = $this->stat($directory);

        // Another process may create it first, so it is checked however it came to exist.
        if ($stat === null && $create) {
            @mkdir($directory, 0700);
            $stat = $this->stat($directory);
        }

        $parent = $stat === null ? false : @stat(dirname($directory));

        return $stat !== null
            && ($stat['mode'] & 0077) === 0
            && $stat['uid'] === $this->effectiveUser()
            && $parent !== false
            && (($parent['mode'] & 0002) === 0 || ($parent['mode'] & 01000) !== 0)
                ? $directory
                : null;
    }

    private function directoryPath(): string
    {
        return $this->directory ?? sys_get_temp_dir().'/laravel-resilient-redis-'.$this->effectiveUser();
    }

    /**
     * The user this process runs as. Without the posix extension, the owner of the running script, which a directory
     * created by another user then fails to match, so sharing turns off rather than trusting it.
     */
    private function effectiveUser(): int
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : (int) getmyuid();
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
