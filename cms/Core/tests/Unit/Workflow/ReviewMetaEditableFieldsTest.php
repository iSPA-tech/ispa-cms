<?php

namespace Cms\Core\Tests\Unit\Workflow;

use Cms\Core\Services\Agentic\AgentApprovalService;
use Cms\Core\Workflows\Runtime\Runners\Human\ReviewMeta;
use PHPUnit\Framework\TestCase;

final class ReviewMetaEditableFieldsTest extends TestCase
{
    public function test_a_plain_name_means_the_proposed_change_before_the_note_of_the_review(): void
    {
        // A review carries its own `summary` (a note about the review) next to the summary the change would publish.
        $envelope = ['artifact_type' => 'story_review', 'payload' => ['summary' => 'Ready to review.', 'proposed_change' => ['summary' => 'Text', 'history' => 'Text']]];

        $this->assertSame(
            ['proposed_change.summary', 'proposed_change.history'],
            ReviewMeta::editableFields(['summary', 'history', 'proposed_change.summary', 'proposed_change.history'], $envelope),
        );
    }

    public function test_other_names_stay_as_they_are(): void
    {
        $payload = ['summary' => 'Reply to ticket #1', 'reply' => 'Hello', 'proposed_change' => ['title' => 'T']];

        $this->assertSame(['reply', 'summary', 'data.title'], ReviewMeta::editableFields(['reply', ' summary ', '', 'data.title'], ['artifact_type' => 'reply', 'payload' => $payload]));
        $this->assertSame(['changes.title'], ReviewMeta::editableFields(['title', 'changes.title'], ['artifact_type' => AgentApprovalService::WORKFLOW_FIELD_PATCH_TYPE, 'payload' => []]));
    }
}
