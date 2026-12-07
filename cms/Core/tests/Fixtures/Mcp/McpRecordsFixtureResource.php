<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Fixtures\Mcp;

use Cms\Core\Admin\Resources\Action;
use Cms\Core\Admin\Resources\DetailView;
use Cms\Core\Admin\Resources\Field;
use Cms\Core\Admin\Resources\FormView;
use Cms\Core\Admin\Resources\ListView;
use Cms\Core\Admin\Resources\Resource;

/**
 * Resource of the MCP server tests: a searchable, filterable list, a detail view, a field behind a permission, a data
 * scope with a hidden path, and a form and an action that must never become tools.
 */
final class McpRecordsFixtureResource extends Resource
{
    public const KEY = 'core/mcp-records';

    public const VIEW = 'fixture.mcp.view';

    public const SECRET = 'fixture.mcp.secret';

    public const CONTACTS = 'fixture.mcp.contacts';

    public const SCOPED = 'fixture/mcp-records';

    /** Resource key. */
    public function key(): string
    {
        return self::KEY;
    }

    /** View ability. */
    public function ability(): string
    {
        return self::VIEW;
    }

    /** Scoped resource whose hidden paths apply. */
    public function scopedResource(): ?string
    {
        return self::SCOPED;
    }

    /** Resource fields. */
    public function fields(): array
    {
        return [
            Field::text('title')->required()->searchable(),
            Field::status('status', ['open', 'closed'])->filterable()->label('fixture.mcp.status'),
            Field::text('secret')->permission(self::SECRET),
        ];
    }

    /** List view. */
    public function list(): ?ListView
    {
        return ListView::make()
            ->columns(['title', 'status', 'secret'])
            ->search('search', 'fixture.mcp.search')
            ->filters(['status', 'secret'])
            ->endpoint('test.mcp.records.index')
            ->labels(['title' => 'fixture.mcp.title'])
            ->detailLink();
    }

    /** Form view (never a tool). */
    public function form(): ?FormView
    {
        return FormView::create(['title'])->endpoint('test.mcp.records.store');
    }

    /** Detail view. */
    public function detail(): ?DetailView
    {
        return DetailView::make()
            ->endpoint('test.mcp.records.show')
            ->sections(['title', 'status', 'secret']);
    }

    /** Actions (never tools). */
    public function actions(): array
    {
        return [Action::make('archive')->endpoint('test.mcp.records.archive', [], 'DELETE')];
    }
}
