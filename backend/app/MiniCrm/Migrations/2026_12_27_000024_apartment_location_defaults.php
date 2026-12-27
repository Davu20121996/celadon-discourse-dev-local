<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_apartments',function(Blueprint $t){
            $t->boolean('building_defaulted')->default(false);
            $t->boolean('floor_defaulted')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('minicrm_apartments',fn(Blueprint $t)=>$t->dropColumn(['building_defaulted','floor_defaulted']));
    }
};
