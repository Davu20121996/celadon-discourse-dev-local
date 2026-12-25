<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('helpdesk_categories', function (Blueprint $table) {
            $table->unsignedBigInteger('glpi_id')->nullable()->change();
            $table->boolean('is_local')->default(false);
        });
        Schema::table('helpdesk_tickets', fn (Blueprint $table) => $table->string('category_label',200)->nullable());
    }

    public function down(): void
    {
        // A rollback must not silently delete locally created categories.
        if (DB::table('helpdesk_categories')->whereNull('glpi_id')->orWhere('is_local',true)->exists()) {
            throw new RuntimeException('Cannot roll back while local Helpdesk categories exist.');
        }
        Schema::table('helpdesk_tickets', fn (Blueprint $table) => $table->dropColumn('category_label'));
        Schema::table('helpdesk_categories', function (Blueprint $table) {
            $table->unsignedBigInteger('glpi_id')->nullable(false)->change();
            $table->dropColumn('is_local');
        });
    }
};
