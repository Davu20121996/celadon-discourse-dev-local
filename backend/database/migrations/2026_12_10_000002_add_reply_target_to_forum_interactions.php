<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_interactions', function (Blueprint $table): void {
            $table->string('reply_to_post_id', 19)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('forum_interactions', function (Blueprint $table): void {
            $table->dropColumn('reply_to_post_id');
        });
    }
};
