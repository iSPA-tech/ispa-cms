<?php

declare(strict_types=1);

namespace App\Contracts\SiteTemplates;

use App\Support\SiteTemplates\SiteTemplateException;

/**
 * Issues the signed, one-time preview URL of a downloaded website template's draft page. The Widget module binds it
 * (its signed preview sessions carry the template); without the module there is no preview.
 */
interface SiteTemplatePreviewIssuer
{
    /**
     * @param  array<string, string>  $routeParameters
     * @return array{url: string, expires_at: string}
     *
     * @throws SiteTemplateException TEMPLATE_PREVIEW_UNAVAILABLE when no session can be issued
     */
    public function issue(
        string $template,
        string $version,
        string $pageUuid,
        string $locale,
        string $routeName,
        array $routeParameters,
        ?int $actorId,
    ): array;
}
