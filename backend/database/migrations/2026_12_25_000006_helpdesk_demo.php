<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_settings', fn (Blueprint $t)=>$t->boolean('helpdesk_demo_enabled')->default(false));
        Schema::table('helpdesk_tickets', fn (Blueprint $t)=>$t->unsignedTinyInteger('demo_status')->nullable());
        Schema::table('helpdesk_replies', fn (Blueprint $t)=>$t->string('author_role',16)->default('resident'));
    }
    public function down(): void
    {
        if (DB::table('helpdesk_tickets')->where('sync_state','demo')->exists()) throw new RuntimeException('Cannot roll back with demo tickets present.');
        Schema::table('helpdesk_replies', fn(Blueprint $t)=>$t->dropColumn('author_role'));
        Schema::table('helpdesk_tickets', fn(Blueprint $t)=>$t->dropColumn('demo_status'));
        Schema::table('minicrm_settings', fn(Blueprint $t)=>$t->dropColumn('helpdesk_demo_enabled'));
    }
};
