<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->boolean('render_voices')->default(false));
        foreach (['voice_jobs', 'voice_profiles'] as $name) {
            Schema::table($name, function (Blueprint $t) {
                $t->uuid('api_request')->nullable();
                $t->unique(['user_id', 'api_request']);
            });
        }
    }

    public function down(): void
    {
        foreach (['voice_jobs', 'voice_profiles'] as $name) {
            Schema::table($name, function (Blueprint $t) {
                $t->dropUnique(['user_id', 'api_request']);
                $t->dropColumn('api_request');
            });
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('render_voices'));
    }
};
