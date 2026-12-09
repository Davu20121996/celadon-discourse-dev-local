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
            $table->text('avatar_url')->nullable();
        });
        Schema::table('discourse_user_contacts', function (Blueprint $table): void {
            $table->text('phone')->nullable()->change();
            $table->foreignUuid('zalo_identity_id')->nullable()->constrained('external_identities')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DB::table('discourse_user_contacts')->whereNull('phone')->delete();
        Schema::table('discourse_user_contacts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('zalo_identity_id');
            $table->text('phone')->nullable(false)->change();
        });
        Schema::table('external_identities', function (Blueprint $table): void {
            $table->dropColumn('avatar_url');
        });
    }
};
