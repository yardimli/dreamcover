<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_profiles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('sample');
            $t->text('transcript');
            $t->timestamp('consented_at');
            $t->timestamps();
        });
        Schema::create('voice_jobs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->string('mode', 12);
            $t->json('payload');
            $t->json('files');
            $t->string('status', 16)->default('queued')->index();
            $t->char('claim', 64)->nullable();
            $t->string('result')->nullable();
            $t->string('error')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_jobs');
        Schema::dropIfExists('voice_profiles');
    }
};
