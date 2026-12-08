<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('miniapp_content_objects', function (Blueprint $table): void {
            $table->string('object_key', 128)->primary();
            $table->longText('payload')->nullable();
        });

        DB::table('miniapp_content_objects')->insert(['object_key' => 'miniapp/v1/content.json', 'payload' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('miniapp_content_objects');
    }
};
