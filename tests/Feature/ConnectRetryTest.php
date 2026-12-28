<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Publicala\ResilientRedis\Events\ConnectFailed;
use Publicala\ResilientRedis\Events\ConnectRecovered;
use Publicala\ResilientRedis\ResilientPhpRedisConnection;
use Publicala\ResilientRedis\ResilientPhpRedisConnector;
use Publicala\ResilientRedis\Tests\Support\FakeRedisServer;
use Publicala\ResilientRedis\TimeoutRetryCooldown;

/**
 * @param  list<object>  $reported
 */
function connectorReportingTo(array &$reported, ?Closure $clock = null, bool $recoverLostConnections = false, ?TimeoutRetryCooldown $cooldown = null): ResilientPhpRedisConnector
{
    return new ResilientPhpRedisConnector(
        recoverLostConnections: $recoverLostConnections,
        report: function (object $event) use (&$reported): void {
            $reported[] = $event;
        },
        clock: $clock,
        timeoutRetryCooldown: $cooldown ?? new TimeoutRetryCooldown(cooldownDirectory()),
    );
}

/**
 * A clock that moves on by a stall's length on each of its first readings and by a millisecond after them,
 * so a short read_timeout fails an attempt that the retry policy measures as slow. The connector reads it
 * three times up to the first attempt's failure.
 */
function stallingClock(int $stalledReadings = PHP_INT_MAX): Closure
{
    $now = 0.0;
    $readings = 0;

    return function () use (&$now, &$readings, $stalledReadings): float {
        return $now += ++$readings <= $stalledReadings ? 1100.0 : 1.0;
    };
}

/**
 * The cooldown's marker files anywhere under the directory, which link to nothing and are named by a hash of their server.
 *
 * @return list<string>
 */
function markersUnder(string $directory): array
{
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

    return collect(iterator_to_array($entries))
        ->filter(fn (SplFileInfo $entry): bool => $entry->isFile() && preg_match('/^[0-9a-f]{32}$/', $entry->getFilename()) === 1)
        ->keys()
        ->values()
        ->all();
}

