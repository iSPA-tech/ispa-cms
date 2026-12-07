<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

/**
 * Webmaster log viewer (Settings > System logs): `GET api/v2/admin/system/logs` and `.../entries`.
 *
 * Only regular `*.log` files directly inside the log directory can be read, by a name from the list; one call reads a
 * bounded window; every entry is masked; only a Webmaster gets an answer.
 */

use App\Constants\UserType;
use App\Http\Middleware\ApiLocalization;
use App\Http\Middleware\HttpsProtocol;
use App\Http\Middleware\Localization;
use App\Models\User;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Http\Middleware\ThrottlePerRoute;
use Cms\Core\Models\Role;
use Cms\Core\Services\Logs\LogFileReader;
use Cms\Core\Services\Security\LogRedactor;
use Cms\Core\Services\Security\SecretTextMasker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

const LV_LIST = '/api/v2/admin/system/logs';
const LV_ENTRIES = '/api/v2/admin/system/logs/entries';

/** Create an admin account; a role level of 0 makes a Webmaster. */
function lvUser(string $name, ?int $roleLevel = null, int $type = UserType::ADMIN): User
{
    $user = User::query()->forceCreate([
        'uuid' => (string) Str::uuid(),
        'name' => $name,
        'username' => $name . '-' . Str::lower(Str::random(6)),
        'email' => $name . '-' . Str::lower(Str::random(6)) . '@example.com',
        'email_verified_at' => now(),
        'password' => bcrypt(Str::random(20)),
        'type' => $type,
        'level' => 1,
        'status' => null,
    ]);
    if ($roleLevel !== null) {
        $user->roles()->attach(Role::query()->create(['name' => $name . ' ' . Str::random(4), 'custom' => ['level' => $roleLevel]]));
    }

    return $user;
}

/** One Laravel log entry. */
function lvEntry(string $time, string $level, string $message): string
{
    return "[{$time}] production.{$level}: {$message}\n";
}

/** Remove a temp tree without following links. */
function lvRemoveTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (@scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            lvRemoveTree($path . '/' . $entry);
        }
    }
    @rmdir($path);
}

beforeEach(function (): void {
    $this->withoutMiddleware([HttpsProtocol::class, Localization::class, ApiLocalization::class, ThrottleRequests::class, ThrottlePerRoute::class]);

    $this->tmp = sys_get_temp_dir() . '/ispa-log-viewer-' . Str::lower(Str::random(10));
    $this->logDir = $this->tmp . '/logs';
    mkdir($this->logDir . '/nested', 0777, true);
    $this->envFile = $this->tmp . '/.env';
    file_put_contents($this->envFile, "APP_NAME=Probe\nMAIL_PASSWORD=Zx9-mail-pass-77\nDB_DATABASE=probe_cms\n");
    file_put_contents($this->tmp . '/outside.log', lvEntry('2026-12-01 08:00:00', 'ERROR', 'OUTSIDE-FILE-CONTENT'));

    $this->app->bind(LogFileReader::class, fn ($app) => new LogFileReader(
        new SecretTextMasker($app->make(LogRedactor::class), $this->envFile),
        $this->logDir,
    ));

    lvUser('filler'); // user id 1 is always a Webmaster
    $this->webmaster = lvUser('webmaster', 0);
    $this->manager = lvUser('manager', 50);
});

afterEach(function (): void {
    lvRemoveTree($this->tmp);
});

test('only a Webmaster may list or read: other staff get 403 and guests 401', function (): void {
    file_put_contents($this->logDir . '/laravel.log', lvEntry('2026-12-06 10:00:00', 'ERROR', 'Boom'));

    $this->getJson(LV_LIST)->assertStatus(401);
    $this->getJson(LV_ENTRIES . '?file=laravel.log')->assertStatus(401);

    Sanctum::actingAs($this->manager->fresh(), ['*']);
    $this->getJson(LV_LIST)->assertStatus(403);
    $denied = $this->getJson(LV_ENTRIES . '?file=laravel.log')->assertStatus(403);
    expect($denied->getContent())->not->toContain('Boom');

    Sanctum::actingAs($this->webmaster->fresh(), ['*']);
    $this->getJson(LV_LIST)->assertOk()->assertJsonPath('data.files.0.name', 'laravel.log');
    $this->getJson(LV_ENTRIES . '?file=laravel.log')->assertOk()->assertJsonPath('data.entries.0.level', 'error');
});

