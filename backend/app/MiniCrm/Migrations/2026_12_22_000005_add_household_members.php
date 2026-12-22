<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_memberships', function (Blueprint $t) {
            $t->string('relationship', 24)->nullable();
        });
        Schema::create('minicrm_household_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('apartment_id')->constrained('minicrm_apartments')->restrictOnDelete();
            $t->string('name', 200);
            $t->string('relationship', 24);
            $t->string('status', 16)->default('active');
            $t->timestamps();
            $t->index(['apartment_id', 'status']);
        });
    }
    public function down(): void
    {
        if (\Illuminate\Support\Facades\DB::table('minicrm_household_members')->exists()) throw new \RuntimeException('Household records must be preserved.');
        Schema::dropIfExists('minicrm_household_members');
        Schema::table('minicrm_memberships', fn (Blueprint $t) => $t->dropColumn('relationship'));
    }
};
