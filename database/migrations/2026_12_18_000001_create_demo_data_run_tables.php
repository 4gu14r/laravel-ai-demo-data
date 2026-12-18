<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_data_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('profile_name')->default('demo-data');
            $table->string('provider', 32);
            $table->string('environment', 32);
            $table->string('status', 32)->default('generating');
            $table->json('metadata')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cleaned_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('demo_data_run_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('demo_data_runs')->cascadeOnDelete();
            $table->string('model_class');
            $table->string('model_id', 191);
            $table->timestamps();

            $table->unique(['run_id', 'model_class', 'model_id'], 'demo_data_run_items_unique');
            $table->index(['model_class', 'model_id'], 'demo_data_run_items_model_lookup');
        });

        Schema::create('demo_data_run_relations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('demo_data_runs')->cascadeOnDelete();
            $table->string('owner_model');
            $table->string('owner_id', 191);
            $table->string('relation_name');
            $table->string('related_model');
            $table->string('related_id', 191);
            $table->timestamps();

            $table->index(['run_id', 'owner_model', 'owner_id'], 'demo_data_run_relations_owner_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_data_run_relations');
        Schema::dropIfExists('demo_data_run_items');
        Schema::dropIfExists('demo_data_runs');
    }
};
