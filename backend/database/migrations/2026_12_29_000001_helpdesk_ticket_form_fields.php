<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('helpdesk_tickets', function (Blueprint $table) {
            // Null preserves the immutable fingerprint of requests sent by older Mini Apps.
            $table->unsignedTinyInteger('impact')->nullable();
            $table->string('tower', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('helpdesk_tickets', fn (Blueprint $table) => $table->dropColumn(['impact','tower']));
    }
};
