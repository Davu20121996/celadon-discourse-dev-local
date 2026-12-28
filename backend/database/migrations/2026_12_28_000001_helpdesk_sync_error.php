<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('helpdesk_tickets', fn (Blueprint $t) => $t->text('sync_error')->nullable());
    }

    public function down(): void
    {
        Schema::table('helpdesk_tickets', fn (Blueprint $t) => $t->dropColumn('sync_error'));
    }
};
