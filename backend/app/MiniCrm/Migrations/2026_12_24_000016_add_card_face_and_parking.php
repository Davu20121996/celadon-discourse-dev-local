<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('minicrm_parking_spaces', function (Blueprint $t) {
            $t->id();
            $t->string('code',64)->unique();
            $t->foreignId('apartment_id')->constrained('minicrm_apartments')->restrictOnDelete();
            $t->timestamps();
        });
        Schema::table('minicrm_cards', function (Blueprint $t) {
            $t->boolean('motorcycle_integrated')->default(false);
            $t->string('motorcycle_type',100)->nullable();
            $t->foreignId('parking_space_id')->nullable()->constrained('minicrm_parking_spaces')->restrictOnDelete();
        });
        // Separate from cardRows()/checkout snapshots so image bytes can never
        // accidentally enter a resident response, GLPI payload or audit log.
        Schema::create('minicrm_card_faces', function (Blueprint $t) {
            $t->foreignId('card_id')->primary()->constrained('minicrm_cards')->cascadeOnDelete();
            $t->string('revision',36);
            $t->string('mime',40);
            $t->longText('image_encrypted');
            $t->string('status',16)->default('pending');
            $t->string('uploaded_by',100);
            $t->string('reviewed_by',100)->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('minicrm_card_faces');
        Schema::table('minicrm_cards',function(Blueprint $t){
            $t->dropConstrainedForeignId('parking_space_id');
            $t->dropColumn(['motorcycle_integrated','motorcycle_type']);
        });
        Schema::dropIfExists('minicrm_parking_spaces');
    }
};
