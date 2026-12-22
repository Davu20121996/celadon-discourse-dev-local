<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_voting_sessions', function (Blueprint $t) {
            $t->string('type', 24)->nullable(); // Existing information-only sessions stay intact.
            $t->string('vote_unit', 16)->default('user');
            $t->timestamp('published_at')->nullable();
            $t->unsignedInteger('eligible_at_close')->nullable();
        });
        Schema::create('minicrm_voting_options', function (Blueprint $t) {
            $t->id();
            $t->foreignId('session_id')->constrained('minicrm_voting_sessions')->cascadeOnDelete();
            $t->string('label', 200);
            $t->text('description')->nullable();
            $t->unsignedInteger('position');
        });
        // Participation and anonymous choices are intentionally separate.
        Schema::create('minicrm_voting_participations', function (Blueprint $t) {
            $t->foreignId('session_id')->constrained('minicrm_voting_sessions')->restrictOnDelete();
            $t->unsignedBigInteger('voter_id'); // User or apartment ID according to vote_unit.
            $t->primary(['session_id', 'voter_id']);
        });
        Schema::create('minicrm_voting_ballots', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('session_id')->constrained('minicrm_voting_sessions')->restrictOnDelete();
            $t->foreignId('option_id')->constrained('minicrm_voting_options')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Do not silently destroy submitted ballots during a rollback.
        if (\Illuminate\Support\Facades\DB::table('minicrm_voting_ballots')->exists()) {
            throw new \RuntimeException('Cannot roll back voting migration with submitted ballots.');
        }
        Schema::dropIfExists('minicrm_voting_ballots');
        Schema::dropIfExists('minicrm_voting_participations');
        Schema::dropIfExists('minicrm_voting_options');
        Schema::table('minicrm_voting_sessions', fn (Blueprint $t) => $t->dropColumn(['type', 'vote_unit', 'published_at', 'eligible_at_close']));
    }
};
