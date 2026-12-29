<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_apartments', function (Blueprint $t) {
            $t->boolean('bqt_managed')->default(false);
            $t->boolean('is_shophouse')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('minicrm_apartments', fn (Blueprint $t) => $t->dropColumn(['bqt_managed','is_shophouse']));
    }
};
