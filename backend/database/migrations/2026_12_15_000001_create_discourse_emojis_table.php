<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discourse_emojis', function (Blueprint $table) {
            $table->char('forum_key', 64);
            $table->string('name', 128);
            $table->string('category', 128);
            $table->text('url');
            $table->string('search_name', 512);
            $table->boolean('tonable');
            $table->boolean('animated');
            $table->unsignedInteger('position');
            $table->char('version', 32);
            $table->timestamp('synced_at');
            $table->primary(['forum_key', 'name']);
            $table->index(['forum_key', 'position']);
            $table->index(['forum_key', 'category', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discourse_emojis');
    }
};
