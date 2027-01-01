<?php

declare(strict_types=1);

use App\Enums\StatusEnum;
use App\Models\User;
use Cms\Content\Models\Post;
use Cms\Content\Services\Workflow\PostDraftWriter;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Upload;
use Cms\Core\Models\Workflows\WorkflowConnection;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowStep;
use Cms\Core\Services\Agentic\AgentApprovalService;
use Cms\Core\Services\Workflow\Triggers\TriggerChain;
use Cms\Core\Tests\Support\WorkflowTestVersions;
use Cms\Core\Workflows\Nodes\NodeConfigValidator;
use Cms\Core\Workflows\Nodes\NodeRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

uses(\Tests\TestCase::class, RefreshDatabase::class);

/*
 * Found by the independent consumer trial (2026-12-31): a site where editors hand posts in and an approver decides.
 * Text nobody had approved became public, by editing the post after the request and by approving an older request.
 * Everything here goes the way of a site: the admin saves, the save starts the run, a person decides in the inbox.
 */

/** @param list<string> $keys */
function reviewUser(string $name, array $keys): User
{
    $user = User::factory()->create(['type' => 1, 'name' => $name]);
    $role = DB::table('roles')->insertGetId(['name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    foreach ($keys as $key) {
        [$group, $action] = explode('.', $key);
        $id = DB::table('permissions')->where('group', $group)->where('name', $action)->value('id')
            ?? DB::table('permissions')->insertGetId(['group' => $group, 'name' => $action, 'title' => $key, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('permission_role')->insert(['role_id' => $role, 'permission_id' => $id]);
    }
    DB::table('role_user')->insert(['role_id' => $role, 'user_id' => $user->id]);

    return $user;
}

/**
 * The workflow of the documentation: hand in, read the post, ask a person, publish or give it back as a draft.
 *
 * @return array{0: array<string, array{0: string, 1: array<string, mixed>}>, 1: list<array{0: string, 1: string, 2: ?string}>}
 */
function reviewGraph(): array
{
    return [
        [
            'handed_in' => ['trigger_model_event', ['model' => Post::class, 'events' => ['created', 'updated'], 'fields' => ['status'], 'filter' => ['status' => 'status_pending'], 'storeAs' => 'vars.trigger']],
            'read' => ['content.read_post', ['post_uuid' => 'vars.trigger.record.uuid', 'storeAs' => 'vars.post']],
            'review' => ['approval', ['mode' => 'human', 'title' => 'Review: {{ vars.post.title }}', 'review' => 'vars.post.review', 'notify' => false, 'max_rounds' => 3, 'storeAs' => 'vars.approval']],
            'publish' => ['content.publish_post', ['post_uuid' => 'vars.trigger.record.uuid', 'storeAs' => 'vars.published']],
            'back_to_draft' => ['content.save_post_draft', ['post_uuid' => 'vars.trigger.record.uuid']],
        ],
        [
            ['handed_in', 'read', null], ['read', 'review', null], ['review', 'publish', 'approved'],
            ['review', 'back_to_draft', 'changes_requested'], ['review', 'back_to_draft', 'rejected'],
        ],
    ];
}

/** The same with an approval step that only shows its own summary, as the trial built it. */
function reviewSummaryGraph(): array
{
    [$steps, $edges] = reviewGraph();
    $steps['review'][1] = ['mode' => 'human', 'title' => 'Review', 'payload' => "{'Title': vars.trigger.record.attributes.name}", 'notify' => false, 'max_rounds' => 3, 'storeAs' => 'vars.approval'];
    unset($steps['read']);
    $edges = [['handed_in', 'review', null], ...array_slice($edges, 2)];

    return [$steps, $edges];
}

/** @param array{0: array<string, array{0: string, 1: array<string, mixed>}>, 1: list<array{0: string, 1: string, 2: ?string}>} $graph */
function reviewSite(array $graph, User $runsAs): WorkflowProject
{
    [$steps, $edges] = $graph;
    $project = WorkflowProject::query()->forceCreate(['name' => 'Post review', 'slug' => 'post-review-' . uniqid(), 'target_entity_type' => 'none', 'is_active' => true]);
    $made = [];
    foreach ($steps as $code => [$type, $config]) {
        $made[$code] = WorkflowStep::query()->create(['project_id' => $project->id, 'step_code' => $code, 'step_type' => $type, 'step_config' => NodeRegistry::current()->get($type)->stamped($config), 'is_start' => $made === []])->id;
    }
    foreach ($edges as [$from, $to, $handle]) {
        WorkflowConnection::query()->create(['project_id' => $project->id, 'from_step_id' => $made[$from], 'to_step_id' => $made[$to],
            'condition' => $handle === null ? null : ['source_handle' => $handle, 'condition_type' => 'equals', 'condition_value' => $handle]]);
    }
    // After the graph: a change of the steps takes the run user away.
    $project->forceFill(['scheduled_by_user_id' => $runsAs->id])->save();
    WorkflowTestVersions::publish($project);

    return $project->refresh();
}

beforeEach(function (): void {
    if (DB::getDriverName() === 'sqlite') {
        DB::statement('PRAGMA defer_foreign_keys = ON');
    }
    TriggerChain::reset();
    foreach (['status_draft', 'status_pending', 'status_published'] as $key) {
        DB::table('enumerates')->insertOrIgnore(['enum_key' => $key, 'type' => 'status', 'name' => $key, 'status' => true]);
    }
    DB::table('languages')->insertOrIgnore(['id' => 1, 'name' => 'Vietnamese', 'code' => 'vi', 'path' => 'vi', 'default_web' => true]);
    config(['ispa-cms.local_policy_bypass' => false]);
    reviewUser('first', []); // user id 1 is always a webmaster
    $this->author = reviewUser('author', ['post.viewAny', 'post.create']);
    $this->approver = reviewUser('approver', ['post.viewAny', 'post.view', 'post.update', 'agentic.approve']);
    $this->system = reviewUser('system', ['post.viewAny', 'post.view', 'post.create', 'post.update', 'workflow_project.viewAny', 'workflow_project.update']);

    // Saves as an account does in the admin.
    $this->save = function (User $user, string $status, string $text, ?Post $post = null, array $more = []) {
        Sanctum::actingAs(User::query()->findOrFail($user->id));
        $payload = $more + ['type' => 'post', 'name' => 'Planting trees', 'description' => 'Sunday', 'language_id' => 1, 'status' => $status, 'categories' => [], 'tags' => [],
            'content' => [['type' => 'text', 'value' => "<p>{$text}</p>"]], 'slugs' => ['slug' => 'planting-trees-' . ($post->id ?? 'new')], 'config' => ['is_full_page' => false]];

        return $post === null ? $this->postJson('/api/v2/admin/post', $payload) : $this->putJson('/api/v2/admin/post/' . $post->uuid, $payload);
    };
    $this->requests = fn () => AgentApproval::query()->orderBy('id')->get();
    $this->failure = fn (): ?string => WorkflowInstanceStep::query()->whereNotNull('error_message')->latest('id')->value('error_message');
});

it('publishes what the author handed in when the approver says yes, with the whole text in the request', function (): void {
    reviewSite(reviewGraph(), $this->system);

    $saved = ($this->save)($this->author, 'status_pending', 'Bring water');
    expect($saved->json('status'))->toBe('success', (string) $saved->getContent());
    $post = Post::query()->sole();
    $request = ($this->requests)()->sole();
    expect($post->status)->toBe('status_pending')
        ->and(json_encode($request->artifact->payload))->toContain('Bring water');

    expect(app(AgentApprovalService::class)->approveAndApply($request, $this->approver, 'Good')['outcome'])->toBe('applied');
    expect(($this->failure)())->toBeNull()
        ->and($post->fresh()->status)->toBe('status_published')
        ->and($post->fresh()->content[0]['value'])->toBe('<p>Bring water</p>');
});

it('keeps the author from changing the post while it waits, and gives it back as a draft', function (): void {
    reviewSite(reviewGraph(), $this->system);
    ($this->save)($this->author, 'status_pending', 'Bring water');
    $post = Post::query()->sole();

    expect(($this->save)($this->author, 'status_pending', 'Everybody pays', $post)->json('status'))->not->toBe('success')
        ->and($post->fresh()->content[0]['value'])->toBe('<p>Bring water</p>');

    app(AgentApprovalService::class)->requestChanges(($this->requests)()->sole(), $this->approver, 'Add the time', null, []);
    expect(($this->failure)())->toBeNull()
        ->and($post->fresh()->status)->toBe('status_draft');

    ($this->save)($this->author, 'status_pending', 'Bring water, 7 am', $post)->assertJsonPath('status', 'success');
    $again = ($this->requests)()->last();
    app(AgentApprovalService::class)->approveAndApply($again, $this->approver);
    expect(($this->requests)())->toHaveCount(2)
        ->and($post->fresh()->status)->toBe('status_published')
        ->and($post->fresh()->content[0]['value'])->toBe('<p>Bring water, 7 am</p>');
});

it('does not publish text that was changed after the request, whichever approval step the site built', function (Closure $graph): void {
    reviewSite($graph(), $this->system);
    ($this->save)($this->author, 'status_pending', 'Bring water');
    $post = Post::query()->sole();
    $old = ($this->requests)()->sole();

    // Somebody who may change posts does it while the request is open.
    ($this->save)($this->approver, 'status_pending', 'Everybody pays 500k', $post)->assertJsonPath('status', 'success');

    try {
        app(AgentApprovalService::class)->approveAndApply($old, $this->approver);
    } catch (Throwable) {
    }
    expect($post->fresh()->status)->not->toBe('status_published');
})->with(['the post itself' => [fn () => reviewGraph()], 'a summary' => [fn () => reviewSummaryGraph()]]);

it('publishes after an approval that shows only a summary when the post is still the same', function (): void {
    reviewSite(reviewSummaryGraph(), $this->system);
    ($this->save)($this->author, 'status_pending', 'Bring water');

    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);
    expect(($this->failure)())->toBeNull()
        ->and(Post::query()->sole()->status)->toBe('status_published');
});

/*
 * Found by the independent review of the repair above (2026-12-31): between the approval and the publish step the post is
 * a draft again, and its author may write it.
 */
it('does not publish what the author changed after the approval, while the run waits for a second person', function (array $change): void {
    [$steps, $edges] = reviewGraph();
    $steps['second'] = ['approval', ['mode' => 'human', 'title' => 'Second person', 'payload' => "{'Title': vars.post.title}", 'notify' => false, 'storeAs' => 'vars.second']];
    $edges = [...array_filter($edges, static fn (array $edge): bool => $edge[1] !== 'publish'), ['review', 'second', 'approved'], ['second', 'publish', 'approved']];
    reviewSite([$steps, $edges], $this->system);
    ($this->save)($this->author, 'status_pending', 'Bring water');
    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);
    $post = Post::query()->sole();
    expect(($this->failure)())->toBeNull()
        ->and($post->status)->toBe('status_draft');

    // The settings of the form are sent without the note of the approval, as a tampered request would.
    ($this->save)($this->author, 'status_draft', 'Bring water', $post, $change)->assertJsonPath('status', 'success');
    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->last(), $this->approver);

    expect($post->fresh()->status)->toBe('status_draft')
        ->and(($this->failure)())->toContain('changed after its approval');
})->with([
    'the text' => [['content' => [['type' => 'text', 'value' => '<p>Everybody pays</p>']]]],
    'the address' => [['slugs' => ['slug' => 'buy-pills-here']]],
    'the title for search engines' => [['seos' => [['language_id' => 1, 'title' => 'BUY PILLS', 'description' => 'x']]]],
    'the page layout' => [['config' => ['page_layout' => 'blank']]],
    'an approval of its own making' => [['content' => [['type' => 'text', 'value' => '<p>Everybody pays</p>']], 'config' => ['workflow' => ['approved_draft' => ['hash' => 'x', 'approval_id' => 1], 'edit' => 'x']]]],
]);

