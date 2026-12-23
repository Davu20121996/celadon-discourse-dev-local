<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['memberships', 'household_members'] as $table) {
            Schema::table('minicrm_'.$table, fn (Blueprint $t) => $t->unsignedBigInteger('added_by')->nullable());
        }
        Schema::table('minicrm_invitations', function (Blueprint $t) {
            $t->unsignedBigInteger('target_user_id')->nullable()->index();
            $t->string('relationship', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('minicrm_invitations', function (Blueprint $t) {
            $t->dropIndex(['target_user_id']);
            $t->dropColumn(['target_user_id', 'relationship']);
        });
        foreach (['memberships', 'household_members'] as $table) {
            Schema::table('minicrm_'.$table, fn (Blueprint $t) => $t->dropColumn('added_by'));
        }
    }
};
