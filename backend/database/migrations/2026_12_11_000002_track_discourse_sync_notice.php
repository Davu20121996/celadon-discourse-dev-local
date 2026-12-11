<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_account_links', fn (Blueprint $table) => $table->timestamp('profile_notice_sent_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('service_account_links', fn (Blueprint $table) => $table->dropColumn('profile_notice_sent_at'));
    }
};
