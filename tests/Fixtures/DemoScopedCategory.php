<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Model;

abstract class DemoAttributeScopedCategoryBase extends Model
{
    #[Scope]
    protected function featured(Builder $query): void
    {
        $query->where('featured', true);
    }
}

class DemoAttributeScopedCategory extends DemoAttributeScopedCategoryBase
{
    protected $connection = 'sqlite';
    protected $table = 'demo_categories';
    public $timestamps = false;
    protected $guarded = [];
}

trait DemoCategoryFilterScope
{
    public function scopeByName(Builder $query): Builder
    {
        return $query->where('name', 'demo');
    }
}

class DemoTraitScopedCategory extends Model
{
    use DemoCategoryFilterScope;

    protected $connection = 'sqlite';
    protected $table = 'demo_categories';
    public $timestamps = false;
    protected $guarded = [];
}

class DemoScopedCategory extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_categories';
    public $timestamps = false;
    protected $guarded = [];

    public function scopeFilter(Builder $query): Builder
    {
        return $query->where('name', 'like', '%demo%');
    }

    #[Scope]
    protected function featured(Builder $query): void
    {
        $query->where('featured', true);
    }
}
