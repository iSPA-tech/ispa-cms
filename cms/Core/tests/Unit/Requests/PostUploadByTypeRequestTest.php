<?php

uses(\Cms\Core\Tests\TestCase::class);

use Cms\Core\Http\Requests\Upload\PostUploadByTypeRequest;

test('typed upload max file size accepts byte config and converts it to laravel kilobytes', function () {
    config()->set('setting.upload.max_file_size.image', 5 * 1024 * 1024);

    $request = PostUploadByTypeRequest::create('/api/admin/upload/image', 'POST', ['type' => 'image']);
    app()->instance('request', $request);

    expect($request->rules()['file'])->toContain('max:5120');
});

test('typed upload max file size preserves legacy kilobyte config', function () {
    config()->set('setting.upload.max_file_size.image', 12 * 1024);

    $request = PostUploadByTypeRequest::create('/api/admin/upload/image', 'POST', ['type' => 'image']);
    app()->instance('request', $request);

    expect($request->rules()['file'])->toContain('max:12288');
});

test('typed upload allows a video of 100 MB when the site names no limit, other types keep 12 MB', function (string $type, string $max) {
    config()->set('setting.upload.max_file_size', ['image' => 5 * 1024 * 1024]);

    $request = PostUploadByTypeRequest::create('/api/admin/upload/' . $type, 'POST', ['type' => $type]);
    app()->instance('request', $request);

    expect($request->rules()['file'])->toContain($max);
})->with([
    'video' => ['video', 'max:102400|'],
    'archive' => ['archive', 'max:12288|'],
]);

test('typed upload follows the video limit of the site when one is set', function () {
    config()->set('setting.upload.max_file_size.video', 30 * 1024 * 1024);

    $request = PostUploadByTypeRequest::create('/api/admin/upload/video', 'POST', ['type' => 'video']);
    app()->instance('request', $request);

    expect($request->rules()['file'])->toContain('max:30720|');
});
