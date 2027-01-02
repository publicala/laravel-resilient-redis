# Changelog

All notable changes to `publicala/laravel-resilient-redis`.

The top `## ` header is always the most recent version (`## vX.Y.Z`, exact), and that header is the source of truth the release workflow reads. Adding a new top block to this file is what cuts a release.

## v3.7.2

### Fixed

- Check Composer 2.11 before resolving dependencies in the checkout. Keep GitHub dependency updates working with the managed Composer version.

## v3.7.1

### Changed

- Contributors need Composer 2.11 or later. Dependency updates wait 14 days after each release. Applications that install this package keep their own Composer requirements and update policy.

## v3.7.0

### Changed

- **PHP processes share the timeout retry cooldown.** A process that spent its timeout retry on an endpoint, or gave up on a connect to it after a timeout, skipped the next timeout's retry for a minute, but PHP-FPM cleared that memory with each request, so during an outage every request waited out the retry, about twice the connect `timeout`, before it failed. Connections that set `connect_retry_timeouts` now share the cooldown, through an empty file per endpoint in a directory of the user's own under `sys_get_temp_dir()`, with the processes that run as the same user and see the same directory. During an outage, only the first request to time out, and any that time out at the same instant, take the retry, and every other request fails after one timeout. A timeout once in a while still gets its retry, and a connect that succeeds removes the endpoint's file. When the directory is not private to the user, its parent is not safe from other users, the posix extension is missing or the filesystem fails, each process keeps its own cooldown as before.

## v3.6.1

### Fixed

- **Laravel 13.47 and later no longer repeat a failed connect when `recover_lost_connections` is off.** From 13.47, Laravel's phpredis connector connects a second time after a lost connection. With the recovery off, the package went through that code, so its own attempts ran twice: 6 instead of 3 for a dropped socket, 2 for a connection with `connect_retries` set to `0`, and 2 for a stalled server, which doubled the wait. The package now makes every attempt itself with the recovery on or off. Applications that keep the recovery on, the default, were not affected.

## v3.6.0

### Added

- **A connection can give a connect that timed out one more attempt.** Across production applications with a 2 second `timeout`, nearly every failed connect turned out to be a single timeout that the next connect got past, while a server that was really down timed out every connect for minutes. With `connect_retry_timeouts` set to `true`, a timed-out attempt gets one retry when the connection allows retries, no earlier attempt of the same connect timed out, the retry can wait out the whole `timeout` before the retry window closes, and the process has not spent its timeout retry on the same endpoint in the last minute without a connect to it succeeding since. After a timeout, the connect's setup replies wait only until the window closes, so it gives up within about the window. The retry is spent before the wait, so overlapping connects in one process take it once, and a connect that met a timeout spends it however it ends. PHP-FPM clears that memory with each request. A recovery on the retry is reported with the reason `timed_out`. The setting is off by default, so a connect that times out still fails after one attempt.

### Fixed

- **A server's error reply that mentions a timeout is not a timed-out connect.** A reply such as `MASTERDOWN ... timed out` during AUTH or SELECT was reported with the reason `timed_out`. It is now `unclassified`, like the server's other error replies.

## v3.5.1

### Changed

- **PHPStan 2.3.7 or later in the development toolchain.** The type coverage step works on PHPStan 2.3.7, so the hold below 2.3.6 that v3.0.3 added is lifted. The constraint is a development dependency, so applications that install the package resolve nothing new.

## v3.5.0

### Changed