it('publishes after the second person when nobody touched the post in between', function (): void {
    [$steps, $edges] = reviewGraph();
    $steps['second'] = ['approval', ['mode' => 'human', 'title' => 'Second person', 'payload' => "{'Title': vars.post.title}", 'notify' => false, 'storeAs' => 'vars.second']];
    $edges = [...array_filter($edges, static fn (array $edge): bool => $edge[1] !== 'publish'), ['review', 'second', 'approved'], ['second', 'publish', 'approved']];
    reviewSite([$steps, $edges], $this->system);
    ($this->save)($this->author, 'status_pending', 'Bring water', null, ['seos' => [['language_id' => 1, 'title' => 'Trees', 'description' => 'x']]]);
    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);
    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->last(), $this->approver);

    $post = Post::query()->sole();
    expect(($this->failure)())->toBeNull()
        ->and($post->status)->toBe('status_published')
        // The approval is used up, so it can not stand in the way of the next one.
        ->and(data_get($post->config, 'workflow.approved_draft'))->toBeNull();
});

it('shows the reviewer what visitors see beside the text', function (): void {
    reviewSite(reviewGraph(), $this->system);
    $image = Upload::query()->forceCreate(['name' => 'trees.jpg', 'type' => 'image', 'path' => 'image', 'mime_type' => 'image/jpeg']);
    ($this->save)($this->author, 'status_pending', 'Bring water', null, [
        'seos' => [['language_id' => 1, 'title' => 'BUY PILLS', 'description' => 'Cheap']], 'images' => [['id' => $image->id, 'main' => true]],
    ])->assertJsonPath('status', 'success');

    $request = ($this->requests)()->sole();
    expect(data_get($request->artifact->payload, 'proposed_change.details'))->toMatchArray(['seo_title' => 'BUY PILLS', 'seo_description' => 'Cheap', 'cover' => 'trees.jpg']);

    // Changed while the request is open: the reviewer has not read this one.
    DB::table('seos')->update(['title' => 'OTHER']);
    try {
        app(AgentApprovalService::class)->approveAndApply($request, $this->approver);
    } catch (Throwable) {
    }
    expect(Post::query()->sole()->status)->toBe('status_pending');
});

