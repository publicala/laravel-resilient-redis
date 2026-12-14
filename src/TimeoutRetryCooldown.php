<?php

declare(strict_types=1);

namespace Publicala\ResilientRedis;

/**
 * Remembers the servers a connect spent its timeout retry on, so the next connect that times out on one of them
 * within a minute gives up after one attempt. A long-running process then pays the extra attempt at most once a
 * minute while a server stays down, not once per connect.
 */
final class TimeoutRetryCooldown
{
    /**
     * How long, in milliseconds, a timed-out attempt is not retried after the retry was spent on the same server.
     */
    public const float MILLISECONDS = 60_000.0;

    /**
     * When this process last spent a timeout retry on each server (its endpoint and port), or gave up on a connect to it
     * that timed out, on the connector's clock. Static, so a queue worker or an Octane worker keeps it across the
     * containers it boots. PHP-FPM clears it with each request.
     *
     * @var array<string, float>
     */
    private static array $spentAt = [];

    /**
     * Whether the retry was spent on the server within the last minute, and no connect to it succeeded since.
     */
    public function spentRecently(string $server, float $now): bool
    {
        $this->forgetExpired($now);

        return isset(self::$spentAt[$server]);
    }

    public function spend(string $server, float $now): void
    {
        self::$spentAt[$server] = $now;
    }

    /**
     * Forget the server, which answers again, so its next timeout is a fresh one.
     */
    public function clear(string $server, float $now): void
    {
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
}
