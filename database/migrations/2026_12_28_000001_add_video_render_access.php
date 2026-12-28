<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('render_enabled')->default(false);
            $table->char('render_key_hash', 64)->nullable()->unique();
        });
        Schema::table('local_studio_projects', function (Blueprint $table) {
            // Ordinary projects have NULL here, so each user can still own many.
            $table->boolean('third_party')->nullable();
            $table->unique(['user_id', 'third_party']);
        });
    }

    public function down(): void
    {
        Schema::table('local_studio_projects', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'third_party']);
            $table->dropColumn('third_party');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['render_key_hash']);
            $table->dropColumn(['render_enabled', 'render_key_hash']);
        });
    }
};
