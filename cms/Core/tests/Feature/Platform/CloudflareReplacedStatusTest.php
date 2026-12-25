<?php

use Illuminate\Support\Facades\File;
use Tests\TestCase;

uses(TestCase::class);

// Cloudflare swaps an origin 502 or 504 for its own page, so the sentence of such an answer never reaches the admin.
it('no_admin_answer_uses_a_status_that_cloudflare_replaces', function () {
    // code()/abort() calls, response()->json() and the [code, status, message] rows of the refusal tables.
    $pattern = '/\b(?:code|abort|abort_if|abort_unless|HttpException)\([^;\n]*\b50[24]\b'
        .'|response\(\)->json\([^;\n]*,\s*50[24]\b'
        .'|(?:\[\s*|\'[A-Z_]+\',\s*)50[24]\s*,\s*\'/';
    $hits = [];
    foreach (File::allFiles(module_path('Core', 'app')) as $file) {
        if (preg_match($pattern, $file->getContents()) === 1) {
            $hits[] = $file->getRelativePathname();
        }
    }
    sort($hits);

    expect($hits)->toBe([]);
});
