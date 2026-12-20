<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class DemoDerivedStock extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_derived_stocks';
    public $timestamps = false;
    protected $guarded = [];
}
