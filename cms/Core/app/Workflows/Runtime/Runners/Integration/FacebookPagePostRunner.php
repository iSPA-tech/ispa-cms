<?php

declare(strict_types=1);

namespace Cms\Core\Workflows\Runtime\Runners\Integration;

use Cms\Core\Models\Workflows\WorkflowPublishReceipt;
use Cms\Core\Services\Execution\EffectLedger;
use Cms\Core\Services\Workflow\Credentials\WorkflowCredentialStore;
use Cms\Core\Workflows\Runtime\Contracts\KeepsPublishReceipt;
use Cms\Core\Workflows\Runtime\StepRunResult;
use Cms\Core\Workflows\Runtime\WorkflowContext;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * `facebook_page_post`: publish a text, link or photo post to a Facebook Page (Graph API). Approval is required by
 * the node definition. Idempotent by `receipt_key`: a key already posted returns the first post and posts nothing. The
 * receipt is held before the call, so a second run stops while the first one is posting, and also when the first one
 * ended without a clear answer (timeout, server error): the post may be on the page, and a person decides. A clear
 * refusal releases the key. Without a `receipt_key` every run posts.
 *
 * Config: `credential` ($bind:<facebook_page>), `kind` (text|link|photo), `message` (template), `link` (https URL,
 * kind link), `media` (https photo URL, kind photo), `receipt_key` (template, recommended), `storeAs`.
 * Result: {posted, reused, post_id, url}; a step stopped by a held receipt fails with {posted: false, receipt_id}.
 *
 * @package Cms\Core\Workflows\Runtime\Runners\Integration
 * @since   2026-11-24
 */
class FacebookPagePostRunner extends IntegrationRunner implements KeepsPublishReceipt
{
    public function keepsReceipt(array $config): bool
    {
        return trim((string) ($config['receipt_key'] ?? '')) !== '';
    }

    public function interruptedReceipt(int $instanceId, \DateTimeInterface $since): ?array
    {
        $receipt = WorkflowPublishReceipt::query()->where('instance_id', $instanceId)->where('updated_at', '>=', $since)->latest('id')->first();

        return $receipt === null ? null : [
            'state' => $receipt->isPosted() ? EffectLedger::SENT : EffectLedger::UNKNOWN,
            'reference' => $receipt->isPosted() ? $receipt->external_id : null,
            'receipt_id' => (int) $receipt->id,
        ];
    }

    protected function type(): string
    {
        return 'facebook_page_post';
    }

