<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('html_documents', function (Blueprint $table) {
            $table->unsignedBigInteger('discourse_category_id')->nullable();
            $table->text('discourse_destination')->nullable();
            $table->text('discourse_topic_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('html_documents', function (Blueprint $table) {
            $table->dropColumn(['discourse_category_id', 'discourse_destination', 'discourse_topic_url']);
        });
    }
};
