<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discourse_user_contacts', function (Blueprint $table): void {
            $table->id();
            $table->string('forum_key', 64);
            $table->string('discourse_user_id', 19);
            $table->text('phone');
            $table->timestamps();
            $table->unique(['forum_key', 'discourse_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discourse_user_contacts');
    }
};