test('the list holds only regular .log files directly inside the log directory, newest first', function (): void {
    file_put_contents($this->logDir . '/laravel-2026-12-05.log', lvEntry('2026-12-05 10:00:00', 'INFO', 'old'));
    touch($this->logDir . '/laravel-2026-12-05.log', time() - 86400);
    file_put_contents($this->logDir . '/laravel-2026-12-06.log', lvEntry('2026-12-06 10:00:00', 'INFO', 'new'));
    file_put_contents($this->logDir . '/notes.txt', 'not a log');
    file_put_contents($this->logDir . '/archive.log.gz', 'not a log');
    file_put_contents($this->logDir . '/nested/deep.log', lvEntry('2026-12-06 10:00:00', 'INFO', 'nested'));
    mkdir($this->logDir . '/folder.log');
    symlink($this->tmp . '/outside.log', $this->logDir . '/escape.log');
    symlink($this->envFile, $this->logDir . '/env.log');

    Sanctum::actingAs($this->webmaster->fresh(), ['*']);
    $response = $this->getJson(LV_LIST)->assertOk();

    expect(array_column($response->json('data.files'), 'name'))->toBe(['laravel-2026-12-06.log', 'laravel-2026-12-05.log'])
        ->and($response->json('data.files.0.size'))->toBe(filesize($this->logDir . '/laravel-2026-12-06.log'))
        ->and($response->json('data.files.0.modified_at'))->toBeString()
        ->and($response->json('data.limits'))->toBe(['bytes' => LogFileReader::MAX_BYTES, 'lines' => LogFileReader::MAX_LINES])
        ->and($response->json('data.levels'))->toBe(LogFileReader::LEVELS);
});

test('a name that is not on the list is refused with one fixed answer, whatever it points at', function (string $name): void {
    file_put_contents($this->logDir . '/laravel.log', lvEntry('2026-12-06 10:00:00', 'ERROR', 'Boom'));
    file_put_contents($this->logDir . '/nested/deep.log', lvEntry('2026-12-06 10:00:00', 'ERROR', 'NESTED-CONTENT'));
    file_put_contents($this->logDir . '/notes.txt', 'NOTES-CONTENT');
    symlink($this->tmp . '/outside.log', $this->logDir . '/escape.log');
    symlink($this->envFile, $this->logDir . '/env.log');
    Event::fake([AuditLogEvent::class]);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $name = str_replace(['{dir}', '{tmp}'], [$this->logDir, $this->tmp], $name);
    $response = $this->getJson(LV_ENTRIES . '?file=' . $name);

    $response->assertStatus(404)->assertJsonPath('error_code', 'LOG_FILE_NOT_FOUND');
    expect($response->getContent())->not->toContain('OUTSIDE-FILE-CONTENT')->not->toContain('NESTED-CONTENT')
        ->not->toContain('NOTES-CONTENT')->not->toContain('Zx9-mail-pass-77')->not->toContain('Boom');
    Event::assertNotDispatched(AuditLogEvent::class);
})->with([
    'unknown name' => 'missing.log',
    'parent folder' => '../.env',
    'parent folder log' => '../outside.log',
    'encoded traversal' => '..%2F.env',
    'double-encoded traversal' => '%252e%252e%252f.env',
    'encoded backslash traversal' => '..%5Coutside.log',
    'absolute path' => '{tmp}/outside.log',
    'absolute path of a listed file' => '{dir}/laravel.log',
    'sub-folder' => 'nested/deep.log',
    'current folder prefix' => './laravel.log',
    'not a log' => 'notes.txt',
    'null byte' => 'laravel.log%00.txt',
    'symlink out of the folder' => 'escape.log',
    'symlink to the env file' => 'env.log',
    'other letter case' => 'LARAVEL.LOG',
]);

