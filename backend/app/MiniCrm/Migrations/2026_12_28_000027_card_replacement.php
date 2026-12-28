<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_cards',fn(Blueprint $t)=>$t->unsignedBigInteger('replaces_card_id')->nullable()->index());
    }
    public function down(): void
    {
        Schema::table('minicrm_cards',function(Blueprint $t){$t->dropIndex(['replaces_card_id']);$t->dropColumn('replaces_card_id');});
    }
};
