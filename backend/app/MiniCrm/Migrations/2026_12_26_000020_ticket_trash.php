<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('helpdesk_tickets',fn(Blueprint $t)=>$t->timestamp('deleted_at')->nullable()->index());
        Schema::create('minicrm_ticket_trash',function(Blueprint $t){
            $t->string('reference',120)->primary();
            $t->unsignedBigInteger('glpi_id')->nullable();
            $t->string('actor',100);
            $t->timestamp('deleted_at');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('minicrm_ticket_trash');
        Schema::table('helpdesk_tickets',fn(Blueprint $t)=>$t->dropColumn('deleted_at'));
    }
};
