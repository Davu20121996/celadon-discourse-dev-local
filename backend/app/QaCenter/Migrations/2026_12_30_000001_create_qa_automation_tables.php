<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('qa_automation_runs', function (Blueprint $t) {
            $t->id();
            $t->string('build', 120);
            $t->string('created_by', 255);
            $t->timestamps();
        });
        Schema::create('qa_automation_checks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('qa_automation_runs')->cascadeOnDelete();
            $t->string('check_key', 60);
            $t->text('definition');
            $t->string('status', 16)->default('untested');
            $t->string('detail', 255)->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->timestamps();
            $t->unique(['run_id', 'check_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qa_automation_checks');
        Schema::dropIfExists('qa_automation_runs');
    }
};
