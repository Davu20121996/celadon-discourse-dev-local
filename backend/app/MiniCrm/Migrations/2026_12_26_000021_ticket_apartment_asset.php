<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach(['helpdesk_tickets','minicrm_service_requests'] as $table)Schema::table($table,function(Blueprint $t){
            $t->unsignedBigInteger('glpi_apartment_asset_id')->nullable();
            $t->timestamp('glpi_apartment_linked_at')->nullable();
        });
    }
    public function down(): void
    {
        foreach(['helpdesk_tickets','minicrm_service_requests'] as $table)Schema::table($table,fn(Blueprint $t)=>$t->dropColumn(['glpi_apartment_asset_id','glpi_apartment_linked_at']));
    }
};