    protected function execute(array $config, WorkflowContext $context): StepRunResult
    {
        $page = $this->bind($config['credential'] ?? null, 'facebook_page');
        $kind = (string) ($config['kind'] ?? 'text');
        $message = $this->renderText($config['message'] ?? '', $context);
        $link = $this->renderText($config['link'] ?? '', $context);
        $media = $this->renderText($config['media'] ?? '', $context);
        $receiptKey = mb_substr($this->renderText($config['receipt_key'] ?? '', $context), 0, 191);

        if (!in_array($kind, ['text', 'link', 'photo'], true)) {
            throw new IntegrationFailure('kind must be text, link or photo.');
        }

        if ($receiptKey !== '') {
            $receipt = WorkflowPublishReceipt::query()->where('receipt_key', $receiptKey)->first();
            if ($receipt !== null) {
                return $this->fromReceipt($receipt, $config, $context);
            }
        }

        $pageId = (string) ($page['page_id'] ?? '');
        $base = IntegrationHosts::FACEBOOK . '/' . IntegrationHosts::facebookVersion() . '/' . rawurlencode($pageId);
        $params = ['access_token' => (string) ($page['access_token'] ?? '')];

        if ($kind === 'photo') {
            if (!preg_match('#^https://#i', $media)) {
                throw new IntegrationFailure('a photo post needs media as an https URL.');
            }
            $endpoint = $base . '/photos';
            $params += ['url' => $media, 'caption' => $message];
        } else {
            if ($message === '' && $link === '') {
                throw new IntegrationFailure('nothing to post: message is empty.');
            }
            if ($kind === 'link' && !preg_match('#^https?://#i', $link)) {
                throw new IntegrationFailure('a link post needs link as an http(s) URL.');
            }
            $endpoint = $base . '/feed';
            $params += ['message' => $message] + ($kind === 'link' ? ['link' => $link] : []);
        }

        $receipt = null;
        if ($receiptKey !== '') {
            $receipt = WorkflowPublishReceipt::query()->createOrFirst(['receipt_key' => $receiptKey], [
                'integration' => 'facebook_page',
                'credential_name' => WorkflowCredentialStore::bindingName($config['credential'] ?? null),
                'instance_id' => is_numeric($context->getVarPath('__runtime.instance_id')) ? (int) $context->getVarPath('__runtime.instance_id') : null,
                'state' => WorkflowPublishReceipt::PROCESSING,
            ]);
            if (!$receipt->wasRecentlyCreated) {
                return $this->fromReceipt($receipt, $config, $context);
            }
        }

        try {
            $response = $this->http()->asForm()->post($endpoint, $params);
        } catch (Throwable $e) {
            return $this->unanswered($receipt, mb_substr($e->getMessage(), 0, 300));
        }

        try {
            $this->ensureOk($response, 'Facebook post');
        } catch (IntegrationFailure $e) {
            if (!$this->clearlyRefused($response)) {
                return $this->unanswered($receipt, $e->getMessage());
            }
            $receipt?->delete();
            throw $e;
        }

        $postId = (string) ($response->json('post_id') ?? $response->json('id') ?? '');
        $url = $postId !== '' ? 'https://www.facebook.com/' . rawurlencode($postId) : null;
        $receipt?->update(['state' => WorkflowPublishReceipt::POSTED, 'external_id' => $postId, 'external_url' => $url]);

        $result = ['posted' => true, 'reused' => false, 'post_id' => $postId, 'url' => $url];
        $this->store($config, $context, $result);

        return StepRunResult::success($result, [[
            'action' => 'facebook_page_post',
            'kind' => $kind,
            'message_length' => mb_strlen($message),
        ]]);
    }

    /** The answer for a key that already has a receipt: the first post, or a stop while its outcome is not known. */
    private function fromReceipt(WorkflowPublishReceipt $receipt, array $config, WorkflowContext $context): StepRunResult
    {
        if ($receipt->isPosted()) {
            $result = ['posted' => true, 'reused' => true, 'post_id' => $receipt->external_id, 'url' => $receipt->external_url];
            $this->store($config, $context, $result);

            return StepRunResult::success($result, [['action' => 'facebook_page_post', 'reused' => true]]);
        }

        return $this->held($receipt, $receipt->state === WorkflowPublishReceipt::PROCESSING
            ? 'nothing was posted: another run is posting with the same receipt key, or stopped while posting.'
            : 'nothing was posted: an earlier run with the same receipt key got no clear answer, so its post may already be on the page. Check the page, then allow posting again.');
    }

    /** Facebook may have taken the post: keep the key held, so only a person can send it again. */
    private function unanswered(?WorkflowPublishReceipt $receipt, string $detail): StepRunResult
    {
        $receipt?->update(['state' => WorkflowPublishReceipt::UNCERTAIN]);

        return $this->held($receipt, 'Facebook gave no clear answer, so the post may already be on the page. Check the page before posting again. ' . $detail);
    }

    private function held(?WorkflowPublishReceipt $receipt, string $message): StepRunResult
    {
        $result = StepRunResult::failed($this->type() . ': ' . $message);
        $result->resultData = ['posted' => false] + ($receipt === null ? [] : ['receipt_id' => $receipt->id]);

        return $result;
    }

    /** A 4xx answer means nothing was posted, except a request timeout and Graph's own temporary errors (codes 1, 2). */
    private function clearlyRefused(Response $response): bool
    {
        return $response->clientError()
            && $response->status() !== 408
            && $response->json('error.is_transient') !== true
            && !in_array((int) $response->json('error.code'), [1, 2], true);
    }
}
