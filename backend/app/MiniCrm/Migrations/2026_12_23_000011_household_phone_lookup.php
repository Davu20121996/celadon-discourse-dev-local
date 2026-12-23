<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_household_members', function (Blueprint $t) {
            $t->string('phone_lookup_hash', 64)->nullable();
            $t->index(['apartment_id', 'phone_lookup_hash'], 'minicrm_household_phone_idx');
        });
    }

    public function down(): void
    {
        Schema::table('minicrm_household_members', function (Blueprint $t) {
            $t->dropIndex('minicrm_household_phone_idx');
            $t->dropColumn('phone_lookup_hash');
        });
    }
};
