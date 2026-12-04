<?php

declare(strict_types=1);

use Publicala\ResilientRedis\ConnectRetryPolicy;
use Publicala\ResilientRedis\Failure;

it('allows two retries within six seconds when the connection sets nothing', function (): void {
    $policy = ConnectRetryPolicy::fromConfig([]);

    expect($policy->retries)->toBe(2)
        ->and($policy->windowMilliseconds)->toBe(6000.0);
});

it('reads the retries, the window, the connect timeout and the timeout retry from the connection config', function (): void {
    $policy = ConnectRetryPolicy::fromConfig(['connect_retries' => '4', 'connect_retry_window' => '2.5', 'timeout' => '0.5', 'connect_retry_timeouts' => 'true']);

    expect($policy->retries)->toBe(4)
        ->and($policy->windowMilliseconds)->toBe(2500.0)
        ->and($policy->timeoutMilliseconds)->toBe(500.0)
        ->and($policy->retriesTimeouts)->toBeTrue();
});

it('leaves the timeout retry off unless the connection turns it on', function (): void {
    expect(ConnectRetryPolicy::fromConfig([])->retriesTimeouts)->toBeFalse()
        ->and(ConnectRetryPolicy::fromConfig(['connect_retry_timeouts' => 'off'])->retriesTimeouts)->toBeFalse();
});

it('treats a negative setting as zero', function (): void {
    $policy = ConnectRetryPolicy::fromConfig(['connect_retries' => -1, 'connect_retry_window' => -3, 'timeout' => -2]);

    expect($policy->retries)->toBe(0)
        ->and($policy->windowMilliseconds)->toBe(0.0)
        ->and($policy->timeoutMilliseconds)->toBe(0.0);
});

it('retries a fast transient failure while retries remain', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000);
    $reset = new ErrorException('Redis::pconnect(): SSL: Connection reset by peer');

    expect($policy->retryReason(1, $reset, 40))->toBe('connection_reset')
        ->and($policy->retryReason(2, $reset, 40))->toBe('connection_reset')
        ->and($policy->retryReason(3, $reset, 40))->toBeNull();
});

it('does not retry a transient failure that took a second or more, because it stalled', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000);
    $stall = new RedisException('read error on connection to cache.example.com:6379');

    expect($policy->retryReason(1, $stall, 999.9))->toBe('read_error')
        ->and($policy->retryReason(1, $stall, 1000))->toBeNull();
});

it('retries a stale pooled socket that stalled until the read timeout, on any attempt the connection allows', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000);
    $stale = raisedBy(new RedisException('read error on connection to cache.example.com:6379'), 'pconnect');

    expect($policy->retryReason(1, $stale, 5050))->toBe(Failure::STALE_POOLED_SOCKET)
        ->and($policy->retryReason(2, $stale, 5050))->toBe(Failure::STALE_POOLED_SOCKET)
        ->and($policy->retryReason(3, $stale, 5050))->toBeNull();
});

it('keeps the fast reason and every retry for a stale pooled socket that failed fast', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000);
    $stale = raisedBy(new RedisException('read error on connection to cache.example.com:6379'), 'pconnect');

    expect($policy->retryReason(1, $stale, 40))->toBe('read_error')
        ->and($policy->retryReason(2, $stale, 40))->toBe('read_error');
});

it('does not retry a stale pooled socket when the connection turns the retry off', function (): void {
    $policy = new ConnectRetryPolicy(retries: 0, windowMilliseconds: 6000);

    expect($policy->retryReason(1, raisedBy(new RedisException('read error on connection to cache.example.com:6379'), 'pconnect'), 5050))->toBeNull();
});

it('does not retry a server that stalled on AUTH or SELECT', function (string $method): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000);

    expect($policy->retryReason(1, raisedBy(new RedisException('read error on connection to cache.example.com:6379'), $method), 5050))->toBeNull();
})->with(['auth', 'select']);

