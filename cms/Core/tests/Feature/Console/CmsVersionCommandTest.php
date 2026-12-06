<?php

/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

uses(\Cms\Core\Tests\TestCase::class);

use Illuminate\Support\Facades\File;

// The tests only read the real VERSION file: writing it raced with CmsBumpCommandTest, which checks the file is
// unchanged, when pest --parallel ran both at the same time.
beforeEach(function () {
    $this->version = trim(File::get(base_path('VERSION')));
});

it('displays the current CalVer version', function () {
    expect($this->version)->toMatch('/^\d{4}\.\d{2}\.\d+$/');

    $this->artisan('cms:version')
        ->expectsOutputToContain($this->version)
        ->assertExitCode(0);
});

it('displays version in json format', function () {
    $this->artisan('cms:version', ['--json' => true])
        ->expectsOutputToContain('"version": "' . $this->version . '"')
        ->assertExitCode(0);
});
