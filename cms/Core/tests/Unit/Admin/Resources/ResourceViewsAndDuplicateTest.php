<?php

use Cms\Core\Admin\Resources\Action;
use Cms\Core\Admin\Resources\Field;
use Cms\Core\Admin\Resources\FormView;
use Cms\Core\Admin\Resources\ListView;
use Cms\Core\Admin\Resources\Resource;
use Cms\Core\Admin\Resources\SchemaBuilder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

uses(\Cms\Core\Tests\TestCase::class);

/**
 * Anonymous resource for the board, calendar and duplicate schema keys.
 *
 * @param  array<int, Action>  $actions
 * @param  array{view: string, manage: string}|null  $abilities
 */
function viewsFixtureResource(?ListView $list, ?FormView $form = null, array $actions = [], ?array $abilities = null): Resource
{
    return new class($list, $form, $actions, $abilities) extends Resource
    {
        public function __construct(private ?ListView $listView, private ?FormView $formView, private array $actionList, private ?array $abilityMap) {}

        public function key(): string
        {
            return 'test/tasks';
        }

        public function ability(): string
        {
            return 'tasks.view';
        }

        public function abilities(): ?array
        {
            return $this->abilityMap;
        }

        public function fields(): array
        {
            return [
                Field::text('name'),
                Field::text('code'),
                Field::status('status', ['open', 'done'])->filterable(),
                Field::enum('secret_kind', ['a', 'b'])->filterable()->permission('tasks.secret'),
                Field::date('due_on'),
                Field::datetime('ends_at'),
            ];
        }

        public function list(): ?ListView
        {
            return $this->listView;
        }

        public function form(): ?FormView
        {
            return $this->formView;
        }

        public function actions(): array
        {
            return $this->actionList;
        }
    };
}

function viewsUser(int $id): User
{
    $user = new User;
    $user->id = $id;

    return $user;
}

function viewsList(): ListView
{
    return ListView::make()->columns(['name', 'status'])->filters(['status', 'secret_kind'])->endpoint('test.tasks.index');
}

beforeEach(function () {
    $p = 'api/v2/admin/';
    Route::get($p.'test/tasks', fn () => null)->name('test.tasks.index');
    Route::post($p.'test/tasks', fn () => null)->name('test.tasks.store');
    Route::put($p.'test/tasks/{uuid}/status', fn () => null)->name('test.tasks.status');
    Route::post($p.'test/tasks/close', fn () => null)->name('test.tasks.close');
    app('router')->getRoutes()->refreshNameLookups();

    Gate::define('tasks.move', fn ($user) => $user->id === 1);
    Gate::define('tasks.secret', fn ($user) => $user->id === 1);
    Gate::define('tasks.view', fn () => true);
    Gate::define('tasks.manage', fn ($user) => $user->id === 1);
});

it('exports no views and no duplicate key when none are declared', function () {
    $schema = (new SchemaBuilder)->build(viewsFixtureResource(viewsList(), FormView::create(['name'])->endpoint('test.tasks.store')), viewsUser(1));

    expect($schema['list'])->not->toHaveKey('views')
        ->and($schema['form'])->not->toHaveKey('duplicate');
});

