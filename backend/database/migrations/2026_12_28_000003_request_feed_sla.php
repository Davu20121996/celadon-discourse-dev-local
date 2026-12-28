<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        foreach (['helpdesk_tickets','minicrm_service_requests'] as $table) {
            Schema::table($table, function(Blueprint $t) {
                $t->timestamp('sla_due_at')->nullable();
                $t->timestamp('sla_resolved_at')->nullable();
            });
        }
        Schema::table('minicrm_service_requests',fn(Blueprint $t)=>$t->timestamp('sla_checked_at')->nullable());
        Schema::table('helpdesk_replies',fn(Blueprint $t)=>$t->unsignedBigInteger('author_user_id')->nullable());
        Schema::create('minicrm_service_replies',function(Blueprint $t){
            $t->uuid('id')->primary();
            $t->unsignedBigInteger('service_request_id');
            $t->unsignedBigInteger('user_id');
            $t->uuid('request_key');
            $t->string('payload_hash',64);
            $t->string('sync_state',24);
            $t->timestamps();
            $t->unique(['service_request_id','user_id','request_key'],'minicrm_service_reply_key');
        });
    }
    public function down(): void {
        if (\Illuminate\Support\Facades\DB::table('minicrm_service_replies')->exists()) throw new \RuntimeException('Service reply history must be preserved.');
        Schema::dropIfExists('minicrm_service_replies');
        Schema::table('minicrm_service_requests',fn(Blueprint $t)=>$t->dropColumn('sla_checked_at'));
        Schema::table('helpdesk_replies',fn(Blueprint $t)=>$t->dropColumn('author_user_id'));
        foreach (['helpdesk_tickets','minicrm_service_requests'] as $table) Schema::table($table,fn(Blueprint $t)=>$t->dropColumn(['sla_due_at','sla_resolved_at']));
    }
};
