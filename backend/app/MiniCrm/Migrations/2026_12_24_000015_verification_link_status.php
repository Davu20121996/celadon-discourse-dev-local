<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('minicrm_verifications', function (Blueprint $t) {
            $t->string('link_status', 20)->default('pending');
            $t->string('link_error', 64)->nullable();
            $t->text('link_options')->nullable();
        });
        DB::table('minicrm_verifications')->where('status','approved')->update(['link_status'=>'linked']);
        DB::table('minicrm_verifications')->where('status','rejected')->update(['link_status'=>'not_required']);
    }

    public function down(): void
    {
        Schema::table('minicrm_verifications', fn (Blueprint $t) => $t->dropColumn(['link_status','link_error','link_options']));
    }
};
