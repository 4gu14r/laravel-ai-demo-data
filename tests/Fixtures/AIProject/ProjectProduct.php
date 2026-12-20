<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures\AIProject;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectProduct extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'ai_project_products';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return ProjectProductFactory::new();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProjectCategory::class, 'category_id');
    }
}

class ProjectProductFactory extends Factory
{
    protected $model = ProjectProduct::class;

    public function definition(): array
    {
        return [
            'name' => fake()->words(2, true),
            'email' => fake()->safeEmail(),
            'password' => 'secret',
            'sale_price' => fake()->randomFloat(2, 2, 100),
        ];
    }
}
