<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_service_requests', function (Blueprint $table) {
            $table->timestamp('resident_closed_at')->nullable();
            $table->unsignedBigInteger('resident_closed_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('minicrm_service_requests', fn (Blueprint $table) => $table->dropColumn(['resident_closed_at','resident_closed_by']));
    }
};
