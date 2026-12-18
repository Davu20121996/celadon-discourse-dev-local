<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discourse_user_contacts', function (Blueprint $table): void {
            $table->index(['zalo_identity_id', 'forum_key', 'id'], 'contacts_identity_forum_idx');
        });
    }

    public function down(): void
    {
        Schema::table('discourse_user_contacts', function (Blueprint $table): void {
            $table->dropIndex('contacts_identity_forum_idx');
        });
    }
};
