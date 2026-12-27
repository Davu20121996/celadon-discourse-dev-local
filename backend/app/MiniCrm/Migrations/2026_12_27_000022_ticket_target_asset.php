<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('helpdesk_tickets',function(Blueprint $t){
            $t->string('asset_kind',32)->nullable();
            $t->unsignedBigInteger('asset_local_id')->nullable();
            $t->string('asset_code',128)->nullable();
            $t->unsignedBigInteger('glpi_target_asset_id')->nullable();
            $t->timestamp('glpi_target_linked_at')->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('helpdesk_tickets',fn(Blueprint $t)=>$t->dropColumn(['asset_kind','asset_local_id','asset_code','glpi_target_asset_id','glpi_target_linked_at']));
    }
};
