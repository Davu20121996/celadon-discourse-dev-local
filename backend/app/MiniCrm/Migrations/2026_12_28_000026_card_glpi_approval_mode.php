<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_service_requests',fn(Blueprint $t)=>$t->string('glpi_approval_mode',24)->nullable());
    }
    public function down(): void
    {
        Schema::table('minicrm_service_requests',fn(Blueprint $t)=>$t->dropColumn('glpi_approval_mode'));
    }
};
