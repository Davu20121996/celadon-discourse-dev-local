<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('forum_interactions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('external_identity_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('request_id');
            $table->string('forum_key', 64);
            $table->string('discourse_user_id', 19);
            $table->string('topic_id', 19);
            $table->string('first_post_id', 19);
            $table->string('kind', 12);
            $table->text('body')->nullable();
            $table->string('status', 16)->default('queued');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 80)->nullable();
            $table->string('discourse_post_id', 19)->nullable();
            $table->string('after_post_id', 19)->nullable();
            $table->timestamp('finished_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['external_identity_id', 'request_id']);
            $table->index(['external_identity_id', 'topic_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('forum_interactions');
    }
};
