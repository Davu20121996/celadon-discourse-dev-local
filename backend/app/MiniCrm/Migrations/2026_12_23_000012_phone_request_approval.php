<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_invitations', function (Blueprint $t) {
            $t->boolean('requires_owner_approval')->default(false);
        });
    }

    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('minicrm_invitations')->where('requires_owner_approval',true)->exists()) {
            throw new \RuntimeException('Phone approval history must be preserved.');
        }
        Schema::table('minicrm_invitations', fn (Blueprint $t) => $t->dropColumn('requires_owner_approval'));
    }
};
