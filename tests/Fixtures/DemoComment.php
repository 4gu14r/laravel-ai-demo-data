<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class DemoComment extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_comments';
    public $timestamps = false;
    protected $guarded = [];

    public function commentable(): MorphTo
    {
        return $this->morphTo();
    }
}
