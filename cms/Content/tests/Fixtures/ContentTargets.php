<?php

declare(strict_types=1);

namespace Cms\Content\Tests\Fixtures\ContentTargets;

use Illuminate\Database\Eloquent\Model;

/**
 * Stand-ins for the records another module attaches content to (a place, an item of a place).
 *
 * Content stores the class of the record a content belongs to and knows nothing else about it. These two classes let
 * a Content test attach records to a target without the module that owns the real ones. The test creates the table
 * `content_test_targets` (id, name, uid).
 */
class Place extends Model
{
    public $timestamps = false;

    protected $table = 'content_test_targets';

    protected $guarded = [];
}

class Item extends Model
{
    public $timestamps = false;

    protected $table = 'content_test_targets';

    protected $guarded = [];
}
