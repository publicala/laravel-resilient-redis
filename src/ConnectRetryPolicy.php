<?php

declare(strict_types=1);

namespace Publicala\ResilientRedis;

use Throwable;

/**
 * Decides whether a failed connect gets another attempt, and when.
 */
final readonly class ConnectRetryPolicy
{
    public const int DEFAULT_RETRIES = 2;

    public const float DEFAULT_WINDOW_SECONDS = 6.0;

    /**
     * Fast transient failures usually end within milliseconds. One that took
     * longer is a stall, which another attempt would only repeat.
     */
    public const float FAST_FAILURE_MILLISECONDS = 1000.0;

    private const int BACKOFF_BASE_MILLISECONDS = 100;

    private const int BACKOFF_CAP_MILLISECONDS = 1000;

    public function __construct(
        public int $retries,
        public float $windowMilliseconds,
        public float $timeoutMilliseconds = 0.0,
        public bool $retriesTimeouts = false,
    ) {}

    /**
     * Read the policy from the merged connection config, where redis.options and a connection's own options override its top-level keys.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        return new self(
            retries: max(0, (int) ($config['connect_retries'] ?? self::DEFAULT_RETRIES)),
            windowMilliseconds: max(0.0, (float) ($config['connect_retry_window'] ?? self::DEFAULT_WINDOW_SECONDS)) * 1000,
            timeoutMilliseconds: max(0.0, (float) ($config['timeout'] ?? 0.0)) * 1000,
            retriesTimeouts: filter_var($config['connect_retry_timeouts'] ?? false, FILTER_VALIDATE_BOOLEAN),
        );
    }

    /**
     * The reason to retry a failed attempt, or null when the failure is final.
     *
     * @param  bool  $timedOutRecently  whether an earlier attempt of this connect timed out, or a process sharing the cooldown spent its timeout retry on the same server within the last minute
     */
    public function retryReason(int $attempt, Throwable $e, float $attemptMilliseconds, bool $timedOutRecently = false): ?string
    {
        if ($attempt > $this->retries) {
            return null;
        }

        // A timeout once in a while is a lost packet or a busy moment, which a fresh attempt gets past. One that follows
        // another meets a server or network that is down, where a retry only doubles the wait. A connect with no timeout
        // of its own waits for default_socket_timeout, too long to wait twice. The connection opts in.
        if (Failure::isTimeout($e)) {
            return $this->retriesTimeouts && ! $timedOutRecently && $this->timeoutMilliseconds > 0.0 ? Failure::TIMED_OUT : null;
        }

        $reason = Failure::retryableConnectReason($e);

        // A resolver that times out takes its own timeout to fail, so a DNS failure is retried at any duration.
        if ($reason === Failure::TEMPORARY_DNS || $attemptMilliseconds < self::FAST_FAILURE_MILLISECONDS) {
            return $reason;
        }

        // A silent pooled socket stalls the liveness check until read_timeout. The retry connects without the pool,
        // so it cannot meet another one, and a connect waits out one read_timeout this way at most.
        if (Failure::isStalePooledSocket($e)) {
            return Failure::STALE_POOLED_SOCKET;
        }

        return null;
    }

    /**
     * A random wait within an exponentially growing window, so workers that lost the server together do not reconnect in lockstep.
     */
    public function backoffMilliseconds(int $attempt): int
    {
        return random_int(
            self::BACKOFF_BASE_MILLISECONDS,
            min(self::BACKOFF_CAP_MILLISECONDS, self::BACKOFF_BASE_MILLISECONDS * 2 ** $attempt),
        );
    }

    /**
     * Whether an attempt, retried for this reason, may start this many milliseconds after the first one began.
     * A retry after a timeout may wait out the whole timeout again, so it must be able to end within the window.
     */
    public function allowsAttemptAt(float $elapsedMilliseconds, ?string $reason = null): bool
    {
        $longestAttempt = $reason === Failure::TIMED_OUT ? $this->timeoutMilliseconds : 0.0;

        return $elapsedMilliseconds + $longestAttempt < $this->windowMilliseconds;
    }
}
