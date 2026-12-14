<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_interactions', function (Blueprint $table): void {
            // Thời điểm job có thể retry sau khi bị rate-limit (429).
            // null = không có rate-limit hiện tại.
            $table->timestamp('available_at')->nullable()->after('after_post_id');
        });
    }

    public function down(): void
    {
        Schema::table('forum_interactions', function (Blueprint $table): void {
            $table->dropColumn('available_at');
        });
    }
};