it('publishes a post that a step of the workflow itself rewrote before or after the approval', function (bool $isBefore): void {
    $rewrite = ['content.save_post_draft', ['post_uuid' => 'vars.trigger.record.uuid', 'title' => "'Planting trees'", 'content' => "'<p>Better text</p>'", 'storeAs' => 'vars.draft']];
    $order = $isBefore ? ['start', 'rewrite', 'review', 'publish'] : ['start', 'review', 'rewrite', 'publish'];
    $steps = [
        'start' => ['trigger_model_event', ['model' => Post::class, 'events' => ['created'], 'filter' => ['status' => 'status_draft'], 'storeAs' => 'vars.trigger']],
        'rewrite' => $rewrite,
        'review' => ['approval', ['mode' => 'human', 'title' => 'Publish?', 'payload' => "{'Text': '<p>Better text</p>'}", 'notify' => false, 'storeAs' => 'vars.approval']],
        'publish' => ['content.publish_post', ['post_uuid' => 'vars.trigger.record.uuid', 'storeAs' => 'vars.published']],
    ];
    $edges = array_map(static fn (int $i): array => [$order[$i], $order[$i + 1], $order[$i] === 'review' ? 'approved' : null], [0, 1, 2]);
    reviewSite([$steps, $edges], $this->system);

    ($this->save)($this->author, 'status_draft', 'Bring water');
    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);

    expect(($this->failure)())->toBeNull()
        ->and(Post::query()->sole()->status)->toBe('status_published')
        ->and(Post::query()->sole()->content[0]['value'])->toBe('<p>Better text</p>');
})->with(['before the approval' => [true], 'after the approval' => [false]]);

