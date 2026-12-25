<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('miniapp_campaigns', function (Blueprint $table) {
            $table->string('badge', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('miniapp_campaigns', function (Blueprint $table) {
            $table->dropColumn('badge');
        });
    }
};
