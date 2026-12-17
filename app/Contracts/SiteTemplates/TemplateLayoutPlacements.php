<?php

declare(strict_types=1);

namespace App\Contracts\SiteTemplates;

use App\Support\SiteTemplates\SiteTemplateException;

/**
 * The widget site layout as the website template switcher sees it. The Widget module binds it; without the module a
 * template's preset placements cannot be used.
 *
 * Placements are identified by their widget instance uuid: publishing copies placement rows, but each placement a
 * template adds owns one instance for good.
 */
interface TemplateLayoutPlacements
{
    /** Whether the site layout draft holds changes that are not published yet. */
    public function draftBusy(): bool;

    /**
     * Add the preset placements (`theme/widgets/preset.json` entries) to the site layout draft and publish it. Runs
     * inside the caller's transaction, which it holds the layout row lock for; any refusal throws and writes nothing.
     * Only the draft the template's own writes produced is published: a draft that held other changes when the call
     * started, or that anyone saves meanwhile, is refused.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<string> the widget instance uuids of the added placements, in entry order
     *
     * @throws SiteTemplateException TEMPLATE_PRESET_FAILED, TEMPLATE_LAYOUT_DRAFT_BUSY
     */
    public function addAndPublish(array $entries, ?int $actorId): array;

    /**
     * Remove the placements of these instances from the site layout draft and publish it, under the same lock and
     * draft rule as {@see self::addAndPublish()}. A missing layout or draft is a failure, never a silent success.
     *
     * @param  list<string>  $instanceUuids
     *
     * @throws SiteTemplateException TEMPLATE_PRESET_FAILED, TEMPLATE_LAYOUT_DRAFT_BUSY
     */
    public function removeAndPublish(array $instanceUuids, ?int $actorId): void;

    /**
     * The instance uuids among these that have a placement in the published site layout.
     *
     * @param  list<string>  $instanceUuids
     * @return list<string>
     */
    public function live(array $instanceUuids): array;
}
