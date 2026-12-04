<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('miniapp_identity_links', function (Blueprint $table): void {
            $table->foreignUuid('external_identity_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->unsignedBigInteger('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('miniapp_identity_links');
    }
};