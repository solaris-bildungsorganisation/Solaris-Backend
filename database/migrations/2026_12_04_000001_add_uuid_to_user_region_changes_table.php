<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_region_changes', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->after('id');
        });

        DB::table('user_region_changes')->whereNull('uuid')->orderBy('id')->each(function (object $change): void {
            DB::table('user_region_changes')->where('id', $change->id)->update(['uuid' => (string) Str::uuid()]);
        });

        Schema::table('user_region_changes', function (Blueprint $table) {
            $table->unique('uuid');
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('user_region_changes', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'status']);
            $table->dropUnique(['uuid']);
            $table->dropColumn('uuid');
        });
    }
};
