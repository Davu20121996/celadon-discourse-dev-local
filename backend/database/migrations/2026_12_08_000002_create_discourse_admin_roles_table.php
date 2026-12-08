<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discourse_admin_roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('forum_callback', 512);
            $table->boolean('enabled');
            $table->timestamps();
            $table->unique(['forum_callback', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discourse_admin_roles');
    }
};
