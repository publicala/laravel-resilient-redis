<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | When false, phpredis connections use Laravel's stock connector and
    | connection, exactly as if the package were not installed. Values
    | like "off" and "no" disable it too.
    |
    */

    'enabled' => filter_var(env('RESILIENT_REDIS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Recover Lost Connections
    |--------------------------------------------------------------------------
    |
    | Rebuild the client after a command loses the server, and run a read
    | once more, on every Laravel version. From 13.28 this replaces
    | Laravel's own recovery. When false, a command that loses the server
    | keeps Laravel's own handling. Connects are retried either way.
    |
    */

    'recover_lost_connections' => filter_var(env('RESILIENT_REDIS_RECOVER_LOST_CONNECTIONS', true), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Log Recoveries
    |--------------------------------------------------------------------------
    |
    | Log a warning each time a connect or a read recovers, each time a
    | connect fails and each time a client cannot be rebuilt. Listen for the
    | ConnectRecovered, ConnectFailed, CommandRecovered and RebuildFailed
    | events to report them yourself.
    |
    */

    'log_recoveries' => filter_var(env('RESILIENT_REDIS_LOG_RECOVERIES', true), FILTER_VALIDATE_BOOLEAN),

];
