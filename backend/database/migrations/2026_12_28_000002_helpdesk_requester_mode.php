<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Existing tickets retain their original resident requester. Only unsent,
        // unpinned tickets may use the new configured mode on the next retry.
        Schema::table('helpdesk_tickets',fn(Blueprint $t)=>$t->string('requester_mode',16)->default('resident'));
    }

    public function down(): void
    {
        Schema::table('helpdesk_tickets',fn(Blueprint $t)=>$t->dropColumn('requester_mode'));
    }
};
