<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_identities', function (Blueprint $table): void {
            $table->timestamp('forum_profile_synced_at')->nullable();
        });

        // Preserve profiles previously synced by the Mini App's consent action.
        DB::table('external_identities')->whereIn('id', DB::table('discourse_user_contacts')
            ->whereNotNull('zalo_identity_id')->select('zalo_identity_id'))
            ->update(['forum_profile_synced_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('external_identities', function (Blueprint $table): void {
            $table->dropColumn('forum_profile_synced_at');
        });
    }
};
