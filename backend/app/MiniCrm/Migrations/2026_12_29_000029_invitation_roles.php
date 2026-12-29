<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['minicrm_household_members','minicrm_invitations'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('invited_role', 32)->default('resident');
                $t->timestamp('invited_valid_until')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['minicrm_household_members','minicrm_invitations'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['invited_role','invited_valid_until']));
        }
    }
};
