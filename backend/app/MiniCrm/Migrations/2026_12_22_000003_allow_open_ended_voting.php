<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('minicrm_voting_sessions', fn (Blueprint $t) => $t->timestamp('closes_at')->nullable()->change());
    }

    public function down(): void
    {
        DB::table('minicrm_voting_sessions')->whereNull('closes_at')->update(['closes_at' => now()]);
        Schema::table('minicrm_voting_sessions', fn (Blueprint $t) => $t->timestamp('closes_at')->nullable(false)->change());
    }
};