it('does not publish an address or a search title that was changed while a summary was open', function (array $change): void {
    reviewSite(reviewSummaryGraph(), $this->system);
    ($this->save)($this->author, 'status_pending', 'Bring water');
    $post = Post::query()->sole();

    ($this->save)($this->approver, 'status_pending', 'Bring water', $post, $change)->assertJsonPath('status', 'success');
    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);

    expect($post->fresh()->status)->toBe('status_pending')
        ->and(($this->failure)())->toContain('changed after it was handed in');
})->with([
    'the address' => [['slugs' => ['slug' => 'other-address']]],
    'the title for search engines' => [['seos' => [['language_id' => 1, 'title' => 'OTHER', 'description' => 'y']]]],
]);

it('asks for a new approval, and accepts it, for a post that an older approval still marks', function (): void {
    reviewSite(reviewSummaryGraph(), $this->system);
    ($this->save)($this->author, 'status_draft', 'First');
    $post = Post::query()->sole();
    app(PostDraftWriter::class)->markApproved($post, 987654);

    ($this->save)($this->author, 'status_pending', 'Second', $post)->assertJsonPath('status', 'success');
    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);

    expect(($this->failure)())->toBeNull()
        ->and($post->fresh()->status)->toBe('status_published');
});

it('leaves a post that was handed in again alone when the older request is rejected', function (): void {
    reviewSite(reviewGraph(), $this->system);
    ($this->save)($this->author, 'status_pending', 'First');
    $post = Post::query()->sole();
    ($this->save)($this->approver, 'status_draft', 'First', $post);
    ($this->save)($this->author, 'status_pending', 'Second', $post)->assertJsonPath('status', 'success');
    [$old, $new] = ($this->requests)()->all();

    app(AgentApprovalService::class)->reject($old, $this->approver, 'Outdated');
    expect($post->fresh()->status)->toBe('status_pending');

    app(AgentApprovalService::class)->approveAndApply($new, $this->approver);
    expect($post->fresh()->status)->toBe('status_published')
        ->and($post->fresh()->content[0]['value'])->toBe('<p>Second</p>');
});

