<?php

declare(strict_types=1);

use App\Models\User;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Models\Workflows\WorkflowInstance;
use Cms\Core\Models\Workflows\WorkflowInstanceStep;
use Cms\Core\Models\Workflows\WorkflowProject;
use Cms\Core\Models\Workflows\WorkflowPublishReceipt;
use Cms\Core\Services\Workflow\Guard\WorkflowAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;

/*
 * A post whose outcome is unknown keeps its receipt key held; a person who checked the page releases it from the
 * steps of the run.
 */

uses(Cms\Core\Tests\TestCase::class, RefreshDatabase::class);

/** @param list<string> $permissions */
function receiptUser(array $permissions): User
{
    $user = new class extends User {
        /** @var list<string> */
        public array $grantedKeys = [];

        public function permissionKeys(): array
        {
            return $this->grantedKeys;
        }
    };
    $user->grantedKeys = $permissions;
    $user->forceFill(['id' => 501, 'name' => 'Run Viewer', 'email' => 'viewer@example.com', 'password' => 'x']);
    $user->exists = true;

    return $user;
}

beforeEach(function (): void {
    $this->withoutMiddleware();
    $this->editor = receiptUser(['workflow_project.viewAny', 'workflow_project.update']);

    $project = WorkflowProject::query()->create(['name' => 'Post', 'slug' => 'post', 'target_entity_type' => 'none']);

    $this->receipt = WorkflowPublishReceipt::query()->create(['receipt_key' => 'story-7', 'integration' => 'facebook_page', 'state' => 'uncertain']);
    $this->run = WorkflowInstance::query()->create(['project_id' => $project->id, 'target_type' => WorkflowProject::class, 'status' => 'failed', 'started_at' => now(), 'finished_at' => now()]);
    WorkflowInstanceStep::query()->create([
        'instance_id' => $this->run->id, 'step_id' => null, 'status' => 'failed', 'started_at' => now(), 'finished_at' => now(),
        'result_data' => ['result' => ['payload' => ['posted' => false, 'receipt_id' => $this->receipt->id], 'retry' => ['attempt' => 1, 'max' => 0]]],
    ]);
    $this->steps = "/api/v2/admin/workflow/instances/{$this->run->id}/steps";
    $this->release = "/api/v2/admin/workflow/instances/{$this->run->id}/receipts/{$this->receipt->id}/release";
});

it('lets a person who may edit the workflow release a post of unknown outcome, once', function (): void {
    Sanctum::actingAs($this->editor);
    Event::fake([AuditLogEvent::class]);

    $this->getJson($this->steps)->assertOk()->assertJsonPath('data.0.held_receipt_id', $this->receipt->id);
    $this->postJson($this->release)->assertOk();

    expect(WorkflowPublishReceipt::query()->count())->toBe(0);
    Event::assertDispatched(AuditLogEvent::class, fn (AuditLogEvent $event): bool => $event->action === WorkflowAudit::PUBLISH_RECEIPT_RELEASED);
    $this->getJson($this->steps)->assertOk()->assertJsonPath('data.0.held_receipt_id', null);
    $this->postJson($this->release)->assertStatus(409)->assertJsonPath('error_code', 'receipt_not_held');
});

it('refuses the release to a person who may only read the runs', function (): void {
    Sanctum::actingAs(receiptUser(['workflow_project.viewAny']));

    $this->postJson($this->release)->assertStatus(403);
    expect(WorkflowPublishReceipt::query()->count())->toBe(1);
});

it('keeps a receipt that is posted, still being posted, or not of this run', function (?string $state): void {
    Sanctum::actingAs($this->editor);
    $this->receipt->update(['state' => $state]);

    $this->getJson($this->steps)->assertOk()->assertJsonPath('data.0.held_receipt_id', null);
    $this->postJson($this->release)->assertStatus(409);

    $other = WorkflowPublishReceipt::query()->create(['receipt_key' => 'story-8', 'integration' => 'facebook_page', 'state' => 'uncertain']);
    $this->postJson(str_replace("/receipts/{$this->receipt->id}/", "/receipts/{$other->id}/", $this->release))->assertStatus(409);

    expect(WorkflowPublishReceipt::query()->count())->toBe(2);
})->with(['posted' => ['posted'], 'posted before the state existed' => [null], 'on its way' => ['processing']]);

it('releases a post whose worker died', function (): void {
    Sanctum::actingAs($this->editor);
    $this->receipt->forceFill(['state' => 'processing', 'updated_at' => now()->subMinutes(6)])->save();

    $this->postJson($this->release)->assertOk();
    expect(WorkflowPublishReceipt::query()->count())->toBe(0);
});
