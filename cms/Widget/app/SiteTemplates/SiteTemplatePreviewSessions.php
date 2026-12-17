<?php

declare(strict_types=1);

namespace Cms\Widget\SiteTemplates;

use App\Contracts\SiteTemplates\SiteTemplatePreviewIssuer;
use App\Support\SiteTemplates\SiteTemplateException;
use Cms\Widget\Preview\WidgetPreviewMintResult;
use Cms\Widget\Preview\WidgetPreviewSessionService;
use Cms\Widget\Security\WidgetProjectContextResolver;

/**
 * Website template previews as signed Widget preview sessions: the same one-time token, encrypted record, signed URL
 * and anonymous response controls as a site layout preview, with the template, its version and the draft page inside
 * the encrypted record. The page announces itself as the Content "page" target, as the public page address does.
 */
final class SiteTemplatePreviewSessions implements SiteTemplatePreviewIssuer
{
    /** The Content page Target Context type (by name: this module does not load Content classes). */
    private const PAGE_TARGET_TYPE = 'page';

    public function __construct(
        private readonly WidgetPreviewSessionService $sessions,
        private readonly WidgetProjectContextResolver $project,
    ) {
    }

    public function issue(
        string $template,
        string $version,
        string $pageUuid,
        string $locale,
        string $routeName,
        array $routeParameters,
        ?int $actorId,
    ): array {
        $result = $this->sessions->mintSiteTemplate(
            $this->project->resolve()->projectName,
            $actorId,
            $template,
            $version,
            $pageUuid,
            $locale,
            self::PAGE_TARGET_TYPE,
            $routeName,
            $routeParameters,
        );

        if ($result->status !== WidgetPreviewMintResult::STATUS_SUCCESS || $result->previewUrl === null || $result->expiresAt === null) {
            throw new SiteTemplateException('TEMPLATE_PREVIEW_UNAVAILABLE', $result->message ?? 'The preview could not be started.');
        }

        return ['url' => $result->previewUrl, 'expires_at' => $result->expiresAt->format(DATE_ATOM)];
    }
}