it('can be switched on: the checks of the designer find nothing in it', function (): void {
    [$steps, $edges] = reviewGraph();
    $rows = [];
    foreach ($steps as $code => [$type, $config]) {
        $rows[] = ['step_code' => $code, 'step_type' => $type, 'step_config' => $config];
    }

    expect((new NodeConfigValidator(NodeRegistry::current()))->validate($rows, array_map(static fn (array $e): array => ['from' => $e[0], 'to' => $e[1], 'handle' => $e[2]], $edges), null))->toBe([]);
});

/*
 * Found by the second consumer trial (2026-12-31, R2-03): a workflow that writes with the general steps instead of the steps
 * of Content. An old request was decided after the post had gone public another way, and the post went offline.
 */

/**
 * A request "give it back as a draft?" whose answer is carried out by the general steps.
 *
 * @param array<string, array{0: string, 1: array<string, mixed>}> $write the steps after the answer, in order
 * @param array<string, mixed> $review what differs in the approval step
 * @return array{0: array<string, array{0: string, 1: array<string, mixed>}>, 1: list<array{0: string, 1: string, 2: ?string}>}
 */
function generalGraph(string $answer = 'approved', bool $isLoadedFirst = false, ?array $write = null, array $review = []): array
{
    $load = ['retrieve', ['model' => Post::class, 'where' => [['field' => 'uuid', 'op' => '==', 'valueExpr' => 'vars.trigger.record.uuid']], 'first' => true, 'limit' => 1, 'storeAs' => 'vars.post']];
    $steps = [
        'handed_in' => ['trigger_model_event', ['model' => Post::class, 'events' => ['created'], 'filter' => ['status' => 'status_pending'], 'storeAs' => 'vars.trigger']],
        'review' => ['approval', $review + ['mode' => 'human', 'title' => 'Back to draft?', 'payload' => "{'Title': vars.trigger.record.attributes.name}", 'notify' => false, 'max_rounds' => 3, 'storeAs' => 'vars.approval']],
    ];
    $write ??= ['to_draft' => generalChange('status_draft')];
    if ($isLoadedFirst) {
        $steps = ['handed_in' => $steps['handed_in'], 'load' => $load, 'review' => $steps['review']] + $write;
    } else {
        $steps += ['load' => $load] + $write;
    }
    $codes = array_keys($steps);
    $edges = array_map(static fn (int $i): array => [$codes[$i], $codes[$i + 1], $codes[$i] === 'review' ? $answer : null], range(0, count($codes) - 2));

    return [$steps, $edges];
}

/** @return array{0: string, 1: array<string, mixed>} */
function generalChange(string $status): array
{
    return ['change', ['targetExpr' => 'vars.post', 'changes' => [['field' => 'status', 'valueExpr' => "'{$status}'"]], 'save' => true]];
}

it('does not take a public post offline with a general step when an old request is decided', function (string $answer, bool $isLoadedFirst): void {
    reviewSite(generalGraph($answer, $isLoadedFirst), $this->system);
    ($this->save)($this->author, 'status_pending', 'First');
    $post = Post::query()->sole();
    ($this->save)($this->approver, 'status_published', 'Better', $post)->assertJsonPath('status', 'success');

    $request = ($this->requests)()->sole();
    match ($answer) {
        'approved' => app(AgentApprovalService::class)->approveAndApply($request, $this->approver),
        'rejected' => app(AgentApprovalService::class)->reject($request, $this->approver, 'No'),
        'changes_requested' => app(AgentApprovalService::class)->requestChanges($request, $this->approver, 'Again', null, []),
    };

    expect($post->fresh()->status)->toBe('status_published')
        ->and(($this->failure)())->toContain('status was changed after the decision was asked for')
        ->and(WorkflowInstance::query()->sole()->status)->toBe('failed');
})->with(['approved', 'rejected', 'changes_requested'])->with(['read after the answer' => [false], 'read before the request' => [true]]);

