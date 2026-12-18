<?php

/*
 * Core defaults read under the `content` key. The Content module merges its own `content` config over this file and
 * keeps these keys, which it does not define.
 */
return [
    'rating' => [
        // Reader stars on a comment target show their average and count from this many ratings up.
        'min_public_votes' => (int) env('CONTENT_RATING_MIN_PUBLIC_VOTES', 3),
    ],
];