/**
 * A TLS connection to the server that turns the timeout retry on, with a 200 millisecond connect timeout.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function retryingTimeouts(FakeRedisServer $server, array $overrides = []): array
{
    return $server->config(['timeout' => 0.2, 'connect_retry_timeouts' => true, ...$overrides], tls: true);
}

it('retries a connect whose pooled socket the server dropped, and reports the recovery', function (bool $persistent): void {
    $server = FakeRedisServer::start(['close-on-first-read', 'serve']);
    $reported = [];

    $connection = connectorReportingTo($reported)->connect($server->config(['persistent' => $persistent, 'persistent_id' => Str::random()]), []);

    expect($connection->ping())->toBeTrue()
        ->and($server->acceptedConnections())->toBe(2);
    Sleep::assertSleptTimes(1);
    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(ConnectRecovered::class)
        ->and($reported[0]->context())->toMatchArray([
            'host' => '127.0.0.1',
            'port' => $server->port,
            'database' => 0,
            'persistent' => $persistent,
            'attempts' => 2,
        ])
        ->and($reported[0]->reason)->toBeIn(['read_error', 'connection_lost']);
})->with([
    'connect' => false,
    'pconnect' => true,
]);

it('retries a TLS handshake that the server resets', function (): void {
    $server = FakeRedisServer::start(['reset-on-first-read', 'serve'], tls: true);
    $reported = [];

    $connection = connectorReportingTo($reported)->connect($server->config(tls: true), []);

    expect($connection->ping())->toBeTrue()
        ->and($server->acceptedConnections())->toBe(2)
        ->and($reported[0]->reason)->toBe('connection_reset');
});

it('gives up after three attempts with a jittered wait between them, and reports the failure once', function (): void {
    $server = FakeRedisServer::start(['close-on-first-read']);
    $reported = [];
    $waits = [];
    Sleep::whenFakingSleep(function (CarbonInterval $duration) use (&$waits): void {
        $waits[] = $duration->totalMilliseconds;
    });
    $connector = connectorReportingTo($reported);

    expect(fn (): PhpRedisConnection => $connector->connect($server->config(), []))
        ->toThrowLostConnection();

    expect($server->acceptedConnections())->toBe(3)
        ->and($waits)->toHaveCount(2)
        ->and($waits[0])->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(200)
        ->and($waits[1])->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(400)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(ConnectFailed::class)
        ->and($reported[0]->context())->toMatchArray(['persistent' => false, 'attempts' => 3]);
});

it('makes the number of attempts the connection allows', function (int $retries, int $attempts, bool $recover): void {
    $server = FakeRedisServer::start(['close-on-first-read']);
    $reported = [];

    expect(fn (): PhpRedisConnection => connectorReportingTo($reported, recoverLostConnections: $recover)->connect($server->config(['connect_retries' => $retries]), []))
        ->toThrow(RedisException::class);

    expect($server->acceptedConnections())->toBe($attempts);
})->with([
    'no retries' => [0, 1],
    'four retries' => [4, 5],
])->with([
    'recovery off' => false,
    'recovery on' => true,
]);

it('takes the retries from redis.options over the connection itself', function (): void {
    $server = FakeRedisServer::start(['close-on-first-read']);
    $reported = [];

    expect(fn (): PhpRedisConnection => connectorReportingTo($reported)->connect($server->config(['connect_retries' => 4]), ['connect_retries' => 0]))
        ->toThrow(RedisException::class);

    expect($server->acceptedConnections())->toBe(1);
});

it('does not retry a TLS handshake that times out unless the connection turns the timeout retry on', function (): void {
    $server = FakeRedisServer::start(['stall', 'serve'], tls: true);
    $reported = [];

    $connector = connectorReportingTo($reported);

    expect(fn (): PhpRedisConnection => $connector->connect($server->config(['timeout' => 0.2], tls: true), []))
        ->toThrow(ErrorException::class, 'Handshake timed out');

    expect($server->acceptedConnections())->toBe(1)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(ConnectFailed::class)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 1, 'reason' => 'timed_out'])
        ->and($reported[0]->lastAttemptMilliseconds)->toBeGreaterThanOrEqual(150)
        ->and($reported[0]->milliseconds)->toBeGreaterThanOrEqual($reported[0]->lastAttemptMilliseconds);
    Sleep::assertNeverSlept();
});

it('retries a TLS handshake that timed out once, and reports the recovery', function (bool $persistent): void {
    $server = FakeRedisServer::start(['stall', 'serve'], tls: true);
    $reported = [];

    $connection = connectorReportingTo($reported)->connect(retryingTimeouts($server, ['persistent' => $persistent, 'persistent_id' => Str::random()]), []);

    expect($connection->ping())->toBeTrue()
        ->and($server->acceptedConnections())->toBe(2);
    Sleep::assertSleptTimes(1);
    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(ConnectRecovered::class)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 2, 'persistent' => $persistent, 'reason' => 'timed_out']);
})->with(['plain' => [false], 'persistent' => [true]]);

it('gives up on a second timeout in the same connect, because the server is down or overloaded', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'serve'], tls: true);
    $reported = [];

    $connector = connectorReportingTo($reported);

    expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($server), []))
        ->toThrow(ErrorException::class, 'Handshake timed out');

    expect($server->acceptedConnections())->toBe(2)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(ConnectFailed::class)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 2, 'reason' => 'timed_out'])
        ->and($reported[0]->lastAttemptMilliseconds)->toBeGreaterThanOrEqual(150)
        ->and($reported[0]->milliseconds)->toBeGreaterThanOrEqual($reported[0]->lastAttemptMilliseconds + 150);
    Sleep::assertSleptTimes(1);
});

it('waits for the setup replies of a retry after a timeout only until the window closes', function (): void {
    // The retry's handshake succeeds, and the server never answers its SELECT. Without a read timeout of its own the
    // connection would wait for default_socket_timeout.
    $server = FakeRedisServer::start(['stall', 'serve-then-stall:0'], tls: true);
    $reported = [];

    $connector = connectorReportingTo($reported);
    $startedAt = microtime(true);

    expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($server, ['connect_retry_window' => 0.8]), []))
        ->toThrow(RedisException::class);

    expect(microtime(true) - $startedAt)->toBeLessThan(1.5)
        ->and($server->acceptedConnections())->toBe(2)
        ->and($reported[0])->toBeInstanceOf(ConnectFailed::class)
        ->and($reported[0]->context()['attempts'])->toBe(2);
});

it('gives a client that connected on a retry after a timeout its read timeout back', function (?float $readTimeout, float $effective): void {
    $server = FakeRedisServer::start(['stall', 'serve'], tls: true);
    $reported = [];

    $connection = connectorReportingTo($reported)->connect(retryingTimeouts($server, ['read_timeout' => $readTimeout]), []);

    expect($connection->client()->getOption(Redis::OPT_READ_TIMEOUT))->toBe($effective)
        ->and($reported[0])->toBeInstanceOf(ConnectRecovered::class);
})->with([
    'a read timeout of its own' => [1.5, 1.5],
    'none, so default_socket_timeout applies' => [null, (float) ini_get('default_socket_timeout')],
]);

it('waits for the CLIENT SETNAME of a retry after a timeout only until the window closes, though Laravel gives the client its read timeout back before it', function (): void {
    // The retry's handshake succeeds, the server answers its SELECT and never answers its CLIENT SETNAME.
    $server = FakeRedisServer::start(['stall', 'serve-then-stall:1'], tls: true);
    $reported = [];

    $connector = connectorReportingTo($reported);
    $startedAt = microtime(true);

    expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($server, ['connect_retry_window' => 0.8, 'read_timeout' => 5.0, 'name' => 'worker']), []))
        ->toThrow(RedisException::class);

    expect(microtime(true) - $startedAt)->toBeLessThan(1.5)
        ->and($server->commands())->toBe(['SELECT 0', 'CLIENT SETNAME worker'])
        ->and($reported[0])->toBeInstanceOf(ConnectFailed::class)
        ->and($reported[0]->context()['attempts'])->toBe(2);
});

it('names a client that connected on a retry after a timeout, and gives it its read timeout back', function (): void {
    $server = FakeRedisServer::start(['stall', 'serve'], tls: true);
    $reported = [];

    $connection = connectorReportingTo($reported)->connect(retryingTimeouts($server, ['read_timeout' => 1.5, 'name' => 'worker']), []);

    expect($connection->client()->getOption(Redis::OPT_READ_TIMEOUT))->toBe(1.5)
        ->and($server->commands())->toBe(['SELECT 0', 'CLIENT SETNAME worker'])
        ->and($reported[0])->toBeInstanceOf(ConnectRecovered::class);
});

it('gives a later client its own read timeout after a retry after a timeout failed during its setup replies', function (): void {
    // The retries' handshakes succeed, and the server resets each SELECT.
    $server = FakeRedisServer::start(['stall', 'serve-then-reset:0', 'serve-then-reset:0', 'serve'], tls: true);
    $reported = [];

    $connector = connectorReportingTo($reported, fn (): float => 0.0);

    expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($server, ['read_timeout' => 30.0]), []))
        ->toThrow(RedisException::class);

    $connection = $connector->connect($server->config(['read_timeout' => 0.5], tls: true), []);

    expect($connection->client()->getOption(Redis::OPT_READ_TIMEOUT))->toBe(0.5)
        ->and($server->acceptedConnections())->toBe(4);
});

it('does not retry a timeout to a server it spent its timeout retry on within the last minute, and retries again after it', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'stall', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];
    $now = 0.0;

    // The shared cooldown reads the wall clock, in whole seconds.
    $connector = connectorReportingTo($reported, function () use (&$now): float {
        return $now;
    }, cooldown: new TimeoutRetryCooldown(cooldownDirectory(), function () use (&$now): int {
        return intdiv((int) $now, 1000);
    }));

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    // Each connect that gives up after a timeout starts the minute again.
    $now = 59_999.0;

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out')
        ->and($server->acceptedConnections())->toBe(3);

    // The minute ends with the second after it, since a file's time has a resolution of a second.
    $now += 61_000.0;

    expect($connector->connect($config, [])->ping())->toBeTrue()
        ->and($server->acceptedConnections())->toBe(5)
        ->and(collect($reported)->map(fn (object $event): array => [$event::class, $event->context()['attempts']])->all())->toBe([
            [ConnectFailed::class, 2],
            [ConnectFailed::class, 1],
            [ConnectRecovered::class, 2],
        ]);
});

it('spends the timeout retry even when a later attempt of the same connect fails another way', function (): void {
    $server = FakeRedisServer::start(['stall', 'reset-on-first-read', 'reset-on-first-read', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];

    $connector = connectorReportingTo($reported, fn (): float => 0.0);

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Connection reset by peer');
    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    expect($server->acceptedConnections())->toBe(4)
        ->and(collect($reported)->map(fn (object $event): array => [$event->context()['attempts'], $event->reason])->all())->toBe([
            [3, 'connection_reset'],
            [1, 'timed_out'],
        ]);
});

it('spends the timeout retry before the wait, so a connect to the same server meanwhile does not take another', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];
    $overlapping = null;

    $connector = connectorReportingTo($reported, fn (): float => 0.0);

    Sleep::whenFakingSleep(function () use ($connector, $config, &$overlapping): void {
        $overlapping ??= rescue(fn (): PhpRedisConnection => $connector->connect($config, []), fn (Throwable $e): Throwable => $e, false);
    });

    expect($connector->connect($config, [])->ping())->toBeTrue()
        ->and($overlapping)->toBeInstanceOf(ErrorException::class)
        ->and($server->acceptedConnections())->toBe(3)
        ->and(collect($reported)->map(fn (object $event): array => [$event::class, $event->context()['attempts']])->all())->toBe([
            [ConnectFailed::class, 1],
            [ConnectRecovered::class, 2],
        ]);
});

it('retries a timeout again once a connect to the server succeeds', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'serve', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];

    $connector = connectorReportingTo($reported, fn (): float => 0.0);

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    expect($connector->connect($config, [])->ping())->toBeTrue()
        ->and($connector->connect($config, [])->ping())->toBeTrue()
        ->and($server->acceptedConnections())->toBe(5)
        ->and(end($reported))->toBeInstanceOf(ConnectRecovered::class);
});

it('remembers a timeout per server', function (): void {
    $down = FakeRedisServer::start(['stall', 'stall'], tls: true);
    $up = FakeRedisServer::start(['stall', 'serve'], tls: true);
    $reported = [];

    $connector = connectorReportingTo($reported, fn (): float => 0.0);

    expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($down), []))
        ->toThrow(ErrorException::class, 'Handshake timed out');

    expect($connector->connect(retryingTimeouts($up), [])->ping())->toBeTrue()
        ->and($up->acceptedConnections())->toBe(2);
});

it('remembers a timeout per endpoint, however the connection writes its TLS scheme', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'stall', 'serve'], tls: true);
    $reported = [];

    $connector = connectorReportingTo($reported, fn (): float => 0.0);

    expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($server), []))
        ->toThrow(ErrorException::class, 'Handshake timed out');

    expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($server, ['host' => '127.0.0.1', 'scheme' => 'tls']), []))
        ->toThrow(ErrorException::class, 'Handshake timed out');

    expect($server->acceptedConnections())->toBe(3);
});

it('forgets the servers whose minute ran out once any connect succeeds', function (): void {
    $first = FakeRedisServer::start(['stall', 'stall'], tls: true);
    $second = FakeRedisServer::start(['stall', 'stall'], tls: true);
    $third = FakeRedisServer::start(['serve'], tls: true);
    $reported = [];
    $now = 0.0;

    $connector = connectorReportingTo($reported, function () use (&$now): float {
        return $now;
    });

    foreach ([$first, $second] as $server) {
        expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($server), []))->toThrow(ErrorException::class);
    }

    $now = 60_000.0;
    $connector->connect(retryingTimeouts($third), []);

    expect((new ReflectionProperty(TimeoutRetryCooldown::class, 'spentAt'))->getValue())->toBe([]);
});

it('shares a spent timeout retry with the PHP processes that share its temporary directory, as PHP-FPM requests do', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'stall', 'stall', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];
    $wall = 1_000;

    $connector = connectorReportingTo($reported, cooldown: new TimeoutRetryCooldown(cooldownDirectory(), function () use (&$wall): int {
        return $wall;
    }));

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    // Each request starts without the process's own memory, and each one that gives up after a timeout starts the minute again.
    forgetTimeoutRetries();
    $wall += 60;

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    // A minute and a second after the first spend, the second request's give-up still holds the retry back.
    forgetTimeoutRetries();
    $wall += 1;

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    forgetTimeoutRetries();
    $wall += 61;

    expect($connector->connect($config, [])->ping())->toBeTrue()
        ->and($server->acceptedConnections())->toBe(6)
        ->and(collect($reported)->map(fn (object $event): array => [$event::class, $event->context()['attempts']])->all())->toBe([
            [ConnectFailed::class, 2],
            [ConnectFailed::class, 1],
            [ConnectFailed::class, 1],
            [ConnectRecovered::class, 2],
        ]);
});

it('shares the timeout retry before the wait, so a request that times out meanwhile does not take another', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];
    $overlapping = null;

    $connector = connectorReportingTo($reported);

    Sleep::whenFakingSleep(function () use ($connector, $config, &$overlapping): void {
        if ($overlapping === null) {
            forgetTimeoutRetries();
            $overlapping = rescue(fn (): PhpRedisConnection => $connector->connect($config, []), fn (Throwable $e): Throwable => $e, false);
        }
    });

    expect($connector->connect($config, [])->ping())->toBeTrue()
        ->and($overlapping)->toBeInstanceOf(ErrorException::class)
        ->and($server->acceptedConnections())->toBe(3)
        ->and(collect($reported)->map(fn (object $event): array => [$event::class, $event->context()['attempts']])->all())->toBe([
            [ConnectFailed::class, 1],
            [ConnectRecovered::class, 2],
        ]);
});

it('retries a timeout again once a connect to the server succeeds in any process', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'serve', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];

    $connector = connectorReportingTo($reported);

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    forgetTimeoutRetries();
    expect($connector->connect($config, [])->ping())->toBeTrue();

    forgetTimeoutRetries();
    expect($connector->connect($config, [])->ping())->toBeTrue()
        ->and($server->acceptedConnections())->toBe(5)
        ->and(end($reported))->toBeInstanceOf(ConnectRecovered::class);
});

it('keeps the timeout retry a connection without it spends to its own process', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'serve'], tls: true);
    $reported = [];

    $connector = connectorReportingTo($reported);

    expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($server, ['connect_retry_timeouts' => false]), []))
        ->toThrow(ErrorException::class, 'Handshake timed out')
        ->and(file_exists(cooldownDirectory()))->toBeFalse();

    forgetTimeoutRetries();

    expect($connector->connect(retryingTimeouts($server), [])->ping())->toBeTrue()
        ->and(collect($reported)->map(fn (object $event): array => [$event::class, $event->context()['attempts']])->all())->toBe([
            [ConnectFailed::class, 1],
            [ConnectRecovered::class, 2],
        ]);
});

it('keeps the cooldown to the process when the shared directory is not a private one', function (Closure $directory): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];

    mkdir(cooldownDirectory(), 0700);
    $connector = connectorReportingTo($reported, cooldown: new TimeoutRetryCooldown($directory(cooldownDirectory())));

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    forgetTimeoutRetries();

    expect($connector->connect($config, [])->ping())->toBeTrue()
        ->and(markersUnder(cooldownDirectory()))->toBe([])
        ->and(end($reported))->toBeInstanceOf(ConnectRecovered::class);
})->with([
    'open to other users' => function (string $parent): string {
        mkdir($parent.'/markers', 0755);
        chmod($parent.'/markers', 0755);

        return $parent.'/markers';
    },
    'a link to a private directory' => function (string $parent): string {
        mkdir($parent.'/elsewhere', 0700);
        symlink($parent.'/elsewhere', $parent.'/markers');

        return $parent.'/markers';
    },
    'a file' => function (string $parent): string {
        touch($parent.'/markers');
        chmod($parent.'/markers', 0600);

        return $parent.'/markers';
    },

    'in a parent where anyone can replace it' => function (string $parent): string {
        mkdir($parent.'/shared');
        chmod($parent.'/shared', 0777);

        return $parent.'/shared/markers';
    },
    'in a parent where a group can replace it' => function (string $parent): string {
        mkdir($parent.'/shared');
        chmod($parent.'/shared', 0770);

        return $parent.'/shared/markers';
    },
    'under a parent that does not exist' => fn (string $parent): string => $parent.'/missing/markers',
]);

it('keeps the cooldown to the process when another user owns the shared directory or its parent', function (Closure $directory): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];

    mkdir(cooldownDirectory(), 0700);
    $connector = connectorReportingTo($reported, cooldown: new TimeoutRetryCooldown($directory(cooldownDirectory())));

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    forgetTimeoutRetries();

    expect($connector->connect($config, [])->ping())->toBeTrue()
        ->and(markersUnder(cooldownDirectory()))->toBe([])
        ->and(end($reported))->toBeInstanceOf(ConnectRecovered::class);
})->with([
    'the directory' => function (string $parent): string {
        mkdir($parent.'/markers', 0700);
        chown($parent.'/markers', 65534);

        return $parent.'/markers';
    },
    'its parent, which only the sticky bit protects' => function (string $parent): string {
        mkdir($parent.'/shared');
        chmod($parent.'/shared', 01777);
        chown($parent.'/shared', 65534);

        return $parent.'/shared/markers';
    },
])->skip(! function_exists('posix_geteuid') || posix_geteuid() !== 0, 'Only root can give a directory to another user.');

it('never lets the shared cooldown change how a connect ends', function (): void {
    $server = FakeRedisServer::start(['stall', 'stall', 'stall', 'serve'], tls: true);
    $config = retryingTimeouts($server);
    $reported = [];

    $connector = connectorReportingTo($reported, cooldown: new TimeoutRetryCooldown(cooldownDirectory(), function (): int {
        throw new RuntimeException('The clock failed.');
    }));

    expect(fn (): PhpRedisConnection => $connector->connect($config, []))->toThrow(ErrorException::class, 'Handshake timed out');

    forgetTimeoutRetries();

    expect($connector->connect($config, [])->ping())->toBeTrue()
        ->and(collect($reported)->map(fn (object $event): array => [$event::class, $event->context()['attempts']])->all())->toBe([
            [ConnectFailed::class, 2],
            [ConnectRecovered::class, 2],
        ]);
});

it('does not take a server error reply that mentions a timeout for a timed-out connect', function (): void {
    $server = FakeRedisServer::start(['error:MASTERDOWN upstream timed out', 'serve']);
    $reported = [];

    $connector = connectorReportingTo($reported);

    expect(fn (): PhpRedisConnection => $connector->connect($server->config(['connect_retry_timeouts' => true]), []))
        ->toThrow(RedisException::class, 'MASTERDOWN upstream timed out');

    expect($server->acceptedConnections())->toBe(1)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 1, 'reason' => 'unclassified']);
});

it('does not retry a timeout when the retry could not wait out the timeout before the window closes', function (): void {
    $server = FakeRedisServer::start(['stall', 'serve'], tls: true);
    $reported = [];

    // The wait before the retry is 100 to 200 milliseconds, and the retry may take the whole 200 millisecond timeout.
    $connector = connectorReportingTo($reported, fn (): float => 0.0);

    expect(fn (): PhpRedisConnection => $connector->connect(retryingTimeouts($server, ['connect_retry_window' => 0.3]), []))
        ->toThrow(ErrorException::class, 'Handshake timed out');

    expect($server->acceptedConnections())->toBe(1)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 1, 'reason' => 'timed_out']);
    Sleep::assertNeverSlept();
});

it('does not retry a reply that stalled for a second', function (): void {
    $server = FakeRedisServer::start(['stall']);
    $reported = [];

    expect(fn (): PhpRedisConnection => connectorReportingTo($reported)->connect($server->config(['read_timeout' => 1.05]), []))
        ->toThrow(RedisException::class, 'read error on connection');

    expect($server->acceptedConnections())->toBe(1);
    Sleep::assertNeverSlept();
});

it('retries a pooled socket whose server went silent, which stalls the liveness check until the read timeout', function (): void {
    // The first request's SELECT and GET are answered, then the server goes silent on that socket.
    $server = FakeRedisServer::start(['serve-then-stall:2', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1]);

    expect(connectorReportingTo($reported)->connect($config, [])->get('key'))->toBeNull();

    // phpredis checks a pooled socket with an ECHO before reusing it, the silent server never answers,
    // and phpredis discards the socket, so the retry opens a fresh one.
    expect(connectorReportingTo($reported, stallingClock())->connect($config, [])->get('key'))->toBeNull()
        ->and($server->commands()[2])->toStartWith('ECHO')
        ->and(array_slice($server->commands(), -2))->toBe(['SELECT 0', 'GET key']);
    Sleep::assertSleptTimes(1);
    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(ConnectRecovered::class)
        ->and($reported[0]->context())->toMatchArray(['persistent' => true, 'attempts' => 2, 'reason' => 'stale_pooled_socket']);
});

it('retries a silent pooled socket on a socket of its own, since the others in the pool are usually silent too', function (): void {
    $server = FakeRedisServer::start(['serve-then-stall:2', 'serve-then-stall:2', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1]);

    // Two connections open at once leave two sockets in the pool, and the server then goes silent on both.
    $first = connectorReportingTo($reported)->connect($config, []);
    $second = connectorReportingTo($reported)->connect($config, []);
    $first->get('key');
    $second->get('key');
    unset($first, $second);

    expect(connectorReportingTo($reported, stallingClock())->connect($config, [])->get('key'))->toBeNull()
        ->and(array_values(array_filter($server->commands(), fn (string $command): bool => str_starts_with($command, 'ECHO'))))->toHaveCount(1)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->context())->toMatchArray(['persistent' => true, 'attempts' => 2, 'reason' => 'stale_pooled_socket']);
    Sleep::assertSleptTimes(1);
});

it('retries a pooled socket whose liveness check failed fast on a socket of its own', function (): void {
    $server = FakeRedisServer::start(['serve-then-stall:2', 'serve-then-stall:2', 'serve-then-stall:2', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1]);

    // Three connections open at once leave three sockets in the pool, and the server then goes silent on all of them.
    $connections = collect(range(1, 3))->map(fn (): PhpRedisConnection => connectorReportingTo($reported)->connect($config, []));
    $connections->each(fn (PhpRedisConnection $connection): mixed => $connection->get('key'));
    unset($connections);

    // A tenth of a second is fast for the retry policy, which reports a plain read error.
    expect(connectorReportingTo($reported)->connect($config, [])->get('key'))->toBeNull()
        ->and(array_values(array_filter($server->commands(), fn (string $command): bool => str_starts_with($command, 'ECHO'))))->toHaveCount(1)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 2, 'reason' => 'read_error']);
});

it('retries a silent pooled socket that the second attempt takes, after a first attempt that failed fast on SELECT', function (): void {
    // The first attempt takes a pooled socket that passes the liveness check and closes on the SELECT after it,
    // and the second attempt takes the other pooled socket, which is silent.
    $server = FakeRedisServer::start(['serve:3', 'serve-then-stall:2', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1]);

    $first = connectorReportingTo($reported)->connect($config, []);
    $second = connectorReportingTo($reported)->connect($config, []);
    $first->get('key');
    $second->get('key');
    unset($first, $second);

    // The clock measures the second attempt's liveness check as a stall.
    $readings = 0;
    $now = 0.0;
    $clock = function () use (&$readings, &$now): float {
        return $now += ++$readings === 6 ? 1100.0 : 1.0;
    };

    expect(connectorReportingTo($reported, $clock)->connect($config, [])->get('key'))->toBeNull()
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->context())->toMatchArray(['persistent' => true, 'attempts' => 3, 'reason' => 'stale_pooled_socket']);
    Sleep::assertSleptTimes(2);
});

it("retries a silent pooled socket only once, so a server that stopped answering fails on the retry's SELECT", function (): void {
    // Connection 2 is the replacement phpredis opens inside the failed pconnect(), and connection 3 is the retry's own.
    $server = FakeRedisServer::start(['serve-then-stall:2', 'stall', 'stall']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1]);

    connectorReportingTo($reported)->connect($config, [])->get('key');

    try {
        connectorReportingTo($reported, stallingClock())->connect($config, []);
        $this->fail('The connect did not fail.');
    } catch (RedisException $redisException) {
        expect($redisException->getMessage())->toContain('read error on connection')
            ->and($redisException->getTrace()[0]['function'])->toBe('select');
    }

    expect($server->acceptedConnections())->toBe(3)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(ConnectFailed::class)
        ->and($reported[0]->context())->toMatchArray(['persistent' => true, 'attempts' => 2, 'reason' => 'read_error']);
    Sleep::assertSleptTimes(1);
});

it('recovers a silent pooled socket on a server that stopped answering when the connection sends no AUTH or SELECT, and the next command stalls', function (): void {
    $server = FakeRedisServer::start(['serve-then-stall:1', 'stall', 'stall']);
    $reported = [];
    $config = [...$server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1]), 'database' => null];

    connectorReportingTo($reported)->connect($config, [])->get('key');

    $connection = connectorReportingTo($reported, stallingClock())->connect($config, []);

    expect($reported)->toHaveCount(1)
        ->and($reported[0]->reason)->toBe('stale_pooled_socket')
        ->and(fn (): mixed => $connection->get('key'))->toThrow(RedisException::class, 'read error on connection');
});

it('names the later failure when a recovery took a third attempt', function (): void {
    // The retry's own socket is closed after its SELECT arrives, and the third attempt connects.
    $server = FakeRedisServer::start(['serve-then-stall:2', 'stall', 'close-on-first-read', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1]);

    connectorReportingTo($reported)->connect($config, [])->get('key');

    expect(connectorReportingTo($reported, stallingClock(stalledReadings: 3))->connect($config, [])->get('key'))->toBeNull()
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 3])
        ->and($reported[0]->reason)->toBeIn(['read_error', 'connection_lost']);
    Sleep::assertSleptTimes(2);
});

it('does not retry a silent pooled socket once the retry window has closed', function (): void {
    $server = FakeRedisServer::start(['serve-then-stall:2', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1, 'connect_retry_window' => 1.0]);

    connectorReportingTo($reported)->connect($config, [])->get('key');

    $connector = connectorReportingTo($reported, stallingClock());
    expect(fn (): PhpRedisConnection => $connector->connect($config, []))
        ->toThrow(RedisException::class, 'read error on connection');

    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(ConnectFailed::class)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 1, 'reason' => 'stale_pooled_socket']);
    Sleep::assertNeverSlept();
});

it('does not retry a silent pooled socket when the connection turns the retry off', function (): void {
    $server = FakeRedisServer::start(['serve-then-stall:2', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1, 'connect_retries' => 0]);

    connectorReportingTo($reported)->connect($config, [])->get('key');

    $connector = connectorReportingTo($reported, stallingClock());
    expect(fn (): PhpRedisConnection => $connector->connect($config, []))
        ->toThrow(RedisException::class, 'read error on connection');

    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(ConnectFailed::class)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 1, 'reason' => 'stale_pooled_socket']);
    Sleep::assertNeverSlept();
});

it('does not retry a fresh persistent connection whose server stalls on AUTH or SELECT', function (array $config, string $call): void {
    $server = FakeRedisServer::start(['stall']);
    $reported = [];

    try {
        connectorReportingTo($reported, stallingClock())->connect($server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1, ...$config]), []);
        $this->fail('The connect did not fail.');
    } catch (RedisException $redisException) {
        expect($redisException->getMessage())->toContain('read error on connection')
            ->and($redisException->getTrace()[0]['function'])->toBe($call);
    }

    expect($server->acceptedConnections())->toBe(1)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 1, 'reason' => 'read_error']);
    Sleep::assertNeverSlept();
})->with([
    'AUTH' => [['password' => 'secret'], 'auth'],
    'SELECT' => [[], 'select'],
]);

it('does not retry a protocol error during the connect, since a server that is not Redis would answer the same', function (): void {
    $server = FakeRedisServer::start(['garbage-after:0']);
    $reported = [];

    expect(fn (): PhpRedisConnection => connectorReportingTo($reported)->connect($server->config(), []))
        ->toThrow(RedisException::class, 'protocol error');

    expect($server->acceptedConnections())->toBe(1);
    Sleep::assertNeverSlept();
});

it('does not retry a server that rejects the credentials', function (): void {
    $server = FakeRedisServer::start(['error:WRONGPASS invalid username-password pair or user is disabled.']);
    $reported = [];

    expect(fn (): PhpRedisConnection => connectorReportingTo($reported)->connect($server->config(['password' => 'secret']), []))
        ->toThrow(RedisException::class, 'WRONGPASS');

    expect($server->acceptedConnections())->toBe(1);
});

it('does not retry a server that does not speak TLS', function (): void {
    $server = FakeRedisServer::start(['reply-garbage']);
    $reported = [];

    expect(fn (): PhpRedisConnection => connectorReportingTo($reported)->connect($server->config(tls: true), []))
        ->toThrow(ErrorException::class, 'wrong version number');

    expect($server->acceptedConnections())->toBe(1);
});

it('does not retry a failure from outside phpredis', function (): void {
    $server = FakeRedisServer::start(['serve']);
    $reported = [];

    expect(fn (): PhpRedisConnection => connectorReportingTo($reported)->connect($server->config(['backoff_algorithm' => 'sideways']), []))
        ->toThrow(InvalidArgumentException::class);

    Sleep::assertNeverSlept();
})->skip(fn (): bool => ! (new ReflectionClass(PhpRedisConnector::class))->hasMethod('parseBackoffAlgorithm'), 'Laravel 11 passes the algorithm to phpredis unchecked.');

it('starts no attempt once the retry window has closed during the wait', function (): void {
    $server = FakeRedisServer::start(['close-on-first-read']);
    $reported = [];
    $now = 0.0;
    Sleep::whenFakingSleep(function () use (&$now): void {
        $now += 6000;
    });

    $connector = connectorReportingTo($reported, clock: function () use (&$now): float {
        return $now;
    });

    expect(fn (): PhpRedisConnection => $connector->connect($server->config(), []))->toThrow(RedisException::class);

    expect($server->acceptedConnections())->toBe(1)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 1, 'milliseconds' => 6000, 'lastAttemptMilliseconds' => 0]);
    Sleep::assertSleptTimes(1);
});

it('does not wait for an attempt that would start after the window closes', function (): void {
    $server = FakeRedisServer::start(['close-on-first-read']);
    $reported = [];
    $now = 0.0;
    Sleep::whenFakingSleep(function () use (&$now): void {
        $now += 5900;
    });

    $connector = connectorReportingTo($reported, clock: function () use (&$now): float {
        return $now;
    });

    expect(fn (): PhpRedisConnection => $connector->connect($server->config(), []))->toThrow(RedisException::class);

    expect($server->acceptedConnections())->toBe(2)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->context())->toMatchArray(['attempts' => 2, 'milliseconds' => 5900, 'lastAttemptMilliseconds' => 0]);
    Sleep::assertSleptTimes(1);
});

it('connects with the timeout the connection sets, or two seconds when it sets none', function (?float $timeout, float $effective): void {
    $server = FakeRedisServer::start(['serve']);
    $reported = [];
    $config = $server->config();
    unset($config['timeout']);

    $connection = connectorReportingTo($reported)->connect($timeout === null ? $config : [...$config, 'timeout' => $timeout], []);

    expect($connection->client()->getTimeout())->toBe($effective);
})->with([
    'no timeout' => [null, 2.0],
    'half a second' => [0.5, 0.5],
    'zero, which phpredis reads as default_socket_timeout' => [0.0, 0.0],
]);

it('treats a null timeout as none', function (): void {
    $server = FakeRedisServer::start(['serve']);
    $reported = [];

    $connection = connectorReportingTo($reported)->connect($server->config(['timeout' => null]), []);

    expect($connection->client()->getTimeout())->toBe(2.0);
});

it('keeps the phpredis retry options the connection configures', function (): void {
    $server = FakeRedisServer::start(['serve']);
    $reported = [];

    $client = connectorReportingTo($reported)->connect($server->config([
        'max_retries' => 0,
        'backoff_algorithm' => Redis::BACKOFF_ALGORITHM_CONSTANT,
        'backoff_base' => 25,
        'backoff_cap' => 50,
    ]), [])->client();

    expect($client->getOption(Redis::OPT_MAX_RETRIES))->toBe(0)
        ->and($client->getOption(Redis::OPT_BACKOFF_ALGORITHM))->toBe(Redis::BACKOFF_ALGORITHM_CONSTANT)
        ->and($client->getOption(Redis::OPT_BACKOFF_BASE))->toBe(25)
        ->and($client->getOption(Redis::OPT_BACKOFF_CAP))->toBe(50);
});

it('returns the stock connection unless asked to recover lost connections', function (bool $recover, string $class): void {
    $server = FakeRedisServer::start(['serve']);
    $reported = [];

    $connection = connectorReportingTo($reported, recoverLostConnections: $recover)->connect($server->config(['prefix' => 'acme:']), []);

    expect($connection)->toBeInstanceOf(PhpRedisConnection::class)
        ->and($connection::class)->toBe($class)
        ->and($connection->client()->getOption(Redis::OPT_PREFIX))->toBe('acme:');
})->with([
    'stock' => [false, PhpRedisConnection::class],
    'recovering' => [true, ResilientPhpRedisConnection::class],
]);

it('reports whether this Laravel version recovers lost connections on its own', function (): void {
    expect(ResilientPhpRedisConnector::frameworkRecoversLostConnections())
        ->toBe(method_exists(PhpRedisConnection::class, 'isRetryable'));
});

it('closes the socket a failed attempt leaves, so a recovery adds none to the pool', function (string $ignoreArguments): void {
    $previous = ini_set('zend.exception_ignore_args', $ignoreArguments);
    $server = FakeRedisServer::start(['serve-then-stall:2', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1]);

    try {
        connectorReportingTo($reported)->connect($config, [])->get('key');

        // phpredis opens connection 2 inside the pconnect() whose liveness check failed.
        $connection = connectorReportingTo($reported, stallingClock())->connect($config, []);

        expect($server->hungUp(2))->toBeTrue()
            ->and($connection->get('key'))->toBeNull()
            ->and($server->acceptedConnections())->toBe(3);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previous);
    }
})->with([
    'a trace that keeps call arguments' => '0',
    'a trace without call arguments' => '1',
]);

it('leaves open a persistent stream that phpredis pooling is off for, since another client may share it', function (): void {
    $previous = ini_set('redis.pconnect.pooling_enabled', '0');
    // One TCP connection serves both clients, and refuses the second client's AUTH.
    $server = FakeRedisServer::start(['serve-rejecting:99:AUTH']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random()]);

    try {
        $first = connectorReportingTo($reported)->connect($config, []);

        $connector = connectorReportingTo($reported);
        expect(fn (): PhpRedisConnection => $connector->connect([...$config, 'password' => 'secret'], []))
            ->toThrow(RedisException::class, 'NOPERM');

        expect($first->ping())->toBeTrue()
            ->and($server->acceptedConnections())->toBe(1);
    } finally {
        ini_set('redis.pconnect.pooling_enabled', (string) $previous);
    }
});

it("bounds the AUTH phpredis sends while it closes a failed attempt's socket, so the retry still starts in time", function (): void {
    // Laravel passes credentials in the context only with TLS. Connection 1 answers AUTH, SELECT and GET, then goes silent.
    // Connection 2 is the replacement phpredis opens inside the failed pconnect(), and it never answers the AUTH that
    // close() sends.
    $server = FakeRedisServer::start(['serve-then-stall:3', 'serve-then-stall:0', 'serve'], tls: true);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 1.0], tls: true);
    $config['context']['auth'] = 'secret';

    connectorReportingTo($reported)->connect($config, [])->get('key');

    $startedAt = microtime(true);
    $connection = connectorReportingTo($reported, stallingClock(stalledReadings: 3))->connect($config, []);

    expect(microtime(true) - $startedAt)->toBeLessThan(1.5)
        ->and($server->hungUp(2))->toBeTrue()
        ->and($connection->get('key'))->toBeNull()
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->reason)->toBe('stale_pooled_socket');
});

it("leaves open a failed attempt's socket whose AUTH the server refuses while it closes, and recovers", function (): void {
    // Connection 2, the replacement phpredis opens inside the failed pconnect(), refuses the AUTH close() sends,
    // so phpredis keeps it open and it gets its read timeout back before it can return to the pool.
    $server = FakeRedisServer::start(['serve-then-stall:3', 'error:WRONGPASS invalid username-password pair or user is disabled.', 'serve'], tls: true);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1], tls: true);
    $config['context']['auth'] = 'secret';

    connectorReportingTo($reported)->connect($config, [])->get('key');

    $connection = connectorReportingTo($reported, stallingClock(stalledReadings: 3))->connect($config, []);

    expect($connection->get('key'))->toBeNull()
        ->and($server->hungUp(2))->toBeFalse()
        ->and($reported[0]->reason)->toBe('stale_pooled_socket');
});

it("gives a failed attempt's socket that stays open the read timeout it had, so the next client's liveness check still times out", function (): void {
    // Connection 1 goes silent after AUTH, SELECT and GET. Connection 2 is the replacement phpredis opens inside the failed
    // pconnect(), with no read timeout of its own, so PHP's default_socket_timeout bounds its reads. It refuses the AUTH
    // close() sends, which keeps it open, and answers every later command a second and a half late.
    $server = FakeRedisServer::start(['serve-then-stall:3', 'serve-rejecting-slow:1500:AUTH', 'serve'], tls: true);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1], tls: true);
    $config['context']['auth'] = 'secret';
    $defaultSocketTimeout = ini_set('default_socket_timeout', '1');

    try {
        connectorReportingTo($reported)->connect($config, [])->get('key');
        unset($config['read_timeout']);
        connectorReportingTo($reported, stallingClock(stalledReadings: 3))->connect($config, [])->get('key');

        // A client without credentials pops connection 2 and sends only the ECHO, which times out after a second.
        unset($config['context']['auth']);
        connectorReportingTo($reported)->connect($config, [])->get('key');
    } finally {
        ini_set('default_socket_timeout', (string) $defaultSocketTimeout);
    }

    expect($server->acceptedConnections())->toBe(5)
        ->and($reported)->toHaveCount(2)
        ->and($reported[1]->reason)->toBe('stale_pooled_socket');
});

it('waits about a second on a pooled socket whose server went silent, however long the read timeout', function (): void {
    $server = FakeRedisServer::start(['serve-then-stall:2', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 5.0]);

    // The connection returns its socket to the pool when it is destroyed at the end of the statement.
    connectorReportingTo($reported, recoverLostConnections: true)->connect($config, [])->get('key');

    $startedAt = hrtime(true);
    $connection = connectorReportingTo($reported, recoverLostConnections: true)->connect($config, []);
    $elapsedMilliseconds = (hrtime(true) - $startedAt) / 1e6;

    expect($connection->get('key'))->toBeNull()
        ->and($elapsedMilliseconds)->toBeGreaterThanOrEqual(1000.0)->toBeLessThan(2500.0)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->reason)->toBe('stale_pooled_socket');
});

it('keeps a read timeout under a second on a socket it returns to the pool', function (): void {
    $server = FakeRedisServer::start(['serve-then-stall:2', 'serve']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 0.1]);

    connectorReportingTo($reported, recoverLostConnections: true)->connect($config, [])->get('key');

    $startedAt = hrtime(true);
    $connection = connectorReportingTo($reported, recoverLostConnections: true)->connect($config, []);

    // The liveness check fails after a tenth of a second, fast for the retry policy, which reports a plain read error.
    expect($connection->get('key'))->toBeNull()
        ->and((hrtime(true) - $startedAt) / 1e6)->toBeLessThan(800.0)
        ->and($reported)->toHaveCount(1)
        ->and($reported[0]->reason)->toBe('read_error');
});

it('gives a pooled socket it reuses the read timeout back before AUTH and SELECT run on it', function (): void {
    $server = FakeRedisServer::start(['serve-slow:1500:SELECT']);
    $reported = [];
    $config = $server->config(['persistent' => true, 'persistent_id' => Str::random(), 'read_timeout' => 5.0]);

    connectorReportingTo($reported, recoverLostConnections: true)->connect($config, [])->get('key');

    // The reused socket answers the liveness check at once and the SELECT after a second and a half.
    expect(connectorReportingTo($reported, recoverLostConnections: true)->connect($config, [])->get('key'))->toBeNull()
        ->and($server->acceptedConnections())->toBe(1)
        ->and($reported)->toBeEmpty();
});