it('retries a temporary DNS failure that took the resolver timeout', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000);
    $dns = new RedisException('php_network_getaddresses: getaddrinfo for cache.example.com failed: Temporary failure in name resolution');

    expect($policy->retryReason(1, $dns, 5000))->toBe(Failure::TEMPORARY_DNS);
});

it('never retries a failure it cannot name', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000);

    expect($policy->retryReason(1, new RedisException('WRONGPASS invalid username-password pair'), 5))->toBeNull();
});

it('starts an attempt only before the window closes', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000);

    expect($policy->allowsAttemptAt(5999.9))->toBeTrue()
        ->and($policy->allowsAttemptAt(6000))->toBeFalse();
});

it('retries a connect or TLS handshake that timed out once', function (Throwable $timeout): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000, timeoutMilliseconds: 2000, retriesTimeouts: true);

    expect($policy->retryReason(1, $timeout, 2000))->toBe(Failure::TIMED_OUT)
        ->and($policy->retryReason(2, $timeout, 2000))->toBe(Failure::TIMED_OUT);
})->with([
    'a TCP connect timeout' => [new RedisException('Connection timed out')],
    'a TLS handshake timeout' => [new ErrorException('Redis::pconnect(): SSL: Handshake timed out')],
]);

it('does not retry a timeout that follows a recent one', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000, timeoutMilliseconds: 2000, retriesTimeouts: true);

    expect($policy->retryReason(2, new RedisException('Connection timed out'), 2000, timedOutRecently: true))->toBeNull();
});

it('keeps the rules for a fast failure that follows a timeout', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000, timeoutMilliseconds: 2000, retriesTimeouts: true);

    expect($policy->retryReason(2, new RedisException('Connection refused'), 5, timedOutRecently: true))->toBe('connection_refused');
});

it('does not retry a timeout when the connection turns retries off', function (): void {
    $policy = new ConnectRetryPolicy(retries: 0, windowMilliseconds: 6000, timeoutMilliseconds: 2000, retriesTimeouts: true);

    expect($policy->retryReason(1, new RedisException('Connection timed out'), 2000))->toBeNull();
});

it('does not retry a timeout when the connection leaves the timeout retry off', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000, timeoutMilliseconds: 2000);

    expect($policy->retryReason(1, new RedisException('Connection timed out'), 2000))->toBeNull();
});

it('does not retry a timeout on a connection without a connect timeout, which waits for default_socket_timeout', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000, retriesTimeouts: true);

    expect($policy->retryReason(1, new RedisException('Connection timed out'), 60000))->toBeNull();
});

it('starts a retry after a timeout only when it can wait out the whole timeout before the window closes', function (): void {
    $policy = new ConnectRetryPolicy(retries: 2, windowMilliseconds: 6000, timeoutMilliseconds: 2000, retriesTimeouts: true);

    expect($policy->allowsAttemptAt(3999.9, Failure::TIMED_OUT))->toBeTrue()
        ->and($policy->allowsAttemptAt(4000, Failure::TIMED_OUT))->toBeFalse()
        ->and($policy->allowsAttemptAt(4000, 'connection_reset'))->toBeTrue();
});

it('waits a random time within a window that doubles per attempt and stops at one second', function (int $attempt, int $minimum, int $maximum): void {
    $policy = new ConnectRetryPolicy(retries: 5, windowMilliseconds: 60000);

    $delays = collect(range(1, 200))->map(fn (): int => $policy->backoffMilliseconds($attempt));

    expect($delays->min())->toBeGreaterThanOrEqual($minimum)
        ->and($delays->max())->toBeLessThanOrEqual($maximum)
        ->and($delays->unique()->count())->toBeGreaterThan(1);
})->with([
    'after the first attempt' => [1, 100, 200],
    'after the second attempt' => [2, 100, 400],
    'after the fourth attempt' => [4, 100, 1000],
]);