- **A pipeline whose replies show no `WATCH` no longer stops the next transaction.** Every pipeline counted as one that may have sent a `WATCH` on phpredis's client, so after a read recovered on a rebuilt client, the next `MULTI` threw `LostWatchException` even when no pipeline had watched anything. The Redis queue's bulk push (`Queue::bulk()`, `Bus::batch()`) runs a transaction inside a pipeline, so the first batch dispatched after a recovered read failed, and so did the next `Cache::putMany()`. A pipeline now counts only when it ran without a callback, failed, returned a reply that is `true` (phpredis's reply to an accepted `WATCH`, and to a write such as `SET`), or its callback ran a pipeline of its own on the client. A transaction whose `MULTI` loses the connection after a pipeline that does not count is opened again on the rebuilt client.

## v3.4.1

v3.4.0 was never tagged, because its CI run failed on an arm64 test job that hung. Its changes ship in this release.

### Added

- **A connect that fails on its last attempt dispatches `ConnectFailed`.** A failed connect reached the exception handler with no duration, so a connect timeout could not be told apart from a fast failure, nor counted against the attempts it took. The event carries the host, port, database, `persistent`, the attempts, the time from the first attempt to the end of the last one, the length of the last attempt and a reason (`timed_out`, a retry reason, or `unclassified`). It goes through the same guard as the recovery events and is logged as `redis.connect.failed` with `log_recoveries` on. The connect's own error is still rethrown.

### Changed

- **The arm64 test jobs run on the latest PHP 8.3 patch release.** setup-php kept the runner image's PHP 8.3.6, which peeks at a TLS stream on a blocking socket, so a TLS test could hang until the job timed out. No change for consumers.

## v3.4.0

Never tagged. Its changes ship in v3.4.1.

## v3.3.0

### Changed

- **A silent pooled socket costs about a second, not a read timeout.** phpredis checks a pooled socket with an `ECHO` under the read timeout the socket went back to the pool with, so on a socket the server went silent on, the connect waited the whole read timeout before its retry. A connection with `recover_lost_connections` on now shortens its socket's read timeout to one second when it is destroyed and the socket goes back to the pool, so the retry starts about 1.2 seconds after the first attempt. A socket left by a client without the package's recovery keeps its own read timeout.

### Fixed

- **A reused pooled socket gets the connection's own read timeout.** phpredis keeps the read timeout last set on a pooled socket, and Laravel applies only a `read_timeout` the connection sets, so a connection without one used the timeout of the connection that held the socket before it, and a blocking command could be cut short. The connector now gives every persistent client the connection's `read_timeout`, or `default_socket_timeout` when it sets none.

## v3.2.0

### Changed

- **A read that waits out its read timeout on a socket that just answered is not replayed.** The server is stalling, so running the read again doubled the wait before the request failed. A slow read on a socket that received nothing for 5 seconds or more is still replayed, since a NAT or a load balancer may have dropped the connection without closing it. Only bytes the client received count as an answer, so a local call or an empty pipeline does not make an idle socket look active. The client is rebuilt either way, and a read that fails within a second is replayed as before, however long the rebuild takes.
- **After a pipeline, a transaction whose `MULTI` loses the connection is not opened again.** A pipeline callback receives phpredis's own client, so a `WATCH` sent there never passed through the connection, and a transaction whose `MULTI` lost the connection was opened again on a rebuilt client without it, overwriting a value another client had changed. After a pipeline, such a transaction now fails until a transaction or a rebuild has ended every watch. When a read after a pipeline recovers on a rebuilt client, the next `MULTI` throws `LostWatchException` once, since a watch the pipeline sent died with the old socket. A `WATCH`, `UNWATCH`, `MULTI`, `EXEC` or `DISCARD` sent through `executeRaw()` is tracked like its phpredis method, queued in a batch or not, so a read queued in a raw transaction or sent under a raw watch is not replayed. A raw `EXEC` ends the raw transaction even when the server answers with an error such as `EXECABORT`, and a raw `DISCARD` ends it only when the server accepts it. A raw `MULTI` a pipeline queued is forgotten when the callback throws before the pipeline runs.
- **A failed rebuild dispatches `RebuildFailed` instead of going to the exception handler.** When the rebuild after a lost connection failed, its error was reported through `report()`, which a reporter that uses Redis could set off again, one connect timeout per level, and an outage put two exceptions per failed command in the error tracker. The event carries the connection and the reason the command lost its connection, goes through the same guard as the recovery events, and is logged as `redis.rebuild.failed` with `log_recoveries` on. The command's own error is still the one rethrown.

### Fixed

- **A raw `SELECT` carries over a rebuild.** phpredis does not see a `SELECT` sent through `executeRaw()`, so it kept reporting the old database, and both the package's rebuild and phpredis's own reconnect returned to it: a replayed read answered from the wrong database. The connection now selects the same database through phpredis after a raw `SELECT` succeeds. A raw `SELECT` a pipeline, a transaction or a raw `MULTI` queued is followed once the batch or the raw transaction ends, by asking the server with `CLIENT INFO`, since phpredis does not report which queued command succeeded. The question waits for an open raw transaction to end, where it would queue.
- **A temporary DNS failure is recognized on musl.** musl (Alpine) reports `EAI_AGAIN` as `Try again`, not as glibc's `Temporary failure in name resolution`, so the connect retry gave up on it. The text counts only at the end of a `getaddrinfo` message.
- **More reads are replayed.** The range reads (`ZREVRANGE`, `ZRANGEBYSCORE`, `ZREVRANGEBYSCORE`, `ZRANGEBYLEX`, `ZREVRANGEBYLEX`), the samples (`ZRANDMEMBER`, `HRANDFIELD`), the set algebra that stores nothing (`ZDIFF`, `ZINTER`, `ZUNION`, `ZINTERCARD`, `SINTERCARD`), `LCS`, `OBJECT`, `EXPIRETIME`, `PEXPIRETIME`, the read-only `GEORADIUS` and `SORT` variants, `ECHO` and `LASTSAVE` now run once more after a lost connection, like the reads already listed.
- **`Event::fake()` sees recovery events.** The events were dispatched through the dispatcher resolved when the first Redis connection was set up, so a dispatcher swapped in later, as `Event::fake()` does, never received them. The dispatcher is now resolved for each event.
- **A server error reply is never read as a lost connection.** phpredis throws an error reply with the server's own text for any code but `ERR`, so a module or a script whose error mentioned `socket`, `went away` or `Connection lost` rebuilt the client and replayed the read. A `RedisException` that starts with an all-caps error code is now left alone, except `READONLY`.
- **A rebuild leaves a shared persistent stream open.** With `redis.pconnect.pooling_enabled` off, PHP shares one persistent stream between the clients that name the same `persistent_id`. A rebuild after a `READONLY` reply or a protocol error closed that stream under the other clients, and a persistent rebuild would have taken the same stream back. The stream now stays open, and the rebuild connects on a socket of its own, whether `persistent` is set on the connection, in its `options` or in the global `redis.options`.
- **A rebuilt client keeps `OPT_PACK_IGNORE_NUMBERS` and a runtime read timeout.** With the PHP serializer and `OPT_PACK_IGNORE_NUMBERS` on, a number written after a rebuild was stored serialized (`i:2;`), so `INCR` refused it. A read timeout set at runtime went back to the configured one. Both carry over now. A client with no read timeout keeps none, so PHP's `default_socket_timeout` still applies.

## v3.1.0

### Changed

- **A pooled socket whose server went silent is retried once, on a socket of its own.** phpredis checks a pooled persistent socket with an `ECHO` before reusing it, and when nothing answers, `pconnect()` throws `read error on connection` after the socket's read timeout, which the package declined as a stall. A persistent attempt that fails this way after a second or more now gets one more attempt within the retry window, and a recovery on that attempt is reported with the reason `stale_pooled_socket`. Any retry after a failed liveness check, fast or slow, connects without the pool, since the pool hands out its oldest socket first and a server that dropped one socket silently usually dropped the others. A slow read error raised by `auth()` or `select()`, a server that stalls, is still not retried.
- **A failed connect attempt's socket is closed.** A pooled socket that fails its check makes phpredis open a replacement inside the same `pconnect()`. That socket used to return to the pool, so each recovery added one, or the retry took it back, depending on `zend.exception_ignore_args`. A persistent stream that phpredis pooling is off for may be shared, so it is left open, and the AUTH phpredis sends while closing with credentials in the stream context gets 0.1 seconds.
- **The README recommends `redis.pconnect.pool_pattern=i`** for connections on one server that set different read timeouts, since a pooled socket keeps the read timeout last set on it, and the liveness check runs before Laravel applies the connection's own.
- **The README no longer claims that 18 requests succeeded on a retried connect.** Those reconnects succeeded, but the requests behind them still failed.

## v3.0.3

### Changed

- **PHPStan below 2.3.6 in the development toolchain.** PHPStan 2.3.6 removed `AnalyserResult::getCollectedData()`, which `pest-plugin-type-coverage` 5.1.0 calls, so the type coverage step errors before it measures. The constraint is a development dependency, so applications that install the package resolve nothing new. Lift it once the plugin supports 2.3.6.

## v3.0.2

### Fixed

- **A transaction inside a pipeline runs.** Laravel's Redis queue pushes a bulk of jobs that way (`Queue::bulk()`, so every `Bus::batch()`), and phpredis returns the client from that inner `EXEC`, which threw a `TypeError`.
- **A transaction that fails inside a pipeline keeps the WATCH open.** Its `DISCARD` only drops what the client queued and never reaches the server, so a later read is not replayed.

## v3.0.1

### Fixed

- **A command accepts an int where phpredis types a string**, as it does on Laravel's own connection. The package called phpredis from a file with strict types, so Horizon trimming failed jobs (`zremrangebyscore` with an int score) threw a `TypeError` on every supervisor loop.

## v3.0.0

### Changed

- **The package's own lost-connection recovery runs on every Laravel version**, in place of Laravel's own from 13.28. It replays reads only, so on 13.28 and later a plain `SET` is no longer replayed and `command_retries` is not used while `recover_lost_connections` is on. Turn the switch off to keep Laravel's recovery. The reads it runs again are now reported on 13.28 and later too.

### Added

- **A protocol error counts as a lost connection.** phpredis raises `protocol error, got 'X' as reply type byte` when a reply stream goes out of step, typically after the connection broke mid-reply, and leaves the socket open. The client is rebuilt and a read runs once more. A connect that fails this way is not retried.

## v2.0.0

### Changed

- **Requires Laravel 11.48, 12.64 or 13.23 and later, and phpredis 6.0.1 and later.** The package supports the versions publica.la runs, so earlier releases of each are dropped. Valkey 8.1.2 and 9.0.0 are the supported servers.

## v1.0.0

### Added

- **Connect retry for phpredis.** Every connect and reconnect retries a failure that ends fast and clears by itself (a dropped pooled socket, a reset TLS handshake, a refused connection, a temporary DNS failure) up to 2 more times, with a jittered wait, while the attempt starts within 6 seconds of the first. Timeouts, stalls of a second or more, and configuration errors are never retried. `connect_retries` and `connect_retry_window` tune it per connection.
- **A 2-second connect timeout** for a connection that sets none.
- **Lost-connection recovery for Laravel before 13.28.** A command that loses its connection rebuilds the client, and a read runs once more on it. Writes are never replayed, nothing is replayed inside a WATCH, a MULTI or a pipeline, and the rebuilt client keeps its runtime prefix, serializer, compression and the database phpredis last confirmed. A transaction or pipeline whose client was rebuilt inside its callback returns false instead of reconnecting the lost client.
- **`ConnectRecovered` and `CommandRecovered` events**, with one warning logged per recovery. A listener or a reporter that fails never fails the Redis call that recovered.
- **`resilient-redis.enabled`, `recover_lost_connections` and `log_recoveries` switches**, each read from an environment variable.

## Versioning

Semver, on `## vX.Y.Z` exactly (no suffixes, no `[Unreleased]`).

- **Patch (`vX.Y.Z+1`)**: bug fixes, internal refactors, docs, dev-tooling tweaks. No behavioural change for consumers.
- **Minor (`vX.Y+1.0`)**: additive features (new config keys with safe defaults, new events). No breaking change.
- **Major (`vX+1.0.0`)**: breaking changes: removed or renamed public API or config keys, a changed default that could surprise consumers, dropped Laravel, PHP or phpredis versions.
