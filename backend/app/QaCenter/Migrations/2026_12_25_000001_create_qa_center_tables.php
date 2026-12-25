<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('qa_runs', function (Blueprint $t) {
            $t->id();
            $t->string('name', 160);
            $t->string('miniapp_build', 120);
            $t->string('backend_build', 120);
            $t->string('device', 120);
            $t->string('tester', 120);
            $t->string('created_by', 255);
            $t->text('fixture_notes')->nullable();
            $t->timestamps();
        });
        // Snapshot the exact instructions in each run. Later catalog edits do not change history.
        Schema::create('qa_run_cases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('qa_runs')->cascadeOnDelete();
            $t->string('case_key', 40);
            $t->string('module', 120);
            $t->text('definition');
            $t->string('status', 16)->default('untested');
            $t->unsignedInteger('revision')->default(0);
            $t->timestamps();
            $t->unique(['run_id', 'case_key']);
            $t->index(['run_id', 'status']);
        });
        Schema::create('qa_results', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_case_id')->constrained('qa_run_cases')->cascadeOnDelete();
            $t->unsignedInteger('attempt');
            $t->string('status', 16);
            $t->string('recorded_by', 255);
            $t->string('tester', 120);
            $t->string('device', 120);
            $t->text('observation');
            $t->boolean('actual_ui')->default(false);
            $t->boolean('steps_completed')->default(false);
            $t->text('checked_steps')->nullable();
            $t->string('ticket_ref', 150)->nullable();
            $t->timestamps();
            $t->unique(['run_case_id', 'attempt']);
        });
        Schema::create('qa_evidences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('result_id')->constrained('qa_results')->cascadeOnDelete();
            $t->string('mime', 40);
            // Small screenshots only; no public storage, isolated DB records.
            $t->longText('image_base64');
            $t->timestamps();
        });
        Schema::create('qa_fixtures', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('qa_runs')->cascadeOnDelete();
            $t->unsignedBigInteger('apartment_id');
            $t->string('code',64)->unique();
            $t->timestamps();
            $t->unique('apartment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qa_fixtures');
        Schema::dropIfExists('qa_evidences');
        Schema::dropIfExists('qa_results');
        Schema::dropIfExists('qa_run_cases');
        Schema::dropIfExists('qa_runs');
    }
};
