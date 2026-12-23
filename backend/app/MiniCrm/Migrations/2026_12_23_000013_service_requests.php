<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_household_members', function (Blueprint $t) {
            $t->text('invitation_message')->nullable();
            $t->timestamp('invitation_expires_at')->nullable();
        });
        Schema::create('minicrm_service_requests', function (Blueprint $t) {
            $t->id();
            $t->string('reference', 100)->unique();
            $t->unsignedBigInteger('apartment_id')->nullable()->index();
            $t->string('kind', 32);
            $t->text('details');
            $t->text('decision')->nullable();
            $t->string('status', 16)->default('pending');
            $t->unsignedBigInteger('ticket_id')->nullable()->unique();
            $t->unsignedBigInteger('approval_id')->nullable();
            $t->string('sync_status', 32)->default('queued');
            $t->unsignedInteger('revision')->default(1);
            $t->unsignedInteger('synced_revision')->default(0);
            $t->timestamps();
        });
    }
    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('minicrm_service_requests')->exists()) {
            throw new \RuntimeException('Service request history must be preserved.');
        }
        Schema::dropIfExists('minicrm_service_requests');
        Schema::table('minicrm_household_members', fn (Blueprint $t) => $t->dropColumn(['invitation_message','invitation_expires_at']));
    }
};

