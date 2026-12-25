<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('helpdesk_categories', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->unsignedBigInteger('glpi_id');
            $table->string('label', 200);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['kind','glpi_id']);
        });
    }

    public function down(): void { Schema::dropIfExists('helpdesk_categories'); }
};
