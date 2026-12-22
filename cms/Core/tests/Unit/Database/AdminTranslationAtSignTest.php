<?php

uses(\Cms\Core\Tests\TestCase::class);

/*
 * Admin rows are vue-i18n messages: a bare "@" starts a linked message, and the compile error is thrown while the page
 * renders. It removed the address field of the Webmail forwarding tab (2026-12-06) and kept the settings form of the
 * workflow step "Send Telegram message" from opening (2026-12-22). A literal @ is written {'@'}.
 * Web rows are read by Laravel's __(), where @ is plain text.
 */
it('writes a literal at sign of every admin translation as a vue-i18n literal', function () {
    $checked = 0;
    $bare = [];
    foreach (glob(base_path('cms/*/database/seeders/sql/translate*.php')) as $file) {
        $rows = require $file;
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ((int) ($row['for_adm'] ?? 0) !== 1) {
                continue;
            }
            $checked++;
            $texts = is_string($row['text'] ?? null) ? json_decode($row['text'], true) : ($row['text'] ?? []);
            foreach ((array) $texts as $locale => $text) {
                if (str_contains(str_replace("{'@'}", '', (string) $text), '@')) {
                    $bare[] = basename(dirname($file, 4)) . " {$row['name']} ({$locale})";
                }
            }
        }
    }

    expect($checked)->toBeGreaterThan(10000)
        ->and($bare)->toBe([], "Write {'@'} instead of a bare @ in these admin rows");
});
