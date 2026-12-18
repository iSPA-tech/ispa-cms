<?php

namespace App\View\Components;

use App\Services\Comments\RatingService;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\View\Component;

/**
 * Reader score star control for a comment target (plan 2026-11-09 section 9.2).
 *
 * Renders the active project's `components/reader-score` view with the public aggregate and the visitor's own vote.
 * A project without that view renders nothing.
 */
class ReaderScore extends Component
{
    public function __construct(
        protected RatingService $ratings,
        public Model $target,
        public string $type = '',
    ) {
    }

    public function render(): View|Closure|string
    {
        $view = config('ispa-cms.folder') . 'components.reader-score';
        if (!view()->exists($view)) {
            return '';
        }

        $request = request();
        $user = auth()->user();
        $yourVote = null;
        // Without a session user or a voter cookie the visitor cannot have voted; skip making a throwaway voter id.
        if ($user !== null || $request->cookie(RatingService::COOKIE_NAME) !== null) {
            $yourVote = $this->ratings->existingReaderVote($this->target, $this->ratings->voterKey($request, $user));
        }

        return view($view, [
            'aggregate' => $this->ratings->aggregate($this->target),
            'yourVote' => $yourVote,
            'targetType' => $this->type !== '' ? $this->type : $this->target->getMorphClass(),
            'targetId' => (int) $this->target->getKey(),
            'minVotes' => (int) config('content.rating.min_public_votes', 3),
        ]);
    }
}
