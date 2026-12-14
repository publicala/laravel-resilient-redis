<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Publicala\ResilientRedis\TimeoutRetryCooldown;

/**
 * A cooldown on the test's own directory whose wall clock reads $wall.
 */
function cooldownAt(int &$wall): TimeoutRetryCooldown
{
    return new TimeoutRetryCooldown(cooldownDirectory(), function () use (&$wall): int {
        return $wall;
    });
}

function markerOf(string $directory, string $server): string
{
    return $directory.'/'.hash('xxh128', $server);
}

it('keeps a spent retry in the process for a minute', function (): void {
    $cooldown = new TimeoutRetryCooldown(cooldownDirectory());
    $cooldown->spend('tls://cache.example.com:6379', 0.0, shared: false);

    expect($cooldown->spentRecently('tls://cache.example.com:6379', 59_999.0, shared: false))->toBeTrue()
        ->and($cooldown->spentRecently('tls://cache.example.com:6379', 60_000.0, shared: false))->toBeFalse()
        ->and(file_exists(cooldownDirectory()))->toBeFalse();
});

it('counts a marker for the second it was written in and the minute after it', function (): void {
    $wall = 1_000;
    $cooldown = cooldownAt($wall);
    $cooldown->spend('tls://cache.example.com:6379', 0.0, shared: true);
    forgetTimeoutRetries();

    $wall = 1_060;
    expect($cooldown->spentRecently('tls://cache.example.com:6379', 0.0, shared: true))->toBeTrue();

    $wall = 1_061;
    expect($cooldown->spentRecently('tls://cache.example.com:6379', 0.0, shared: true))->toBeFalse();
});

it('ignores a marker from the future, which a clock that went back leaves', function (): void {
    $wall = 1_000;
    $cooldown = cooldownAt($wall);
    $cooldown->spend('tls://cache.example.com:6379', 0.0, shared: true);
    forgetTimeoutRetries();

    $wall = 999;

    expect($cooldown->spentRecently('tls://cache.example.com:6379', 0.0, shared: true))->toBeFalse();
});

it('creates its directory for the effective user alone', function (): void {
    $wall = 1_000;
    cooldownAt($wall)->spend('tls://cache.example.com:6379', 0.0, shared: true);

    expect(fileperms(cooldownDirectory()) & 0777)->toBe(0700)
        ->and(fileowner(cooldownDirectory()))->toBe(posix_geteuid())
        ->and(filemtime(markerOf(cooldownDirectory(), 'tls://cache.example.com:6379')))->toBe(1_000);
});

it('keeps its markers in a directory of the effective user in the temporary directory unless told otherwise', function (): void {
    $server = 'tls://cache.example.com:'.random_int(10_000, 60_000);
    $marker = markerOf(sys_get_temp_dir().'/laravel-resilient-redis-'.posix_geteuid(), $server);

    (new TimeoutRetryCooldown)->spend($server, 0.0, shared: true);

    try {
        expect(file_exists($marker))->toBeTrue();
    } finally {
        File::delete($marker);
    }
});

it('neither reads nor writes through a marker that is a link', function (): void {
    $wall = 1_000;
    $cooldown = cooldownAt($wall);
    $target = cooldownDirectory().'-target';
    $cooldown->spend('tls://other.example.com:6379', 0.0, shared: true);
    symlink($target, markerOf(cooldownDirectory(), 'tls://cache.example.com:6379'));

    try {
        $cooldown->spend('tls://cache.example.com:6379', 0.0, shared: true);
        forgetTimeoutRetries();

        expect(file_exists($target))->toBeFalse();

        // The link itself was just made, so only its type keeps it from counting.
        touch($target);
        $wall = time();

        expect($cooldown->spentRecently('tls://cache.example.com:6379', 0.0, shared: true))->toBeFalse();

        $cooldown->clear('tls://cache.example.com:6379', 0.0, shared: true);

        expect(is_link(markerOf(cooldownDirectory(), 'tls://cache.example.com:6379')))->toBeTrue()
            ->and(file_exists($target))->toBeTrue();
    } finally {
        File::delete($target);
    }
});

it('removes nothing through a directory that is a link', function (): void {
    $elsewhere = cooldownDirectory().'-elsewhere';
    mkdir($elsewhere, 0700);
    touch(markerOf($elsewhere, 'tls://cache.example.com:6379'));
    symlink($elsewhere, cooldownDirectory());

    try {
        (new TimeoutRetryCooldown(cooldownDirectory()))->clear('tls://cache.example.com:6379', 0.0, shared: true);

        // With a trailing slash, lstat() would describe the link's target.
        (new TimeoutRetryCooldown(cooldownDirectory().'/'))->clear('tls://cache.example.com:6379', 0.0, shared: true);

        expect(file_exists(markerOf($elsewhere, 'tls://cache.example.com:6379')))->toBeTrue();
    } finally {
        File::delete(cooldownDirectory());
        File::delete(markerOf($elsewhere, 'tls://cache.example.com:6379'));
        @rmdir($elsewhere);
    }
});

it('clears the marker of the server that answered, and only its own', function (): void {
    $wall = 1_000;
    $cooldown = cooldownAt($wall);
    $cooldown->spend('tls://cache.example.com:6379', 0.0, shared: true);
    $cooldown->spend('tls://other.example.com:6379', 0.0, shared: true);

    $cooldown->clear('tls://cache.example.com:6379', 0.0, shared: true);
    forgetTimeoutRetries();

    expect($cooldown->spentRecently('tls://cache.example.com:6379', 0.0, shared: true))->toBeFalse()
        ->and($cooldown->spentRecently('tls://other.example.com:6379', 0.0, shared: true))->toBeTrue();
});