test('a request without a usable file name or with a wrong filter is refused before anything is read', function (): void {
    file_put_contents($this->logDir . '/laravel.log', lvEntry('2026-12-06 10:00:00', 'ERROR', 'Boom'));
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $this->getJson(LV_ENTRIES)->assertStatus(422);
    $this->getJson(LV_ENTRIES . '?file[]=laravel.log')->assertStatus(422);
    $this->getJson(LV_ENTRIES . '?file=laravel.log&level=loud')->assertStatus(422);
    $this->getJson(LV_ENTRIES . '?file=laravel.log&before=-1')->assertStatus(422);
    $this->getJson(LV_ENTRIES . '?file=laravel.log&search=' . str_repeat('a', LogFileReader::MAX_SEARCH_CHARS + 1))->assertStatus(422);
});

test('every returned entry is masked: tokens, secret pairs, DSNs, cookies, session ids and the secret .env values', function (): void {
    file_put_contents($this->logDir . '/laravel.log', implode('', [
        lvEntry('2026-12-06 10:00:00', 'ERROR', 'Hub call failed {"headers":{"Authorization":"Bearer abcDEF123456ghiJKL","cookie":["ispa_session=COOKIEVALUE1; XSRF-TOKEN=COOKIEVALUE2"]}}'),
        lvEntry('2026-12-06 10:00:01', 'ERROR', 'SMTP login failed with Zx9-mail-pass-77 for database probe_cms'),
        lvEntry('2026-12-06 10:00:02', 'WARNING', 'Connection mysql://app_user:DsnPassw0rd@db.internal:3306/app refused; password=PairPassw0rd api_key: PairApiKey1 secret="PairSecret1"'),
        lvEntry('2026-12-06 10:00:03', 'INFO', 'Callback https://site.test/cb?access_token=QueryTok3n&page=2 laravel_session=0123456789abcdef0123456789abcdef01234567'),
        lvEntry('2026-12-06 10:00:04', 'INFO', 'JWT eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV_adQssw5c from 203.0.113.77 by jane.doe@example.com'),
        "#0 " . base_path('cms/Core/app/Foo.php') . "(12): Cms\\Core\\Foo->bar()\n",
    ]));
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $response = $this->getJson(LV_ENTRIES . '?file=laravel.log')->assertOk();
    $body = $response->getContent();
    $text = implode("\n", array_column($response->json('data.entries'), 'text'));

    foreach ([
        'abcDEF123456ghiJKL', 'COOKIEVALUE1', 'COOKIEVALUE2', 'Zx9-mail-pass-77', 'DsnPassw0rd', 'app_user', 'PairPassw0rd',
        'PairApiKey1', 'PairSecret1', 'QueryTok3n', '0123456789abcdef0123456789abcdef01234567', 'SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV_adQssw5c',
        '203.0.113.77', 'jane.doe@example.com', base_path(),
    ] as $secret) {
        expect($body)->not->toContain($secret);
    }
    // What a Webmaster needs to read stays: time, level, message, host, ordinary settings, the relative path.
    expect($text)->toContain('[2026-12-06 10:00:02] production.WARNING: Connection mysql://' . LogRedactor::MASK . '@db.internal:3306/app refused')
        ->toContain('for database probe_cms')
        ->toContain('page=2')
        ->toContain('cms/Core/app/Foo.php(12): Cms\\Core\\Foo->bar()')
        ->toContain('"Authorization":"' . LogRedactor::MASK . '"');
});

