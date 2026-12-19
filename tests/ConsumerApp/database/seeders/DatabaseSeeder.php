<?php

declare(strict_types=1);

namespace Database\Seeders;

use Aguiar\LaravelAiDemoData\Database\Seeders\DemoDataSeeder;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DemoDataSeeder::class);
    }
}
