<?php

declare(strict_types=1);

namespace Publicala\ResilientRedis;

use Closure;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use Illuminate\Support\Arr;
use Illuminate\Support\Sleep;
use Publicala\ResilientRedis\Events\ConnectFailed;
use Publicala\ResilientRedis\Events\ConnectRecovered;
use Redis;
use ReflectionClass;
use Throwable;

/**
 * A phpredis connector that retries a connect which fails fast, the way a
 * dropped pooled socket or a reset TLS handshake does, and, when the
 * connection opts in, one that times out once. createClient() makes every
 * connect: the first one, and each reconnect after a connection loses the
 * server.
 */
final class ResilientPhpRedisConnector extends PhpRedisConnector
{
    /**
     * The connect timeout, in seconds, for a connection that sets none. Without
     * one a connect to an unreachable host waits for default_socket_timeout.
     */
    public const float DEFAULT_TIMEOUT = 2.0;

    /**
     * The read timeout, in seconds, for the AUTH phpredis may send while it closes a failed attempt's socket.
     */
    private const float CLOSE_READ_TIMEOUT = 0.1;

    /**
     * How long, in milliseconds, a timed-out attempt is not retried after this process spent its timeout retry on the same
     * server. A long-running process then pays one extra attempt a minute while the server is down, not one per connect.
     */
    private const float TIMEOUT_COOLDOWN_MILLISECONDS = 60_000.0;

    /**
     * The shortest read timeout, in seconds, a retry after a timeout gives its setup replies, so a retry that starts at the
     * end of the window still gets an answer from a healthy server.
     */
    private const float MINIMUM_SETUP_READ_TIMEOUT = 0.1;

    /**
     * When this process last spent a timeout retry on each server (its endpoint and port), or gave up on a connect to it
     * that timed out, on the connector's clock. Static, so a queue worker or an Octane worker keeps it across the
     * containers it boots. PHP-FPM clears it with each request.
     *
     * @var array<string, float>
     */
    private static array $timeoutRetrySpentAt = [];

    /**
     * When the setup replies (AUTH, SELECT, CLIENT SETNAME) of the attempt in progress must have arrived, on the
     * connector's clock, or null when they get the connection's read timeout.
     */
    private ?float $setupDeadline = null;

    /**
     * The read timeout the attempt in progress had before the setup deadline shortened it.
     */
    private ?float $readTimeoutBeforeSetupDeadline = null;

    /**
     * The client the attempt in progress connects, which Laravel's createClient() does not hand back when it throws.
     */
    private ?Redis $connecting = null;

    /**
     * @param  bool  $recoverLostConnections  Return connections that rebuild a lost client and retry reads, in place of Laravel's own recovery.
     * @param  (Closure(object): void)|null  $report
     * @param  (Closure(): float)|null  $clock  Milliseconds on a monotonic clock.
     */
    public function __construct(
        private readonly bool $recoverLostConnections = false,
        private readonly ?Closure $report = null,
        private readonly ?Closure $clock = null,
    ) {}

    /**
     * Whether this Laravel version rebuilds a lost connection and retries reads on its own (13.28 and later),
     * which the package's recovery replaces while it is on.
     */
    public static function frameworkRecoversLostConnections(): bool
    {
        return (new ReflectionClass(PhpRedisConnection::class))->hasMethod('isRetryable');
    }

