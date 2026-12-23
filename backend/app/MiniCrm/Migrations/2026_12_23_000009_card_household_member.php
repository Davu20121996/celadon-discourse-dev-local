<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_cards', function (Blueprint $t) {
            $t->unsignedBigInteger('membership_id')->nullable()->change();
            $t->foreignId('household_member_id')->nullable()->constrained('minicrm_household_members')->restrictOnDelete();
        });
    }
    public function down(): void
    {
        if (DB::table('minicrm_cards')->whereNotNull('household_member_id')->exists()) throw new \RuntimeException('Household cards must be preserved.');
        Schema::table('minicrm_cards', fn (Blueprint $t) => $t->dropConstrainedForeignId('household_member_id'));
        Schema::table('minicrm_cards', fn (Blueprint $t) => $t->unsignedBigInteger('membership_id')->change());
    }
};