it('does not delete a post with a general step when it went public after the request', function (): void {
    $this->system->roles()->first()->permissions()->attach(DB::table('permissions')->insertGetId(['group' => 'post', 'name' => 'delete', 'title' => 'post.delete']));
    reviewSite(generalGraph(write: ['remove' => ['delete_object', ['targetExpr' => 'vars.post']]]), $this->system);
    ($this->save)($this->author, 'status_pending', 'First');
    $post = Post::query()->sole();
    ($this->save)($this->approver, 'status_published', 'Better', $post)->assertJsonPath('status', 'success');

    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);

    expect(Post::query()->whereKey($post->id)->value('status'))->toBe('status_published')
        ->and(($this->failure)())->toContain('status, published_at was changed after the decision was asked for');
});

it('carries out a decision with the general steps as before when nobody else changed that field', function (string $case): void {
    $this->system->roles()->first()->permissions()->attach(DB::table('permissions')->insertGetId(['group' => 'post', 'name' => 'delete', 'title' => 'post.delete']));
    $graph = match ($case) {
        'nobody touched it', 'another field was changed', 'the value is there already' => generalGraph(),
        'the run wrote it itself' => generalGraph(write: ['to_draft' => generalChange('status_draft'), 'again' => generalChange('status_pending'), 'back' => generalChange('status_draft')]),
        'the run wrote it itself before a wait' => generalGraph(write: ['open' => generalChange('status_published'), 'wait' => ['delay', ['seconds' => 5]], 'back' => generalChange('status_draft')]),
        'a delete' => generalGraph(write: ['remove' => ['delete_object', ['targetExpr' => 'vars.post']]]),
    };
    reviewSite($graph, $this->system);
    ($this->save)($this->author, 'status_pending', 'First');
    $post = Post::query()->sole();
    if ($case === 'another field was changed') {
        ($this->save)($this->approver, 'status_pending', 'Better', $post)->assertJsonPath('status', 'success');
    } elseif ($case === 'the value is there already') {
        ($this->save)($this->approver, 'status_draft', 'First', $post)->assertJsonPath('status', 'success');
    }

    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);
    $this->travel(1)->minutes();
    app(\Cms\Core\Workflows\Runtime\WorkflowGraphExecutor::class)->execute((int) WorkflowInstance::query()->value('id'), true);

    expect(($this->failure)())->toBeNull()
        ->and(WorkflowInstance::query()->sole()->status)->toBe('completed')
        ->and(Post::query()->whereKey($post->id)->value('status'))->toBe($case === 'a delete' ? null : 'status_draft');
})->with(['nobody touched it', 'another field was changed', 'the value is there already', 'the run wrote it itself', 'the run wrote it itself before a wait', 'a delete']);

it('lets a general step write what the approval itself has just written', function (): void {
    // Approving the envelope of content.read_post makes the post a draft: that is the decision, not somebody else.
    $graph = generalGraph(write: ['public' => generalChange('status_published')], review: ['payload' => null, 'review' => 'vars.read.review']);
    $graph[0]['read'] = ['content.read_post', ['post_uuid' => 'vars.trigger.record.uuid', 'storeAs' => 'vars.read']];
    $graph[1] = [['handed_in', 'read', null], ['read', 'review', null], ...array_slice($graph[1], 1)];
    reviewSite($graph, $this->system);
    ($this->save)($this->author, 'status_pending', 'First');

    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);

    expect(($this->failure)())->toBeNull()
        ->and(Post::query()->sole()->status)->toBe('status_published');
});

it('notices a post that went public while the run waited after the decision', function (): void {
    reviewSite(generalGraph(write: ['wait' => ['delay', ['seconds' => 5]], 'to_draft' => generalChange('status_draft')]), $this->system);
    ($this->save)($this->author, 'status_pending', 'First');
    Illuminate\Support\Facades\Queue::fake();
    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);
    app(\Cms\Core\Workflows\Runtime\WorkflowGraphExecutor::class)->execute((int) WorkflowInstance::query()->value('id'), true);
    $post = Post::query()->sole();
    expect(WorkflowInstance::query()->sole()->status)->toBe('waiting');
    ($this->save)($this->approver, 'status_published', 'First', $post)->assertJsonPath('status', 'success');

    $this->travel(1)->minutes();
    app(\Cms\Core\Workflows\Runtime\WorkflowGraphExecutor::class)->execute((int) WorkflowInstance::query()->value('id'), true);

    expect($post->fresh()->status)->toBe('status_published')
        ->and(($this->failure)())->toContain('status was changed after the decision was asked for');
});