    /**
     * Whether phpredis pools persistent sockets. With pooling off, PHP shares one persistent stream between the clients
     * that name the same persistent_id, so a client may not close it.
     */
    public static function poolsPersistentSockets(): bool
    {
        return (int) ini_get('redis.pconnect.pooling_enabled') === 1;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $options
     */
    public function connect(array $config, array $options): PhpRedisConnection
    {
        $formattedOptions = Arr::pull($config, 'options', []);

        if (isset($config['prefix'])) {
            $formattedOptions['prefix'] = $config['prefix'];
        }

        // The connection rebuilds through the same closure, and asks for a socket of its own when it cannot close the old one.
        /** @param array<string, mixed> $overrides */
        $connector = fn (array $overrides = []): Redis => $this->createClient(array_merge($config, $options, $formattedOptions, $overrides));

        // persistent may sit on the connection, in its options or in the global redis.options, as createClient() reads it.
        $persistent = (bool) (array_merge($config, $options, $formattedOptions)['persistent'] ?? false);

        // From 13.47, the parent's connect() calls the connector again after a lost connection, which would repeat every
        // attempt createClient() makes.
        return $this->recoverLostConnections
            ? new ResilientPhpRedisConnection($connector(), $connector, $config, $this->report, $persistent)
            : new PhpRedisConnection($connector(), $connector, $config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function createClient(array $config): Redis
    {
        $config['timeout'] ??= self::DEFAULT_TIMEOUT;
        $policy = ConnectRetryPolicy::fromConfig($config);
        $firstAttemptAt = $this->now();
        $lastFailure = null;
        $lastFailedAfter = 0.0;
        $lastReason = null;
        $timedOut = false;
        $attemptConfig = $config;

        for ($attempt = 1; ; $attempt++) {
            $attemptStartedAt = $this->now();

            // A sleep can overrun its delay, so every retry checks the window at the moment it starts.
            if ($lastFailure instanceof Throwable && ! $policy->allowsAttemptAt($attemptStartedAt - $firstAttemptAt, $lastReason)) {
                $this->giveUp($lastFailure, $config, $attempt - 1, $attemptStartedAt - $firstAttemptAt, $lastFailedAfter, $timedOut);
            }

            // Once this connect met a timeout, an attempt waits for its setup replies only for what is left of the window.
            $this->setupDeadline = $timedOut ? $firstAttemptAt + $policy->windowMilliseconds : null;

            try {
                // Laravel gives the client its configured read timeout back before CLIENT SETNAME, so an attempt held to the
                // window sends that command itself.
                $client = parent::createClient($this->setupDeadline === null ? $attemptConfig : Arr::except($attemptConfig, 'name'));
                $this->finishSetup($client, $attemptConfig);
            } catch (Throwable $e) {
                $failedAfter = $this->now() - $attemptStartedAt;
                $this->closeFailedClient((bool) ($attemptConfig['persistent'] ?? false));

                // A timeout follows one when this connect met one before, or the process spent its timeout retry on the server.
                $timedOutBefore = $timedOut || (Failure::isTimeout($e) && $this->spentTimeoutRetryRecently($config));
                $reason = $policy->retryReason($attempt, $e, $failedAfter, $timedOutBefore);
                $delay = $reason === null ? null : $policy->backoffMilliseconds($attempt);
                $timedOut = $timedOut || Failure::isTimeout($e);

                if ($delay === null || ! $policy->allowsAttemptAt($this->now() - $firstAttemptAt + $delay, $reason)) {
                    $this->giveUp($e, $config, $attempt, $this->now() - $firstAttemptAt, $failedAfter, $timedOut);
                }

                // Spent before the wait, so a connect to the same server that starts meanwhile finds it spent.
                if ($reason === Failure::TIMED_OUT) {
                    $this->spendTimeoutRetry($config);
                }

                Sleep::for($delay)->milliseconds();

                $lastFailure = $e;
                $lastFailedAfter = $failedAfter;
                $lastReason = $reason;

                // The pool hands out its oldest socket first, and a server that dropped one silently usually dropped
                // the others with it, so a retry after a failed liveness check, fast or slow, opens a socket of its own.
                // It closes when the client is destroyed.
                if (Failure::isStalePooledSocket($e)) {
                    $attemptConfig['persistent'] = false;
                }

                continue;
            } finally {
                // The connector outlives its clients, and holding one would keep a pooled socket from its pool.
                $this->connecting = null;
                $this->setupDeadline = null;
                $this->readTimeoutBeforeSetupDeadline = null;
            }

            $this->reapplyNativeRetryOptions($client, $config);

            // The server answers again, so its next timeout is a fresh one.
            if (self::$timeoutRetrySpentAt !== []) {
                unset(self::$timeoutRetrySpentAt[$this->server($config)]);
                $this->forgetExpiredTimeoutRetries();
            }

            if ($lastReason !== null && $this->report instanceof Closure) {
                ($this->report)(new ConnectRecovered(
                    host: (string) $config['host'],
                    port: (int) $config['port'],
                    database: isset($config['database']) ? (int) $config['database'] : null,
                    persistent: (bool) ($config['persistent'] ?? false),
                    attempts: $attempt,
                    milliseconds: (int) round($this->now() - $firstAttemptAt),
                    reason: $lastReason,
                ));
            }

            return $client;
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function establishConnection(mixed $client, array $config): void
    {
        $this->connecting = $client;

        parent::establishConnection($client, $config);

        // phpredis reuses a pooled socket with the read timeout it went back to the pool with, which a destroyed connection
        // shortens. The AUTH and SELECT Laravel sends next, and Laravel itself, would keep it unless the connection sets one.
        if ((bool) ($config['persistent'] ?? false)) {
            $client->setOption(Redis::OPT_READ_TIMEOUT, $this->effectiveReadTimeout($config['read_timeout'] ?? 0));
        }

        if ($this->setupDeadline !== null) {
            $this->readTimeoutBeforeSetupDeadline = $this->effectiveReadTimeout($client->getOption(Redis::OPT_READ_TIMEOUT));

            $client->setOption(Redis::OPT_READ_TIMEOUT, $this->setupReadTimeout($this->setupDeadline, $this->readTimeoutBeforeSetupDeadline));
        }
    }

    /**
     * The read timeout a setup reply gets when it must arrive before the deadline: what is left until then, at most
     * the client's own read timeout.
     */
    private function setupReadTimeout(float $deadline, float $readTimeout): float
    {
        $left = max(self::MINIMUM_SETUP_READ_TIMEOUT, ($deadline - $this->now()) / 1000);

        return $readTimeout > 0 ? min($readTimeout, $left) : $left;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function server(array $config): string
    {
        // The endpoint phpredis connects to, so a host written as "tls://cache" and one with a "tls" scheme share it.
        return $this->formatHost($config).':'.($config['port'] ?? '');
    }

    /**
     * Report a connect that failed on its last attempt and rethrow its error.
     *
     * @param  array<string, mixed>  $config
     */
    private function giveUp(Throwable $e, array $config, int $attempts, float $milliseconds, float $lastAttemptMilliseconds, bool $timedOut): never
    {
        // A connect that met a timeout on any attempt, whatever ended it, holds back the next timeout's retry.
        if ($timedOut) {
            $this->spendTimeoutRetry($config);
        }

        if ($this->report instanceof Closure) {
            ($this->report)(new ConnectFailed(
                host: (string) $config['host'],
                port: (int) $config['port'],
                database: isset($config['database']) ? (int) $config['database'] : null,
                persistent: (bool) ($config['persistent'] ?? false),
                attempts: $attempts,
                milliseconds: (int) round($milliseconds),
                lastAttemptMilliseconds: (int) round($lastAttemptMilliseconds),
                reason: Failure::connectFailureReason($e),
            ));
        }

        throw $e;
    }

    /**
     * Whether this process spent its timeout retry on the connection's server within the cooldown, and no connect to it succeeded since.
     *
     * @param  array<string, mixed>  $config
     */
    private function spentTimeoutRetryRecently(array $config): bool
    {
        $this->forgetExpiredTimeoutRetries();

        return isset(self::$timeoutRetrySpentAt[$this->server($config)]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function spendTimeoutRetry(array $config): void
    {
        self::$timeoutRetrySpentAt[$this->server($config)] = $this->now();
    }

    /**
     * Drop the servers whose cooldown ran out, so a worker that met many of them does not keep them all.
     */
    private function forgetExpiredTimeoutRetries(): void
    {
        $now = $this->now();

        self::$timeoutRetrySpentAt = array_filter(
            self::$timeoutRetrySpentAt,
            fn (float $spentAt): bool => $now - $spentAt < self::TIMEOUT_COOLDOWN_MILLISECONDS,
        );
    }

    /**
     * Name a client whose setup replies must arrive before the window closes, under that limit, and give it its read timeout back.
     *
     * @param  array<string, mixed>  $config
     */
    private function finishSetup(Redis $client, array $config): void
    {
        $deadline = $this->setupDeadline;
        $readTimeout = $this->readTimeoutBeforeSetupDeadline;

        if ($deadline === null || $readTimeout === null) {
            return;
        }

        if (! empty($config['name'])) {
            $client->setOption(Redis::OPT_READ_TIMEOUT, $this->setupReadTimeout($deadline, $readTimeout));
            $client->client('SETNAME', $config['name']);
        }

        $client->setOption(Redis::OPT_READ_TIMEOUT, $readTimeout);
    }

    /**
     * The read timeout a socket has. phpredis leaves a socket opened without one on PHP's default_socket_timeout,
     * which setting a read timeout of zero would turn off. A negative one, -1, waits without limit.
     */
    private function effectiveReadTimeout(mixed $readTimeout): float
    {
        return (float) $readTimeout !== 0.0 ? (float) $readTimeout : (float) ini_get('default_socket_timeout');
    }

    /**
     * Close the socket a failed attempt holds. A pooled socket that fails its liveness check makes phpredis
     * open a replacement inside the same pconnect(), and a persistent client returns its socket to the pool
     * when it is destroyed, so leaving it open would add a socket to the pool on every recovery.
     * phpredis reconnects a failed client just to close it, so one without a socket is left alone.
     */
    private function closeFailedClient(bool $persistent): void
    {
        $client = $this->connecting;

        // With phpredis pooling off, PHP shares one persistent stream between the clients that name the same persistent_id,
        // so closing it would cut off a client that still uses it.
        if (! $client instanceof Redis || ! $client->isConnected() || ($persistent && ! self::poolsPersistentSockets())) {
            return;
        }

        // With credentials in the stream context, phpredis sends AUTH before it closes the socket, and a socket that went
        // silent would hold the retry for a whole read timeout.
        $readTimeout = $client->getOption(Redis::OPT_READ_TIMEOUT);
        $client->setOption(Redis::OPT_READ_TIMEOUT, self::CLOSE_READ_TIMEOUT);

        rescue(fn (): bool => $client->close(), null, false);

        // A socket whose AUTH was refused stays open and returns to the pool, so it gets its read timeout back.
        if ($client->isConnected()) {
            $client->setOption(Redis::OPT_READ_TIMEOUT, $this->effectiveReadTimeout($readTimeout));
        }
    }

    /**
     * Laravel 11 sets these before connecting, and phpredis 6 resets them when it opens the socket.
     *
     * @param  array<string, mixed>  $config
     */
    private function reapplyNativeRetryOptions(Redis $client, array $config): void
    {
        $options = [
            'max_retries' => Redis::OPT_MAX_RETRIES,
            'backoff_algorithm' => Redis::OPT_BACKOFF_ALGORITHM,
            'backoff_base' => Redis::OPT_BACKOFF_BASE,
            'backoff_cap' => Redis::OPT_BACKOFF_CAP,
        ];

        foreach (Arr::only($config, array_keys($options)) as $key => $value) {
            // Laravel 11 passes the configured algorithm through as is.
            if ($key === 'backoff_algorithm' && (new ReflectionClass(parent::class))->hasMethod('parseBackoffAlgorithm')) {
                $value = $this->parseBackoffAlgorithm($value);
            }

            $client->setOption($options[$key], $value);
        }
    }

    private function now(): float
    {
        return $this->clock instanceof Closure ? ($this->clock)() : hrtime(true) / 1e6;
    }
}
