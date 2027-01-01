<?php

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\V2\Admin;

use App\Models\User;
use App\Support\Updates\UpdateRun;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Http\Controllers\AdminController;
use Cms\Core\Services\CoreUpgrade\CoreRunnerLauncher;
use Cms\Core\Services\Updates\SiteUpdateRecovery;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The update of this site at work, and a Webmaster's answer to one that stopped halfway (the site is closed then, and
 * these two routes still answer). Command line equivalent: `cms:update-recover`.
 *
 * The answer is only stored here; the process that may write the files acts on it. The route middleware
 * `admin.webmaster` refuses other admins.
 */
final class SiteUpdateController extends AdminController
{
    public function show(SiteUpdateRecovery $recovery): mixed
    {
        return ires()->data($recovery->state());
    }

    /**
     * Body `{ decision: "retry" }` or `{ decision: "reopen", confirm: true }`. Answers 202 with the state; 422
     * SITE_UPDATE_CONFIRMATION_REQUIRED; 409 SITE_UPDATE_NOT_HELD when no update waits for an answer (any more).
     */
    public function decide(Request $request, SiteUpdateRecovery $recovery): mixed
    {
        $data = $request->validate(['decision' => ['required', 'string', Rule::in([UpdateRun::RETRY, UpdateRun::REOPEN])]]);
        // Going back leaves what the new version's migrations did to the database, under code that may not know it.
        if ($data['decision'] === UpdateRun::REOPEN && $request->input('confirm') !== true) {
            return ires()->error()->code(422)->errorCode('SITE_UPDATE_CONFIRMATION_REQUIRED')
                ->message('Confirm to open the site with the version before.');
        }
        $held = $recovery->state();
        if ($held['state'] !== SiteUpdateRecovery::HELD || ! UpdateRun::decide($data['decision'])) {
            return ires()->conflict('No update of this site waits for an answer.')->errorCode('SITE_UPDATE_NOT_HELD');
        }

        $user = $request->user();
        try {
            event(new AuditLogEvent('site_update.decided', ['decision' => $data['decision']] + array_intersect_key($held, array_flip(['kind', 'name', 'from', 'to', 'code', 'migration'])), 'site_update', 0, null, null, $user instanceof User ? (int) $user->id : null));
        } catch (Throwable $e) {
            report($e);
        }
        try {
            app(CoreRunnerLauncher::class)->startRecovery();
        } catch (Throwable $e) {
            // The answer is kept either way: the scheduler or the upgrade runner acts on it within a minute.
            report($e);
        }

        return ires()->accepted($recovery->state(), 'The answer is stored and carried out now.');
    }
}