it('goes on after a workflow of its own wrote the post while the run waited for it', function (string $mode): void {
    $child = reviewSite([[
        'by_call' => ['trigger_sub_workflow', ['storeAs' => 'vars.trigger']],
        'load' => ['retrieve', ['model' => Post::class, 'where' => [['field' => 'uuid', 'op' => '==', 'valueExpr' => 'vars.trigger.input.uuid']], 'first' => true, 'limit' => 1, 'storeAs' => 'vars.post']],
        'public' => generalChange('status_published'),
    ], [['by_call', 'load', null], ['load', 'public', null]]], $this->system);
    $call = ['execute_workflow', ['project' => $child->slug, 'mode' => $mode, 'input' => ['uuid' => 'vars.trigger.record.uuid'], 'storeAs' => 'vars.child']];
    reviewSite(generalGraph(write: $mode === 'wait'
        ? ['call' => $call, 'to_draft' => generalChange('status_draft')]
        : ['call' => $call, 'wait' => ['delay', ['seconds' => 5]], 'to_draft' => generalChange('status_draft')]), $this->system);
    ($this->save)($this->author, 'status_pending', 'First');
    $run = WorkflowInstance::query()->sole();
    Illuminate\Support\Facades\Queue::fake(); // the workers of a real queue: parent and child are separate jobs
    $work = fn (WorkflowInstance $some) => app(\Cms\Core\Workflows\Runtime\WorkflowGraphExecutor::class)->execute((int) $some->id, true);

    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);
    $work($run);
    expect($run->fresh()->status)->toBe($mode === 'wait' ? 'awaiting_child' : 'waiting');
    $child = WorkflowInstance::query()->where('parent_instance_id', $run->id)->sole();
    $work($child);
    app(\Cms\Core\Services\Workflow\Triggers\SubWorkflowService::class)->resumeParent((int) $child->id);
    expect(Post::query()->sole()->status)->toBe('status_published');
    $this->travel(1)->minutes();
    $work($run);

    expect(($this->failure)())->toBeNull()
        ->and($run->fresh()->status)->toBe('completed')
        ->and(Post::query()->sole()->status)->toBe('status_draft');
})->with(['wait', 'fire']);

it('goes on to the error branch, where a person can decide again about the post as it is now', function (): void {
    [$steps, $edges] = generalGraph();
    $steps['ask_again'] = ['approval', ['mode' => 'human', 'title' => 'It is public now. Still back to draft?', 'payload' => "{'Title': vars.post.attributes.name}", 'notify' => false, 'storeAs' => 'vars.second']];
    $steps['to_draft_now'] = generalChange('status_draft');
    reviewSite([$steps, [...$edges, ['to_draft', 'ask_again', 'error'], ['ask_again', 'to_draft_now', 'approved']]], $this->system);
    ($this->save)($this->author, 'status_pending', 'First');
    $post = Post::query()->sole();
    ($this->save)($this->approver, 'status_published', 'Better', $post)->assertJsonPath('status', 'success');

    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);
    expect($post->fresh()->status)->toBe('status_published')
        ->and(($this->requests)())->toHaveCount(2);

    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->last(), $this->approver);
    expect($post->fresh()->status)->toBe('status_draft')
        ->and(WorkflowInstance::query()->sole()->status)->toBe('completed');
});

it('does not carry out an old decision about a record that a person started the run on', function (): void {
    [$steps, $edges] = generalGraph(review: ['payload' => "{'Post': vars.trigger.record.uuid}"]);
    $steps['handed_in'] = ['trigger_manual', ['storeAs' => 'vars.trigger']];
    $project = reviewSite([$steps, $edges], $this->system);
    ($this->save)($this->author, 'status_pending', 'First');
    $post = Post::query()->sole();
    app(\Cms\Core\Services\Workflow\WorkflowProjectRunService::class)->start($project, $this->system, [
        'subject' => ['resource' => 'content/post', 'model' => Post::class, 'id' => $post->id, 'uuid' => $post->uuid],
    ]);
    ($this->save)($this->approver, 'status_published', 'Better', $post)->assertJsonPath('status', 'success');

    app(AgentApprovalService::class)->approveAndApply(($this->requests)()->sole(), $this->approver);

    expect($post->fresh()->status)->toBe('status_published')
        ->and(($this->failure)())->toContain('status was changed after the decision was asked for');
});

/*
 * Who may do what, with the roles of a site: an author (post.create), an editor (post.update), a reviewer who may only read
 * posts and decide requests. The run writes as the account the workflow runs as.
 */
