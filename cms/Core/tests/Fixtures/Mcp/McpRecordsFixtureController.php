<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Fixtures\Mcp;

use Cms\Core\Services\DataScope\DataScope;
use Cms\Core\Tests\Fixtures\DataScope\ScopeFixtureRecord;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin API of the MCP test resource, written the way a module controller is: rows limited by the data scope, hidden
 * paths stripped, `ispa-list-v1` answer. It also counts its calls, so a test can tell that a tool ran this code.
 */
final class McpRecordsFixtureController
{
    /** Calls of index and show since the last reset. */
    public static int $calls = 0;

    /** Largest `per_page` a call asked for since the last reset. */
    public static int $largestPage = 0;

    public function __construct(private readonly DataScope $scope) {}

    /** List. */
    public function index(Request $request): JsonResponse
    {
        self::$calls++;
        $perPage = max(1, (int) $request->query('per_page', 20));
        self::$largestPage = max(self::$largestPage, $perPage);

        $query = $this->scope->apply(ScopeFixtureRecord::query(), McpRecordsFixtureResource::SCOPED, $request->user())->orderBy('id');
        if (is_string($search = $request->query('search')) && $search !== '') {
            $query->where('title', 'like', '%'.$search.'%');
        }
        if (is_string($status = $request->query('status')) && $status !== '') {
            $query->where('status', $status);
        }
        $page = $query->paginate($perPage);

        return response()->json([
            'data' => $this->scope->stripMany(array_map([$this, 'present'], $page->items()), McpRecordsFixtureResource::SCOPED, $request->user()),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** One record. */
    public function show(Request $request, string $uuid): JsonResponse
    {
        self::$calls++;
        $record = $this->scope->findOrFail(McpRecordsFixtureResource::SCOPED, $uuid, $request->user());

        return response()->json(['data' => $this->scope->strip($this->present($record), McpRecordsFixtureResource::SCOPED, $request->user())]);
    }

    /**
     * The row as the API gives it. `secret` is returned to everybody on purpose: the screen hides it by the field
     * permission only, which is the case the MCP server has to cover itself.
     *
     * @return array<string, mixed>
     */
    private function present(ScopeFixtureRecord $record): array
    {
        return [
            'uuid' => $record->uuid,
            'title' => $record->title,
            'status' => $record->status,
            'secret' => $record->secret,
            'contact' => ['name' => 'Contact of '.$record->title, 'email' => $record->contact_email],
            'notes' => (string) $record->notes,
        ];
    }
}
