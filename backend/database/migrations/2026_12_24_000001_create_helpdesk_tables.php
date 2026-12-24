<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('helpdesk_tickets', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->uuid('request_key');
            $t->string('payload_hash',64);
            $t->unsignedBigInteger('requester_id');
            $t->unsignedBigInteger('entity_id');
            $t->unsignedBigInteger('glpi_id')->nullable()->unique();
            $t->string('kind',16);
            $t->unsignedBigInteger('category_id');
            $t->unsignedTinyInteger('urgency');
            $t->string('title',140);
            $t->text('description')->nullable();
            $t->string('location',120);
            $t->unsignedBigInteger('apartment_id')->nullable();
            $t->string('sync_state',24)->default('queued');
            $t->unsignedTinyInteger('remote_status')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id','request_key']);
            $t->index(['user_id','created_at']);
        });
        Schema::create('helpdesk_replies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignUuid('ticket_id')->constrained('helpdesk_tickets')->restrictOnDelete();
            $t->uuid('request_key');
            $t->string('payload_hash',64);
            $t->text('body')->nullable();
            $t->unsignedBigInteger('glpi_id')->nullable()->unique();
            $t->string('sync_state',24)->default('queued');
            $t->timestamps();
            $t->unique(['ticket_id','request_key']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('helpdesk_replies');
        Schema::dropIfExists('helpdesk_tickets');
    }
};
