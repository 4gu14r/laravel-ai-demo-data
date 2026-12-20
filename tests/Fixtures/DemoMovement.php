<?php

declare(strict_types=1);

namespace Aguiar\LaravelAiDemoData\Tests\Fixtures;

use Aguiar\LaravelAiDemoData\Contracts\ProvidesDemoDataFieldConstraints;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

enum DemoMovementType: string
{
    case PURCHASE = 'PURCHASE';
    case SALE = 'SALE';
    case RETURN = 'RETURN';
    case TRANSFER = 'TRANSFER';
    case ADJUSTMENT = 'ADJUSTMENT';
    case HISTORICAL = 'HISTORICAL';

    public static function selectableValues(): array
    {
        return [
            self::PURCHASE->value,
            self::SALE->value,
            self::ADJUSTMENT->value,
        ];
    }
}

class DemoMovement extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_movements';
    public $timestamps = false;
    protected $guarded = [];

    protected $casts = ['type' => DemoMovementType::class];

    protected static function newFactory(): Factory
    {
        return DemoMovementFactory::new();
    }
}

class DemoMovementFactory extends Factory implements ProvidesDemoDataFieldConstraints
{
    protected $model = DemoMovement::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->bothify('MOV-####'),
            'type' => DemoMovementType::PURCHASE->value,
            'subtotal' => 0,
        ];
    }

    public function demoDataFieldConstraints(): array
    {
        return [
            'type' => [
                'allowed_values' => [
                    DemoMovementType::PURCHASE->value,
                    DemoMovementType::SALE->value,
                    DemoMovementType::ADJUSTMENT->value,
                ],
            ],
            'subtotal' => ['generated' => false],
        ];
    }
}

class DemoConstrainedMovement extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_constrained_movements';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoConstrainedMovementFactory::new();
    }
}

class DemoConstrainedMovementFactory extends Factory
{
    protected $model = DemoConstrainedMovement::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->bothify('MOV-####'),
            'type' => 'PURCHASE',
        ];
    }
}

class DemoSelectableMovement extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_selectable_movements';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoSelectableMovementFactory::new();
    }
}

class DemoSelectableMovementFactory extends Factory
{
    protected $model = DemoSelectableMovement::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->bothify('MOV-####'),
            'type' => fake()->randomElement(DemoMovementType::selectableValues()),
        ];
    }
}

enum DemoCaseMovementType: string
{
    case PURCHASE = 'PURCHASE';
    case SALE = 'SALE';
}

class DemoCaseMovement extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_case_movements';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoCaseMovementFactory::new();
    }
}

class DemoCaseMovementFactory extends Factory
{
    protected $model = DemoCaseMovement::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->bothify('MOV-####'),
            'type' => fake()->randomElement(DemoCaseMovementType::cases()),
        ];
    }
}

enum DemoTransitionItemDirectionEnum: string
{
    case IN = 'IN';
    case OUT = 'OUT';
}

class DemoTransitionItem extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_transition_items';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoTransitionItemFactory::new();
    }
}

class DemoTransitionItemFactory extends Factory
{
    protected $model = DemoTransitionItem::class;

    public function definition(): array
    {
        return [
            'reference' => fake()->bothify('MOV-####'),
            'direction' => 'IN',
        ];
    }
}

class DemoLimitedLabel extends Model
{
    use HasFactory;

    protected $connection = 'sqlite';
    protected $table = 'demo_limited_labels';
    public $timestamps = false;
    protected $guarded = [];

    protected static function newFactory(): Factory
    {
        return DemoLimitedLabelFactory::new();
    }
}

class DemoLimitedLabelFactory extends Factory
{
    protected $model = DemoLimitedLabel::class;

    public function definition(): array
    {
        return [
            'label' => 'A',
        ];
    }
}

