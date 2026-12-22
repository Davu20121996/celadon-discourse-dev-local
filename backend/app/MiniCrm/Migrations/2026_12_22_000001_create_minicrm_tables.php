<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('minicrm_apartments', function (Blueprint $t) {
            $t->id();
            $t->string('code', 64)->unique();
            $t->string('building', 64);
            $t->string('floor', 32);
            $t->unsignedTinyInteger('bedrooms');
            $t->timestamps();
        });
        Schema::create('minicrm_memberships', function (Blueprint $t) {
            $t->id();
            $t->foreignId('apartment_id')->constrained('minicrm_apartments')->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('role', 32);
            $t->string('status', 16)->default('active');
            $t->timestamp('valid_until')->nullable();
            $t->timestamps();
            $t->unique(['apartment_id', 'user_id']);
            $t->index(['user_id', 'status']);
            $t->index(['apartment_id', 'status', 'valid_until']);
        });
        Schema::create('minicrm_staff', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('role', 16);
            $t->unique(['user_id', 'role']);
            $t->timestamps();
        });
        Schema::create('minicrm_groups', function (Blueprint $t) {
            $t->id();
            $t->string('slug', 64)->unique();
            $t->string('name', 128);
            $t->timestamps();
        });
        Schema::create('minicrm_group_users', function (Blueprint $t) {
            $t->foreignId('group_id')->constrained('minicrm_groups')->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->primary(['group_id', 'user_id']);
            $t->index('user_id');
        });
        Schema::create('minicrm_invitations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('apartment_id')->constrained('minicrm_apartments')->restrictOnDelete();
            $t->foreignId('inviter_id')->constrained('users')->restrictOnDelete();
            $t->char('token_hash', 64)->unique();
            $t->timestamp('expires_at');
            $t->foreignId('accepted_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
        Schema::create('minicrm_verifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('apartment_id')->constrained('minicrm_apartments')->restrictOnDelete();
            $t->foreignId('user_id')->constrained()->restrictOnDelete();
            $t->string('role', 32);
            $t->timestamp('valid_until')->nullable();
            $t->string('status', 16)->default('pending');
            $t->text('note')->nullable();
            $t->text('decision_note')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
        Schema::create('minicrm_cards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('membership_id')->constrained('minicrm_memberships')->restrictOnDelete();
            $t->string('type', 16);
            $t->string('code', 128)->nullable()->unique();
            $t->string('plate', 32)->nullable();
            $t->string('brand', 100)->nullable();
            $t->string('model', 100)->nullable();
            $t->string('color', 64)->nullable();
            $t->string('parking_position', 64)->nullable();
            $t->string('status', 16)->default('pending');
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('valid_until')->nullable();
            $t->timestamps();
            $t->index(['membership_id', 'status']);
            $t->index('plate');
        });
        Schema::create('minicrm_voting_sessions', function (Blueprint $t) {
            $t->id();
            $t->string('title', 200);
            $t->text('description')->nullable();
            $t->timestamp('opens_at');
            $t->timestamp('closes_at');
            $t->timestamps();
        });
        Schema::create('minicrm_voting_eligibilities', function (Blueprint $t) {
            $t->foreignId('session_id')->constrained('minicrm_voting_sessions')->restrictOnDelete();
            $t->foreignId('membership_id')->constrained('minicrm_memberships')->restrictOnDelete();
            $t->primary(['session_id', 'membership_id']);
            $t->timestamps();
        });
        Schema::create('minicrm_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->string('actor', 64);
            $t->string('action', 64);
            $t->string('entity', 64);
            $t->unsignedBigInteger('entity_id');
            $t->text('context')->nullable();
            $t->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        foreach (['audit_logs', 'voting_eligibilities', 'voting_sessions', 'cards', 'verifications', 'invitations', 'group_users', 'groups', 'staff', 'memberships', 'apartments'] as $table) {
            Schema::dropIfExists('minicrm_'.$table);
        }
    }
};
