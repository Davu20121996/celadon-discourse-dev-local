<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_apartments',function(Blueprint $t){
            $t->boolean('bedrooms_defaulted')->default(false);
            $t->timestamp('archived_at')->nullable()->index();
        });
        Schema::table('minicrm_ticket_trash',fn(Blueprint $t)=>$t->boolean('glpi_trashed')->default(false));
        DB::table('minicrm_ticket_trash')->whereNotNull('glpi_id')->update(['glpi_trashed'=>true]);
    }
    public function down(): void
    {
        Schema::table('minicrm_ticket_trash',fn(Blueprint $t)=>$t->dropColumn('glpi_trashed'));
        Schema::table('minicrm_apartments',fn(Blueprint $t)=>$t->dropColumn(['bedrooms_defaulted','archived_at']));
    }
};
