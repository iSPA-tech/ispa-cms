<?php

declare(strict_types=1);

namespace Cms\Core\Tests\Fixtures\Agents;

use Cms\Core\Agents\Attributes\AgentTool;
use Cms\Core\Agents\Contracts\ArtifactApplierInterface;
use Cms\Core\Models\Agents\AgentApproval;
use Cms\Core\Models\Agents\AgentArtifact;

/**
 * A tool that stages a change for approval, together with the applier that writes the change later.
 */
final class ProposalToolFixtureService implements ArtifactApplierInterface
{
    public const ARTIFACT_TYPE = 'fixture_change';

    /** Without a dot: names with a dot are looked up in the permission tables instead of Gate::define(). */
    public const ABILITY = 'fixture-change';

    public static int $applied = 0;

    #[AgentTool(name: 'fixture.propose', family: 'fixture', moduleScope: 'fixture', contractSteward: 'fixture', sideEffectClass: 'staged_write', approvalRequired: true)]
    public function propose_tool(): array
    {
        return self::proposal();
    }

    #[AgentTool(name: 'fixture.propose_as_user', family: 'fixture', moduleScope: 'fixture', contractSteward: 'fixture', sideEffectClass: 'staged_write', approvalRequired: true, ability: self::ABILITY)]
    public function propose_as_user_tool(): array
    {
        return self::proposal();
    }

    public function apply(AgentArtifact $artifact, AgentApproval $approval): array
    {
        self::$applied++;

        return ['message' => 'applied'];
    }

    /** @return array<string, mixed> */
    private static function proposal(): array
    {
        return [
            'artifact_type' => self::ARTIFACT_TYPE,
            'subject_type' => 'fixture_subject',
            'subject_id' => '7',
            'payload' => ['summary' => 'Change the text', 'proposed_change' => ['body' => 'new']],
        ];
    }
}
