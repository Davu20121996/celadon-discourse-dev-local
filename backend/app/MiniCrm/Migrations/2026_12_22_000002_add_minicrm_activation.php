<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('minicrm_settings', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->boolean('is_active')->default(false);
            $t->timestamps();
        });
        DB::table('minicrm_settings')->insert(['id' => 1, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        Schema::table('minicrm_apartments', fn (Blueprint $t) => $t->boolean('is_active')->default(false));
        Schema::table('minicrm_memberships', fn (Blueprint $t) => $t->timestamp('starts_at')->nullable());
        DB::table('minicrm_memberships')->whereNull('starts_at')->update(['starts_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('minicrm_memberships', fn (Blueprint $t) => $t->dropColumn('starts_at'));
        Schema::table('minicrm_apartments', fn (Blueprint $t) => $t->dropColumn('is_active'));
        Schema::dropIfExists('minicrm_settings');
    }
};