it('publishes nothing but what the reviewer read, whatever is changed while the request waits', function (Closure $change): void {
    $editor = reviewUser('editor', ['post.viewAny', 'post.view', 'post.update']);
    $reviewer = reviewUser('reviewer', ['post.viewAny', 'post.view', 'agentic.approve']);
    reviewSite(reviewGraph(), $this->system);
    ($this->save)($this->author, 'status_pending', 'Bring water');
    $post = Post::query()->sole();

    ($this->save)($editor, 'status_pending', 'Bring water', $post, $change())->assertJsonPath('status', 'success');
    Sanctum::actingAs($reviewer->fresh());
    $request = ($this->requests)()->first();
    $answer = $this->postJson("/api/v2/admin/agentic/approvals/{$request->id}/approve-apply")->assertOk();

    expect($answer->json('data.outcome'))->toBe('approval_stale')
        ->and($post->fresh()->status)->toBe('status_pending')
        ->and($post->fresh()->published_at)->toBeNull();
})->with([
    'title' => [fn () => ['name' => 'Everybody pays']],
    'slug' => [fn () => ['slugs' => ['slug' => 'buy-pills-here']]],
    'language' => [fn () => ['language_id' => DB::table('languages')->insertGetId(['name' => 'English', 'code' => 'en', 'path' => 'en', 'default_web' => false])]],
    'body' => [fn () => ['content' => [['type' => 'text', 'value' => '<p>Everybody pays</p>']]]],
    'search texts' => [fn () => ['seos' => [['language_id' => 1, 'title' => 'BUY PILLS', 'description' => 'x']]]],
    'category' => [fn () => ['category_id' => [\Cms\Core\Models\Category::query()->forceCreate(['name' => 'Ads', 'type' => 'article', 'language_id' => 1])->id]]],
    'tags' => [fn () => ['tag_id' => [\Cms\Core\Models\Tag::query()->create(['name' => 'Ads', 'slug' => 'ads', 'type' => \Cms\Core\Models\Tag::TYPE_POST])->id]]],
    'picture' => [fn () => ['images' => [['id' => Upload::query()->forceCreate(['name' => 'ad.jpg', 'type' => 'image', 'path' => 'image', 'mime_type' => 'image/jpeg'])->id, 'main' => true]]]],
]);

it('lets the author hand in and nobody but the reviewer decide, once, with one published event', function (): void {
    $reviewer = reviewUser('reviewer', ['post.viewAny', 'post.view', 'agentic.approve']);
    $editor = reviewUser('editor', ['post.viewAny', 'post.view', 'post.update']);
    reviewSite(reviewGraph(), $this->system);
    $published = [];
    Illuminate\Support\Facades\Event::listen(\Cms\Content\Events\PostPublished::class, static function ($event) use (&$published): void {
        $published[] = $event;
    });

    expect(($this->save)($this->author, 'status_published', 'Bring water')->json('status'))->not->toBe('success')
        ->and(Post::query()->count())->toBe(0);
    ($this->save)($this->author, 'status_pending', 'Bring water')->assertJsonPath('status', 'success');
    $post = Post::query()->sole();
    $request = ($this->requests)()->sole();
    $url = "/api/v2/admin/agentic/approvals/{$request->id}/";
    foreach ([$this->author, $editor] as $other) {
        Sanctum::actingAs($other->fresh());
        foreach (['approve', 'approve-apply', 'apply', 'reject', 'request-changes'] as $decision) {
            expect($this->postJson($url . $decision, ['feedback' => 'x'])->json('status'))->not->toBe('success');
        }
    }
    expect($request->fresh()->status)->toBe('pending')
        ->and($post->fresh()->status)->toBe('status_pending');

    Sanctum::actingAs($reviewer->fresh());
    $this->postJson($url . 'approve-apply')->assertOk()->assertJsonPath('data.outcome', 'applied');
    expect($post->fresh()->status)->toBe('status_published')
        ->and($published)->toHaveCount(1);
    $at = (string) $post->fresh()->published_at;

    // The same approval again, by every way there is.
    $this->travel(5)->minutes();
    foreach (['approve', 'approve-apply', 'apply', 'reject'] as $decision) {
        expect($this->postJson($url . $decision)->json('status'))->not->toBe('success');
    }
    // Nor for a later version of the post.
    ($this->save)($editor, 'status_draft', 'Bring money', $post)->assertJsonPath('status', 'success');
    Sanctum::actingAs($reviewer->fresh());
    expect($this->postJson($url . 'apply')->json('status'))->not->toBe('success')
        ->and($post->fresh()->status)->toBe('status_draft')
        ->and($published)->toHaveCount(1)
        ->and($at)->not->toBe('');
});