it('exports the columns a person may move a card into, and only with the move action', function () {
    $move = Action::make('move')->label('x.move')->endpoint('test.tasks.status', ['col' => 'status'], 'PUT')->ability('tasks.move');
    $resource = viewsFixtureResource(viewsList()->kanban('status', 'move', 'val', ['done']), null, [$move]);

    expect((new SchemaBuilder)->build($resource, viewsUser(1))['list']['views'])
        ->toBe(['kanban' => ['group' => 'status', 'move' => 'move', 'param' => 'val', 'targets' => ['done']]])
        // A read-only board has nothing to move, so it names no targets either.
        ->and((new SchemaBuilder)->build($resource, viewsUser(2))['list']['views'])->toBe(['kanban' => ['group' => 'status']]);

    $build = fn (ListView $list) => fn () => (new SchemaBuilder)->build(viewsFixtureResource($list, null, [$move]), viewsUser(1));
    expect($build(viewsList()->kanban('status', 'move', 'val', ['done', 'ghost'])))->toThrow(InvalidArgumentException::class, 'is not a value of')
        ->and(fn () => ListView::make()->kanban('status', null, null, ['done']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ListView::make()->kanban('status', 'move', 'val', []))->toThrow(InvalidArgumentException::class);
});

it('exports the board with its move action and value parameter', function () {
    $move = Action::make('move')->label('x.move')->endpoint('test.tasks.status', ['col' => 'status'], 'PUT')->ability('tasks.move');
    $resource = viewsFixtureResource(viewsList()->kanban('status', 'move', 'val'), null, [$move]);

    expect((new SchemaBuilder)->build($resource, viewsUser(1))['list']['views'])
        ->toBe(['kanban' => ['group' => 'status', 'move' => 'move', 'param' => 'val']]);
});

it('defaults the board value parameter to the group field and leaves a read-only board without a move action', function () {
    $move = Action::make('move')->label('x.move')->endpoint('test.tasks.status', [], 'PUT');

    expect(ListView::make()->kanban('status', 'move')->getKanban())->toBe(['group' => 'status', 'move' => 'move', 'param' => 'status'])
        ->and((new SchemaBuilder)->build(viewsFixtureResource(viewsList()->kanban('status'), null, [$move]), viewsUser(1))['list']['views'])
        ->toBe(['kanban' => ['group' => 'status']]);
});

it('gives a read-only board to a user who may not run the move action', function () {
    $move = Action::make('move')->label('x.move')->endpoint('test.tasks.status', [], 'PUT')->ability('tasks.move');
    $resource = viewsFixtureResource(viewsList()->kanban('status', 'move'), null, [$move]);

    expect((new SchemaBuilder)->build($resource, viewsUser(2))['list']['views'])->toBe(['kanban' => ['group' => 'status']]);
});

it('makes the board read-only for a user without the manage ability', function () {
    $move = Action::make('move')->label('x.move')->endpoint('test.tasks.status', [], 'PUT');
    $resource = viewsFixtureResource(viewsList()->kanban('status', 'move'), null, [$move], ['view' => 'tasks.view', 'manage' => 'tasks.manage']);

    expect((new SchemaBuilder)->build($resource, viewsUser(2))['list']['views'])->toBe(['kanban' => ['group' => 'status']]);
});

it('drops the board when the user may not see its group field', function () {
    $resource = viewsFixtureResource(viewsList()->kanban('secret_kind')->calendar('due_on'));

    expect((new SchemaBuilder)->build($resource, viewsUser(1))['list']['views'])->toHaveKeys(['kanban', 'calendar'])
        ->and((new SchemaBuilder)->build($resource, viewsUser(2))['list']['views'])->toBe(['calendar' => ['date' => 'due_on']]);
});

it('refuses a board on a field that is not an enum or status filter, or with an unknown or bulk move action', function () {
    $build = fn (ListView $list, array $actions = []) => fn () => (new SchemaBuilder)->build(viewsFixtureResource($list, null, $actions), viewsUser(1));
    $bulk = Action::make('close')->label('x.close')->endpoint('test.tasks.close')->bulk();

    expect($build(viewsList()->kanban('name')))->toThrow(InvalidArgumentException::class, 'needs an enum or status field')
        ->and($build(viewsList()->kanban('ghost')))->toThrow(InvalidArgumentException::class, 'needs an enum or status field')
        ->and($build(ListView::make()->columns(['name'])->endpoint('test.tasks.index')->kanban('status')))->toThrow(InvalidArgumentException::class, 'must also be a list filter')
        ->and($build(viewsList()->kanban('status', 'ghost')))->toThrow(InvalidArgumentException::class, 'must be a declared action that is not bulk')
        ->and($build(viewsList()->kanban('status', 'close'), [$bulk]))->toThrow(InvalidArgumentException::class, 'must be a declared action that is not bulk')
        ->and(fn () => ListView::make()->kanban(''))->toThrow(InvalidArgumentException::class);
});

it('exports the calendar with its end field and range parameters only when set', function () {
    $build = fn (ListView $list) => (new SchemaBuilder)->build(viewsFixtureResource($list), viewsUser(1))['list']['views']['calendar'];

    expect($build(viewsList()->calendar('due_on')))->toBe(['date' => 'due_on'])
        ->and($build(viewsList()->calendar('due_on', 'ends_at', 'from', 'to')))->toBe(['date' => 'due_on', 'end' => 'ends_at', 'from' => 'from', 'to' => 'to']);
});

it('refuses a calendar on a field that is not a date, and half a range', function () {
    $build = fn (ListView $list) => fn () => (new SchemaBuilder)->build(viewsFixtureResource($list), viewsUser(1));

    expect($build(viewsList()->calendar('name')))->toThrow(InvalidArgumentException::class, 'needs date fields')
        ->and($build(viewsList()->calendar('due_on', 'status')))->toThrow(InvalidArgumentException::class, 'needs date fields')
        ->and(fn () => ListView::make()->calendar('due_on', null, 'from'))->toThrow(InvalidArgumentException::class, 'both range parameters')
        ->and(fn () => ListView::make()->calendar(''))->toThrow(InvalidArgumentException::class);
});

it('exports the duplicate exceptions of a create form', function () {
    $form = FormView::create(['name', 'code'])->endpoint('test.tasks.store')->duplicable(['code']);

    expect((new SchemaBuilder)->build(viewsFixtureResource(viewsList(), $form), viewsUser(1))['form']['duplicate'])->toBe(['except' => ['code']])
        ->and((new SchemaBuilder)->build(viewsFixtureResource(viewsList(), FormView::create(['name'])->endpoint('test.tasks.store')->duplicable()), viewsUser(1))['form']['duplicate'])
        ->toBe(['except' => []]);
});

it('refuses a duplicate exception that is not a create field and ignores duplicable without a create form', function () {
    $bad = FormView::create(['name'])->endpoint('test.tasks.store')->duplicable(['code']);
    $updateOnly = FormView::make()->update(['name'])->updateEndpoint('test.tasks.status', 'PUT')->duplicable();

    expect(fn () => (new SchemaBuilder)->build(viewsFixtureResource(viewsList(), $bad), viewsUser(1)))->toThrow(InvalidArgumentException::class, 'are not create fields')
        ->and((new SchemaBuilder)->build(viewsFixtureResource(viewsList(), $updateOnly), viewsUser(1))['form'])->not->toHaveKey('duplicate');
});
