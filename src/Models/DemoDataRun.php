<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DemoDataRun extends Model
{
    protected $table = 'demo_data_runs';

    protected $guarded = ['id'];

    protected $casts = [
        'metadata' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'cleaned_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(DemoDataRunItem::class, 'run_id');
    }

    public function relations(): HasMany
    {
        return $this->hasMany(DemoDataRunRelation::class, 'run_id');
    }
}
