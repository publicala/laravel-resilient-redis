# Laravel Resilient Redis

[![Latest Version on Packagist](https://img.shields.io/packagist/v/publicala/laravel-resilient-redis.svg)](https://packagist.org/packages/publicala/laravel-resilient-redis)
[![CI](https://github.com/publicala/laravel-resilient-redis/actions/workflows/ci.yml/badge.svg)](https://github.com/publicala/laravel-resilient-redis/actions/workflows/ci.yml)
[![License](https://img.shields.io/packagist/l/publicala/laravel-resilient-redis.svg)](LICENSE)

A managed Redis or Valkey drops connections now and then: a pooled socket goes stale, a TLS handshake gets reset, a failover moves the primary. Laravel retries a read that loses its connection mid-command (on 13.28 and later), but before 13.47 it never retries the **connect** itself, and from 13.47 it tries once more without a wait, so the request, job or Horizon worker that happened to open the connection can still fail.

This package retries a phpredis connect that fails fast and transiently, and, when a connection opts in, one that times out once. It recovers a command that loses its connection on every Laravel version it supports. Install it and every standalone phpredis connection uses it. No code changes.

```bash
composer require publicala/laravel-resilient-redis
```

## What it does

### Retries a connect that fails fast

Every connect Laravel's phpredis connector makes goes through the package: the first one, and each rebuild after a connection loses the server. A failed connect gets up to 2 more attempts, after a random wait of 100–200 ms, then 100–400 ms, when the failure is one that ends within milliseconds and usually clears by itself:

| Failure | Typical cause |
| --- | --- |
| `read error on connection`, `Connection lost`, `went away` during AUTH or SELECT | The server dropped a pooled (persistent) socket |
| `SSL: Connection reset by peer`, `SSL: Broken pipe` | A TLS frontend reset the handshake |
| `Connection refused`, a missing Unix socket | The server is restarting |
| `Temporary failure in name resolution` (glibc), `getaddrinfo for ... failed: Try again` (musl, as on Alpine) | The resolver failed for now |

The forms above are matched by their message, so a lasting misconfiguration that produces one (a wrong port answers `Connection refused`) fails only after the retries: the time of two more attempts, plus at most 0.6 seconds of waiting between them.

The package **never retries** these failures:

- **A timeout.** A connect or TLS handshake that timed out may be lost packets, but it is also what an overloaded server or TLS frontend produces, and there another attempt doubles the wait and adds a handshake to the pile. A connection can opt in to one retry of a timeout (below).
- **A stall.** A failure that took a second or more (a server that accepts the socket and never answers) would only stall again. Two exceptions: a DNS failure, since the resolver takes its own timeout to fail, and a pooled socket whose server went silent (below). Both may be retried whatever their duration, within the window below.
- **A configuration error.** Wrong credentials (`WRONGPASS`, `NOAUTH`), a certificate that does not verify, a server that does not speak TLS, a host name that does not exist.
- **Anything else.** A failure the package cannot name is rethrown as is.

Laravel 13.47 and later connect a second time on their own after some of these failures. The package makes every attempt itself, whether its lost-connection recovery (below) is on or off, so a connect never takes more attempts than the connection allows.

No attempt starts 6 seconds or more after the first one began. A resolver that times out after 5 seconds gets one retry, a slower one gets none, and a resolver that fails fast gets up to two.

### Retries a connect that timed out, once, when the connection opts in

A connect or TLS handshake that times out once in a while met a lost packet or a busy moment, and a fresh attempt usually gets through. One that times out again meets a server or a network that is down, where every retry adds to the wait and another handshake to an overloaded frontend. A connection that sets `connect_retry_timeouts` to `true` gives an attempt that timed out one more attempt, after the same random wait, when all of these hold:

- The connection allows retries (`connect_retries` above 0).
- No earlier attempt of the same connect timed out.
- The retry can wait out the whole connect `timeout` before the window closes. A `timeout` of 3 seconds or more leaves no room for it with the default window, and a `timeout` of `0`, which waits for `default_socket_timeout`, gets none.
- No PHP process that shares the cooldown (below) has spent its timeout retry on the same endpoint (the host as phpredis connects to it, with its scheme, and the port) in the last minute, or a connect to it succeeded since.

Once a connect met a timeout, its later attempts wait for their setup replies (AUTH, SELECT, CLIENT SETNAME) only until the window closes, at least 0.1 seconds, and a client that connects gets its own read timeout back. A connect that took the timeout retry therefore gives up within about the window: with the defaults, after about 4.2 seconds when both handshakes time out, and by about 6 seconds when the retry connects and the server then stops answering.

The last rule keeps an outage cheap. The retry is spent when it is granted, before the wait, so another connect to the same endpoint that times out meanwhile finds it spent (two processes whose connects time out at the same instant can both take it), and a connect that met a timeout and then failed another way spends it too. Later connects to that endpoint then fail after one attempt, and each connect that gives up after a timeout starts the minute again, so while the server stays down they pay the extra attempt at most once a minute, not once per connect. A server's error reply that mentions a timeout is the server answering, and is never taken for a timed-out connect. A recovery on the retry is reported with the reason `timed_out`.

The cooldown is shared by the PHP processes that run as the same user and see the same temporary directory: PHP-FPM requests, which start without the memory of the requests before them, scheduled commands, queue workers, Horizon and Octane. Each endpoint gets an empty file in `laravel-resilient-redis-<uid>` under `sys_get_temp_dir()`, whose modification time is the spend, so the minute lasts between 60 and 61 seconds there. A connect that succeeds removes its endpoint's file, and one that finds none pays a single file lookup. A long-running process still remembers its own spend until its minute ends or one of its own connects succeeds. The connector creates the directory for the user alone, and uses it only while it is a directory, not a link, that the user owns and nobody else can enter, in a parent that only the user or root owns and that nobody else can write to without the sticky bit (as `/tmp` has). The posix extension tells the connector who the user is, so without it the cooldown is not shared. Otherwise, and whenever the filesystem fails, each process keeps its own cooldown, and a connect ends as it would have without the file. A file that cannot be removed holds the retry back until its minute ends. Processes that run as different users, or see different temporary directories (separate containers, systemd's `PrivateTmp`), do not share. Containers that mount the same temporary directory and run as the same numeric user do. Only connections that set `connect_retry_timeouts` read or write the file, so give every connection to an endpoint the same setting.

### Retries a pooled socket whose server went silent

phpredis checks a pooled (persistent) socket with an `ECHO` before it reuses it, after an `AUTH` when the credentials sit in the stream context. When the server or something between vanished without closing the socket, nothing answers, and `pconnect()` throws `read error on connection` once the socket's read timeout runs out. When an attempt fails this way after a second or more, it gets one more attempt, without the pool, within the same window, and a recovery on that attempt is reported with the reason `stale_pooled_socket`. A recovery reports the failure just before the attempt that succeeded, so one that took a third attempt names that later failure instead. The check waits the read timeout the socket went back to the pool with. A connection with `recover_lost_connections` on shortens its socket's read timeout to one second when it is destroyed, so the retry starts about 1.2 seconds after the first attempt. A socket another client left in the pool keeps its own read timeout: with a `read_timeout` of 5 seconds the retry starts about 5.2 seconds after the first attempt. The window is checked against the elapsed time plus the wait before the retry, so a read timeout close to 6 seconds leaves no room for it. Once the check passes, the connector gives the socket the connection's `read_timeout` back, or `default_socket_timeout` when it sets none. A pooled socket that fails faster keeps the fast rules above and its reason `read_error`, and its retry connects without the pool too.

The retry opens a socket of its own instead of taking another from the pool. phpredis hands out its oldest pooled socket first, and a server that dropped one socket silently usually dropped the others with it. The retry's socket is not persistent and closes when the client is destroyed. The pool's other stale sockets stay in the pool, and a later connect that takes one waits for the check again and retries the same way.

The package tells this failure apart by where phpredis raised it: a fresh `pconnect()` sends no command, so a read error from `pconnect()` itself comes from the liveness check. A server that stalls on AUTH or SELECT on a fresh socket raises it from the call that sent the command (`auth()` or `select()`, which also sends the AUTH for credentials in the stream context), so that slow failure is not retried. When the server itself has stopped answering, the retry stalls on its first command too, so the connect fails after about two read timeouts instead of one. Laravel sends AUTH only with a `password`, SELECT only with a `database` and CLIENT SETNAME only with a `name`, so a connection with none of them connects on the retry's socket, and the stall surfaces on its next command.

### Closes the socket a failed attempt leaves

When a pooled socket fails its check, phpredis opens a replacement inside the same `pconnect()` and then throws, so the failed client holds a socket. The package closes it before the next attempt. Otherwise it would return to the pool when the client is destroyed, so every recovery would add a socket to the pool. A client whose connect failed outright holds no socket and is left alone. With phpredis pooling off (`redis.pconnect.pooling_enabled=0`), PHP shares one persistent stream between the clients that name the same `persistent_id`, so a persistent client's socket is left open. With credentials in the stream context, phpredis sends AUTH before it closes a socket, and the package gives that AUTH 0.1 seconds, so a socket that went silent does not hold the retry back.

### Gives every connection a connect timeout

A connection with no `timeout` gets one of 2 seconds. Without it, a connect to an unreachable host waits for PHP's `default_socket_timeout`, 60 seconds by default, and holds the worker that long. A `timeout` you set, `0` included, is kept.

### Recovers a lost connection

Laravel 13.28 and later rebuild a phpredis client that loses its connection mid-command and run a read once more. The package does the same on every Laravel version, in place of Laravel's own recovery, and more conservatively:

- **Reads only.** A read (`GET`, `HGETALL`, `ZRANGE` and the like) runs once more on the rebuilt client. A read that failed after a second or more, typically by waiting out its read timeout, on a socket that answered within the last 5 seconds is not replayed either: the server is stalling, and another wait would double the delay. On a socket that sat idle longer, something between (a NAT or a load balancer) may have dropped the connection without closing it, so that read is replayed. A write (`SET`, `INCR`, `EVAL`, a queue push) is never replayed, because the server may have run it before the reply was lost. The client is still rebuilt, so the next command works.
- **Never inside a WATCH, a MULTI or a pipeline.** The watch dies with the old socket, and a queued command would run outside its batch, so the error is rethrown after the rebuild. When the package cannot tell whether a WATCH is still open (one a pipeline sent, or an UNWATCH a pipeline queued), it treats the watch as open, which only costs the replay. A `WATCH`, `MULTI`, `EXEC` or `DISCARD` sent through `executeRaw()` counts too. A pipeline callback gets phpredis's own client, so a `WATCH` it sends there is not seen. A pipeline counts as one that may have sent a `WATCH` unless it ran a callback, returned replies none of which is `true` (phpredis's reply to an accepted `WATCH`, and to a write such as `SET`), and its callback ran no pipeline of its own on that client. A pipeline of reads, or a transaction run through the connection inside a pipeline as the Redis queue's bulk push does, does not count. After a pipeline that counts, a transaction whose `MULTI` loses the connection is not opened again until a transaction or a rebuild has ended every watch. When a read after such a pipeline recovers on a rebuilt client, the next `MULTI` (through `transaction()`, `multi()` or `executeRaw()`) throws `Publicala\ResilientRedis\LostWatchException` once, because a watch the pipeline sent died with the old socket. A `WATCH` sent on phpredis's client after the callback returned, or by a callback that ran its own `exec()` and then called `clearTransferredBytes()`, is not seen. A `WATCH` or `UNWATCH` sent through the connection, or `disconnect()`, clears it.
- **The rebuilt client keeps its state.** The prefix, serializer, compression, `OPT_PACK_IGNORE_NUMBERS` (phpredis 6.2 and later) and read timeout a caller set at runtime, and a database chosen with `SELECT`, through phpredis or `executeRaw()`, carry over. A raw `SELECT` queued in a pipeline or a transaction is followed once the batch runs, through `CLIENT INFO` (Redis 6.2 and later, and Valkey). `withoutSerializationOrCompression()` stays raw across a rebuild.
- **The original error wins.** When the rebuild itself fails, the command's own error is rethrown, since for a write it is the one that says the server may have applied it. A failed rebuild dispatches `Publicala\ResilientRedis\Events\RebuildFailed` (below), and the exception handler gets only the command's error.

TLS resets that phpredis reports as a PHP warning (`Redis::get(): SSL: Connection reset by peer`) count as a lost connection, as they do on Laravel 13.31 and later.

A protocol error (`protocol error, got 'X' as reply type byte`) counts as a lost connection too. phpredis raises it when the reply stream goes out of step, typically when the connection breaks mid-reply, and it leaves the socket open. The package closes a socket left open this way, except a persistent stream that other clients share because phpredis pooling is off: that one stays open, and the rebuilt client connects on a socket of its own. A connect that fails this way is not retried, since a server that does not speak Redis answers the same.

A lost client that still holds its socket is closed before it is replaced. Otherwise phpredis returns a persistent client's socket to its pool, where the next connect would reuse it.

Laravel's `command_retries` is not used while the recovery is on, so no write is replayed. Turn `recover_lost_connections` off to keep Laravel's own recovery instead.

### Reports each recovery and each failed connect

Each recovered connect dispatches `Publicala\ResilientRedis\Events\ConnectRecovered`, and each connect that fails on its last attempt dispatches `Publicala\ResilientRedis\Events\ConnectFailed` before its error is rethrown. Each read the package runs again after a lost connection dispatches `Publicala\ResilientRedis\Events\CommandRecovered`. A command whose client could not be rebuilt dispatches `Publicala\ResilientRedis\Events\RebuildFailed`, with the reason the command lost its connection. A pipeline or transaction opened again is not reported, and neither is anything that happens inside a listener of these events, so a listener that uses Redis during an outage cannot set off another. By default the package also logs one warning per event:

```text
redis.connect.recovered {"host":"tls://cache.example.com","port":6379,"database":0,"persistent":true,"attempts":2,"milliseconds":143,"reason":"read_error"}
redis.connect.failed {"host":"tls://cache.example.com","port":6379,"database":0,"persistent":true,"attempts":1,"milliseconds":2004,"lastAttemptMilliseconds":2003,"reason":"timed_out"}
redis.command.recovered {"connection":"cache","command":"get","milliseconds":12,"reason":"connection_reset"}
redis.rebuild.failed {"connection":"cache","reason":"connection_reset"}
```

The events carry a reason code, never the exception text, arguments or credentials. A failed connect's reason is `timed_out` for a connect, TLS handshake or read that timed out with that text, and so is a recovery's when the attempt before it timed out, a retry reason for a failure the retry recognizes, and `unclassified` otherwise. phpredis reports a read that times out during `AUTH` or `SELECT` as a read error, so `lastAttemptMilliseconds`, the length of the last attempt, tells a timeout apart from a fast failure. `milliseconds` runs from the first attempt to the end of the last one. `persistent` is the connection's setting, also when a recovery connected on the retry's own socket. A failing listener is reported and never changes the outcome of the Redis call.

## Replacing a custom connector

If your application registers its own phpredis connector (`Redis::extend('phpredis', ...)` or a `RedisManager::extend()` call in a service provider), remove it when you install the package. Both register the same driver, and the one registered last wins.

## Configuration

The defaults need no configuration. To tune the connect retry, set these keys on a connection in `config/database.php`:

```php
'redis' => [
    'client' => 'phpredis',

    'default' => [
        'host' => env('REDIS_HOST', '127.0.0.1'),
        // ...
        'timeout' => (float) env('REDIS_TIMEOUT', 2.0),
        'connect_retries' => 2,          // attempts after the first one, 0 turns the retry off
        'connect_retry_window' => 6.0,   // seconds after the first attempt within which a retry may start
        'connect_retry_timeouts' => false, // true gives a timed-out connect one more attempt
    ],
],
```

Laravel merges a connection's keys with `redis.options` and then with the connection's own `options`, in that order, so a key in `redis.options` applies to every connection and overrides the connection's top-level value. To override it for one connection, set it in that connection's `options`.

The package's own switches live in `config/resilient-redis.php`. Each one reads an environment variable, so you rarely need to publish the file:

| Key | Environment variable | Default | Effect |
| --- | --- | --- | --- |
| `enabled` | `RESILIENT_REDIS_ENABLED` | `true` | When false, phpredis uses Laravel's stock connector, as if the package were not installed |
| `recover_lost_connections` | `RESILIENT_REDIS_RECOVER_LOST_CONNECTIONS` | `true` | The lost-connection recovery. When false, phpredis connections keep Laravel's own handling of a command that loses its connection. The connect retries stay the package's |
| `log_recoveries` | `RESILIENT_REDIS_LOG_RECOVERIES` | `true` | One warning per recovery and per failed connect or rebuild |

```bash
php artisan vendor:publish --tag=resilient-redis-config
```

A changed switch takes effect once the config cache is rebuilt and long-running workers (queue, Horizon, Octane) restart.

### Recommended connection settings

- **`timeout`**: keep it short (2 seconds). It bounds the TCP connect and the TLS handshake. It does not bound name resolution or the replies to AUTH and SELECT.
- **`read_timeout`**: set one (for example 5 seconds) when a request has a hard deadline, such as Octane's `max_execution_time`, and the connection runs no blocking commands (`BLPOP` with a timeout, a queue with `block_for`). Without it, a reply that never comes waits for `default_socket_timeout`. With `recover_lost_connections` off, it also bounds phpredis's liveness check on a pooled socket the connection used, so keep it well under the retry window (5 seconds with the default 6) for a silent pooled socket to get its retry.
- **`persistent`**: reusing sockets across requests saves a TLS handshake per request. A pooled socket the server dropped is the failure this package retries best. One the server abandoned silently costs about a second before its retry.
- **`redis.pconnect.pool_pattern`**: phpredis pools sockets by host and port, and reuses a pooled socket with the read timeout last set on it, which only phpredis's liveness check waits. Once the check passes, the connector gives the socket the connection's own `read_timeout`, or `default_socket_timeout` when it sets none, so connections with different read timeouts (a queue connection whose blocking commands need no cut) can share a pool.

## Limits

- **phpredis only.** Predis connections are left alone.
- **Redis Cluster** connections use Laravel's stock path.
- **Outside the recovery:** `scan` and its variants, `subscribe`, calls made on `client()` directly, and a pipeline or transaction opened without a callback (it returns the raw client). `executeRaw()` rebuilds the client but is never replayed.
- **phpredis retries on its own.** It reconnects an idle socket it finds closed before sending a command (`max_retries`, 10 by default), without going through Laravel's connector, so the package neither retries nor reports those reconnects. A `max_retries` you configure is applied after the connect, which Laravel 11 does not do.
- **A `SELECT` sent inside a pipeline or transaction whose socket drops while it runs** is not carried over. phpredis reports no database once the socket is gone, so the rebuilt client keeps the last database confirmed before the batch.
- **A `SELECT` inside a transaction that runs inside a pipeline** is not tracked by phpredis, which keeps reporting the database from before the pipeline. A rebuilt client returns to that database, as phpredis's own reconnect does.
- **A failed `SELECT` or `AUTH` that phpredis reports as `false` instead of an exception** still goes unnoticed, as it does in Laravel.

## Compatibility

The package supports the versions publica.la runs in production, CI and local development, and adds a version when one of them adopts it.

| | Supported |
| --- | --- |
| PHP | 8.3, 8.4, 8.5 |
| Laravel | 11.48 and later 11.x, 12.64 and later 12.x, 13.23 and later 13.x |
| phpredis | 6.0.1, 6.3.0 |
| Server | Valkey 8.1.2, 9.0.0 |

PHP 8.3 runs with Laravel 11 and 12, PHP 8.4 with Laravel 12 and 13, and PHP 8.5 with Laravel 13. CI tests each of these pairs, the oldest Laravel release of each major, and the latest.

phpredis 5 is not supported: after a read error it still reports the client as connected, and `close()` reconnects it. Ubuntu 24.04 packages phpredis 5.3.7, so on its stock PHP install 6.3 with `pecl install redis` or from the [ondrej/php](https://launchpad.net/~ondrej/+archive/ubuntu/php) PPA.

## Testing

The suite drives real phpredis clients against a scripted RESP server it starts itself, and against a real Valkey or Redis on port 6390:

```bash
docker run --rm -d -p 6390:6379 valkey/valkey:9.0.0
composer test
```

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

MIT. See [LICENSE](LICENSE). The lost-connection recovery adapts code from the Laravel framework, also MIT.
