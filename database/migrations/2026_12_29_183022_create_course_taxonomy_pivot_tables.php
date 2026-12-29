<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_category', function (Blueprint $table) {
            $table->foreignId('course_id')
                ->constrained('courses')
                ->cascadeOnDelete();
            $table->foreignId('course_category_id')
                ->constrained('course_categories')
                ->cascadeOnDelete();

            $table->primary(['course_id', 'course_category_id']);
        });

        Schema::create('course_target_group', function (Blueprint $table) {
            $table->foreignId('course_id')
                ->constrained('courses')
                ->cascadeOnDelete();
            $table->foreignId('target_group_id')
                ->constrained('target_groups')
                ->cascadeOnDelete();

            $table->primary(['course_id', 'target_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_target_group');
        Schema::dropIfExists('course_category');
    }
};
