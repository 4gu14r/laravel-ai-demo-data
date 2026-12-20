<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures\AIProject;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProjectCategory extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'ai_project_categories';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return ProjectCategoryFactory::new();
    }
}

class ProjectCategoryFactory extends Factory
{
    protected $model = ProjectCategory::class;

    public function definition(): array
    {
        return [
            'name' => fake()->word(),
        ];
    }
}
