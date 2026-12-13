<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_comment_images', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('interaction_id')->constrained('forum_interactions')->cascadeOnDelete();
            $table->unsignedTinyInteger('position');
            $table->unique(['interaction_id', 'position']);
            $table->string('extension', 5);
            $table->longText('content')->nullable();
            $table->string('short_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_comment_images');
    }
};
