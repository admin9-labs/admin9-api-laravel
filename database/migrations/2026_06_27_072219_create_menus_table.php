<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('menus', function (Blueprint $table): void {
            $table->id();
            $table->string('seed_key', 100)->nullable()->unique();
            $table->foreignId('parent_id')->nullable()->constrained('menus')->nullOnDelete();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('path')->nullable();
            $table->string('component')->nullable();
            $table->string('icon')->nullable();
            $table->string('type', 20)->default('page')->index();
            $table->unsignedInteger('sort')->default(0)->index();
            $table->boolean('is_visible')->default(true)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->index(['is_active', 'is_visible', 'sort', 'id'], 'menus_active_visible_sort_id_idx');
            $table->index(['parent_id', 'sort', 'id'], 'menus_parent_sort_id_idx');
        });

        Schema::create('menu_seed_tombstones', function (Blueprint $table): void {
            $table->string('seed_key', 100)->primary();
            $table->timestamp('deleted_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('menu_seed_tombstones');
        Schema::dropIfExists('menus');
    }
};
