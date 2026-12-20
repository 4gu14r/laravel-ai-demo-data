<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;

class DemoCustomMethodProduct extends Model
{
    protected $connection = 'sqlite';
    protected $table = 'demo_products';
    public $timestamps = false;
    protected $guarded = [];

    public static function firstOrCreate(array $attributes = [], array $values = []): static
    {
        return new static(array_merge($attributes, $values));
    }
}
