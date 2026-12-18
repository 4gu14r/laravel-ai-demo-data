<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DemoDataRunRelation extends Model
{
    protected $table = 'demo_data_run_relations';

    protected $guarded = ['id'];

    public function run(): BelongsTo
    {
        return $this->belongsTo(DemoDataRun::class, 'run_id');
    }
}
