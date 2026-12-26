<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('minicrm_glpi_apartment_snapshots', function(Blueprint $t){
            $t->foreignId('apartment_id')->primary()->constrained('minicrm_apartments')->cascadeOnDelete();
            $t->string('code',64);
            $t->string('remote_code',64);
            $t->string('building',64);
            $t->unsignedBigInteger('glpi_asset_id');
            $t->unsignedBigInteger('entity_id');
            $t->json('fields');
            $t->timestamp('checked_at');
        });
    }
    public function down(): void { Schema::dropIfExists('minicrm_glpi_apartment_snapshots'); }
};
