<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->uuid('bridge_subject')->nullable()->unique();
            $table->timestamp('forum_access_granted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['bridge_subject']);
            $table->dropColumn(['bridge_subject', 'forum_access_granted_at']);
        });
    }
};