<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_household_members', function (Blueprint $t) {
            $t->foreignId('linked_membership_id')->nullable()->constrained('minicrm_memberships')->restrictOnDelete();
        });
        Schema::table('minicrm_invitations', function (Blueprint $t) {
            $t->foreignId('household_member_id')->nullable()->constrained('minicrm_household_members')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('minicrm_household_members')->whereNotNull('linked_membership_id')->exists() || DB::table('minicrm_invitations')->whereNotNull('household_member_id')->exists()) {
            throw new \RuntimeException('Household linking records must be preserved.');
        }
        Schema::table('minicrm_invitations', fn (Blueprint $t) => $t->dropConstrainedForeignId('household_member_id'));
        Schema::table('minicrm_household_members', fn (Blueprint $t) => $t->dropConstrainedForeignId('linked_membership_id'));
    }
};