test('entries come newest first with their level, and a stack trace stays with its entry', function (): void {
    file_put_contents($this->logDir . '/laravel.log',
        lvEntry('2026-12-06 09:00:00', 'INFO', 'Started')
        . lvEntry('2026-12-06 09:00:01', 'ERROR', 'Broke')
        . "#0 /app/a.php(1): a()\n#1 {main}\n"
        . lvEntry('2026-12-06 09:00:02', 'DEBUG', 'Detail'));
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $entries = $this->getJson(LV_ENTRIES . '?file=laravel.log')->assertOk()->json('data.entries');

    expect(array_column($entries, 'level'))->toBe(['debug', 'error', 'info'])
        ->and($entries[1]['lines'])->toBe(3)
        ->and($entries[1]['text'])->toContain("Broke\n#0")->toContain('#1 {main}')
        ->and($entries[2]['offset'])->toBe(0);
});

test('the level filter keeps that level and above, and the search looks at the masked text only', function (): void {
    file_put_contents($this->logDir . '/laravel.log',
        lvEntry('2026-12-06 09:00:00', 'DEBUG', 'cache miss')
        . lvEntry('2026-12-06 09:00:01', 'WARNING', 'Slow query on orders')
        . lvEntry('2026-12-06 09:00:02', 'ERROR', 'Payment gateway down password=TopSecretValue')
        . lvEntry('2026-12-06 09:00:03', 'CRITICAL', 'Disk full'));
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);
    $levels = fn (string $query): array => array_column($this->getJson(LV_ENTRIES . '?file=laravel.log&' . $query)->assertOk()->json('data.entries'), 'level');

    expect($levels('level=error'))->toBe(['critical', 'error'])
        ->and($levels('level=warning'))->toBe(['critical', 'error', 'warning'])
        ->and($levels('search=GATEWAY'))->toBe(['error'])
        ->and($levels('search=orders&level=error'))->toBe([])
        // The secret itself is not searchable: the search runs after masking.
        ->and($levels('search=TopSecretValue'))->toBe([])
        ->and($levels('search=' . urlencode(LogRedactor::MASK)))->toBe(['error']);

    expect($this->getJson(LV_ENTRIES . '?file=laravel.log&level=error')->json('data.scanned'))->toBe(4);
});

test('one call reads at most the byte cap of a large file and "load older" pages back by byte offset without gaps or repeats', function (): void {
    $path = $this->logDir . '/laravel.log';
    $handle = fopen($path, 'wb');
    $count = 0;
    // About 1.4 MB: three windows.
    while (ftell($handle) < (int) (LogFileReader::MAX_BYTES * 2.7)) {
        $count++;
        fwrite($handle, lvEntry('2026-12-06 10:00:00', 'INFO', sprintf('entry-%06d %s', $count, str_repeat('x', 900))));
    }
    fclose($handle);
    $size = filesize($path);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $seen = [];
    $before = null;
    $pages = 0;
    do {
        $data = $this->getJson(LV_ENTRIES . '?file=laravel.log' . ($before === null ? '' : '&before=' . $before))->assertOk()->json('data');
        $pages++;
        expect($data['to'] - $data['from'])->toBeLessThanOrEqual(LogFileReader::MAX_BYTES)
            ->and(count($data['entries']))->toBeLessThanOrEqual(LogFileReader::MAX_LINES)
            ->and($data['to'])->toBe($before ?? $size);
        foreach ($data['entries'] as $entry) {
            preg_match('/entry-(\d{6})/', $entry['text'], $m);
            $seen[] = (int) $m[1];
        }
        $before = $data['from'];
    } while ($data['has_older'] && $pages < 10);

    expect($pages)->toBe(3)
        ->and($before)->toBe(0)
        ->and($seen)->toBe(range($count, 1)); // newest first, every entry once
});

test('the line cap holds on a file of many short lines and the next page continues where it stopped', function (): void {
    $lines = LogFileReader::MAX_LINES + 500;
    $content = '';
    for ($i = 1; $i <= $lines; $i++) {
        $content .= lvEntry('2026-12-06 10:00:00', 'INFO', 'short-' . $i);
    }
    file_put_contents($this->logDir . '/laravel.log', $content);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $first = $this->getJson(LV_ENTRIES . '?file=laravel.log')->assertOk()->json('data');
    expect($first['entries'])->toHaveCount(LogFileReader::MAX_LINES)
        ->and($first['entries'][0]['text'])->toEndWith('short-' . $lines)
        ->and($first['has_older'])->toBeTrue();

    $second = $this->getJson(LV_ENTRIES . '?file=laravel.log&before=' . $first['from'])->assertOk()->json('data');
    expect($second['entries'])->toHaveCount(500)
        ->and($second['entries'][0]['text'])->toEndWith('short-500')
        ->and($second['has_older'])->toBeFalse();
});

