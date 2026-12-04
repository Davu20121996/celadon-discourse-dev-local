<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('external_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('app_scope', 64);
            $table->string('external_subject', 191);

            // Optional, encrypted at rest via the model cast. The lookup hash
            // is a keyed HMAC so the raw phone is never searchable.
            $table->text('phone_encrypted')->nullable();
            $table->string('phone_lookup_hash', 64)->nullable()->index();
            $table->timestamp('phone_verified_at')->nullable();

            $table->timestamps();

            $table->unique(['provider', 'app_scope', 'external_subject'], 'external_identities_unique_subject');
            $table->index(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_identities');
    }
};
