<?php

declare(strict_types=1);

namespace Publicala\ResilientRedis;

use ErrorException;
use Illuminate\Support\Str;
use Redis;
use RedisException;
use Throwable;

/**
 * Names the phpredis failures this package recovers from.
 *
 * phpredis throws a RedisException for most socket failures, and reports
 * TLS and stream failures as PHP warnings named after the call that
 * raised them ("Redis::pconnect(): SSL: ..."), which Laravel's error
 * handler turns into an ErrorException.
 */
final class Failure
{
    public const string TEMPORARY_DNS = 'dns_temporary_failure';

    public const string STALE_POOLED_SOCKET = 'stale_pooled_socket';

    public const string TIMED_OUT = 'timed_out';

    public const string UNCLASSIFIED = 'unclassified';

    /**
     * Connect failures that end within milliseconds when a pooled socket or the server is briefly gone.
     *
     * @var array<string, string>
     */
    private const array FAST_CONNECT_FAILURES = [
        'read error on connection' => 'read_error',
        'socket error on read socket' => 'read_error',
        'went away' => 'server_went_away',
        'Connection lost' => 'connection_lost',
        'Connection reset by peer' => 'connection_reset',
        'Broken pipe' => 'broken_pipe',
        'Connection refused' => 'connection_refused',
        'No such file or directory' => 'socket_missing',
    ];

    /**
     * The command failures Laravel 13 treats as a lost connection, and a protocol
     * error, which leaves the client reading a reply stream out of step.
     *
     * @var array<string, string>
     */
    private const array LOST_CONNECTION = [
        'Connection lost' => 'connection_lost',
        'Connection reset by peer' => 'connection_reset',
        'read error on connection' => 'read_error',
        'Error while reading' => 'read_error',
        'went away' => 'server_went_away',
        'READONLY' => 'readonly_replica',
        'socket' => 'socket_error',
        'protocol error' => 'protocol_error',
    ];

    /**
     * The reason a connect that failed fast may be retried, or null when it may not.
     *
     * A timed-out connect or TLS handshake is not one of them: the retry
     * policy decides on a timeout by itself.
     */
    public static function retryableConnectReason(Throwable $e): ?string
    {
        if (! self::isFromPhpRedis($e) || self::isTimeout($e)) {
            return null;
        }

        // glibc names EAI_AGAIN "Temporary failure in name resolution", and musl names it "Try again".
        if (Str::contains($e->getMessage(), 'Temporary failure in name resolution') || preg_match('/getaddrinfo for \S+ failed: Try again$/', $e->getMessage()) === 1) {
            return self::TEMPORARY_DNS;
        }

        return self::reasonFor($e, self::FAST_CONNECT_FAILURES);
    }

    /**
     * The reason a connect failed, retried or not. A timed-out connect, TLS handshake or read is named before
     * the rest, and a failure this package does not name is unclassified.
     */
    public static function connectFailureReason(Throwable $e): string
    {
        if (self::isTimeout($e)) {
            return self::TIMED_OUT;
        }

        if (self::isStalePooledSocket($e)) {
            return self::STALE_POOLED_SOCKET;
        }

        return self::retryableConnectReason($e) ?? self::UNCLASSIFIED;
    }

    /**
     * Whether phpredis reports a connect, TLS handshake or read that timed out. A server's error reply that mentions a
     * timeout (a proxy's or a replica's) is the server answering, not the transport timing out.
     */
    public static function isTimeout(Throwable $e): bool
    {
        return self::isFromPhpRedis($e) && ! self::isServerErrorReply($e) && Str::contains($e->getMessage(), 'timed out');
    }

    /**
     * Whether a connect failed at the liveness check phpredis runs on a pooled socket.
     *
     * A fresh pconnect() opens the transport and sends no command, so a read error raised
     * by pconnect() itself comes from the check phpredis runs before it reuses a pooled
     * socket: an ECHO, after an AUTH when the credentials sit in the stream context.
     */
    public static function isStalePooledSocket(Throwable $e): bool
    {
        $frame = $e->getTrace()[0] ?? [];

        return $e instanceof RedisException
            && Str::contains($e->getMessage(), 'read error on connection')
            && ($frame['class'] ?? null) === Redis::class
            && $frame['function'] === 'pconnect';
    }

    /**
     * The reason a command failed on a lost connection, or null when the connection is intact.
     */
    public static function lostConnectionReason(Throwable $e): ?string
    {
        if (! self::isFromPhpRedis($e) || self::isServerErrorReply($e)) {
            return null;
        }

        return self::reasonFor($e, self::LOST_CONNECTION);
    }

    /**
     * phpredis refuses to reconnect a socket that holds a MULTI or a WATCH, because the new one would hold neither.
     */
    public static function isLostTransactionState(Throwable $e): bool
    {
        return Str::contains($e->getMessage(), 'MULTI/watching mode');
    }

    /**
     * Whether the exception carries an error reply from the server, which phpredis throws with the server's text
     * for any code but ERR (a module's, or one a script returns). Its own socket messages never start with an
     * all-caps code. READONLY is a reply too, from a primary demoted to replica, and stays a lost connection.
     */
    private static function isServerErrorReply(Throwable $e): bool
    {
        return $e instanceof RedisException
            && preg_match('/^[A-Z][A-Z0-9_-]+ /', $e->getMessage()) === 1
            && ! Str::startsWith($e->getMessage(), 'READONLY ');
    }

    private static function isFromPhpRedis(Throwable $e): bool
    {
        return $e instanceof RedisException
            || ($e instanceof ErrorException && Str::startsWith($e->getMessage(), 'Redis::'));
    }

    /**
     * @param  array<string, string>  $reasons
     */
    private static function reasonFor(Throwable $e, array $reasons): ?string
    {
        return collect($reasons)->first(
            fn (string $reason, string $message): bool => Str::contains($e->getMessage(), $message),
        );
    }
}