test('a window that would start inside a stack trace starts at the next entry and the older page returns the trace whole', function (): void {
    $trace = lvEntry('2026-12-06 08:00:00', 'ERROR', 'Long failure');
    for ($i = 0; $i < 1500; $i++) {
        $trace .= "#{$i} /app/vendor/file.php({$i}): call()\n";
    }
    $tail = '';
    $n = 0;
    while (strlen($tail) < LogFileReader::MAX_BYTES - 20000) {
        $tail .= lvEntry('2026-12-06 09:00:00', 'INFO', 'after-' . (++$n) . ' ' . str_repeat('y', 500));
    }
    file_put_contents($this->logDir . '/laravel.log', lvEntry('2026-12-06 07:00:00', 'INFO', 'first') . $trace . $tail);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $newest = $this->getJson(LV_ENTRIES . '?file=laravel.log')->assertOk()->json('data');
    expect(collect($newest['entries'])->every(fn (array $entry): bool => $entry['level'] === 'info'))->toBeTrue()
        ->and(end($newest['entries'])['text'])->toContain('after-1 ')
        ->and($newest['has_older'])->toBeTrue();

    $older = $this->getJson(LV_ENTRIES . '?file=laravel.log&before=' . $newest['from'])->assertOk()->json('data');
    expect($older['entries'][0]['level'])->toBe('error')
        ->and($older['entries'][0]['text'])->toStartWith('[2026-12-06 08:00:00] production.ERROR: Long failure')
        ->and(mb_strlen($older['entries'][0]['text']))->toBeLessThanOrEqual(LogFileReader::MAX_ENTRY_CHARS + 2);
});

test('a file with no log headers, an empty file and an offset beyond the end are read without error', function (): void {
    file_put_contents($this->logDir . '/worker.log', "plain line one\nplain line two token=PlainTok3n\n");
    file_put_contents($this->logDir . '/empty.log', '');
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $plain = $this->getJson(LV_ENTRIES . '?file=worker.log')->assertOk()->json('data');
    expect($plain['entries'])->toHaveCount(1)
        ->and($plain['entries'][0]['level'])->toBeNull()
        ->and($plain['entries'][0]['text'])->toBe("plain line one\nplain line two token=" . LogRedactor::MASK);

    $this->getJson(LV_ENTRIES . '?file=empty.log')->assertOk()->assertJsonPath('data.entries', [])->assertJsonPath('data.has_older', false);
    $this->getJson(LV_ENTRIES . '?file=worker.log&before=999999')->assertOk()->assertJsonCount(1, 'data.entries');
    $this->getJson(LV_ENTRIES . '?file=worker.log&before=0')->assertOk()->assertJsonPath('data.entries', []);
});

test('every read is written to the audit trail with the file and the byte range, not the search text', function (): void {
    file_put_contents($this->logDir . '/laravel.log', lvEntry('2026-12-06 10:00:00', 'ERROR', 'Boom'));
    Event::fake([AuditLogEvent::class]);
    Sanctum::actingAs($this->webmaster->fresh(), ['*']);

    $this->getJson(LV_ENTRIES . '?file=laravel.log&search=boom')->assertOk();

    Event::assertDispatched(AuditLogEvent::class, fn (AuditLogEvent $event): bool => $event->action === 'system.log.viewed'
        && $event->changed === ['file' => 'laravel.log', 'from' => 0, 'to' => filesize($this->logDir . '/laravel.log')]
        && $event->id === $this->webmaster->id);
});
