<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('external_identities', function (Blueprint $table): void {
            $table->timestamp('miniapp_phone_shared_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('external_identities', function (Blueprint $table): void {
            $table->dropColumn('miniapp_phone_shared_at');
        });
    }
};
