<?php

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\V2\Admin;

use Cms\Core\Support\ApiSchema\OpenApiGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;

/**
 * Serves the generated OpenAPI document to Webmasters. Registered only when `core.openapi.endpoint_enabled` is on.
 */
final class OpenApiSpecController extends Controller
{
    /** The cached document, rebuilt when the Core version changes or the cache expires. */
    public function __invoke(OpenApiGenerator $generator): JsonResponse
    {
        $manifest = json_decode((string) @file_get_contents(base_path('cms/Core/module.json')), true);
        $key = 'core.openapi.document.'.($manifest['version'] ?? '0');
        $document = Cache::remember($key, (int) config('core.openapi.cache_seconds', 3600), static fn () => $generator->generate());

        return response()->json($document, 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
