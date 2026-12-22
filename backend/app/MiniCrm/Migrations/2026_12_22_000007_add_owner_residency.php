<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('minicrm_memberships', fn (Blueprint $t) => $t->boolean('is_residing')->default(true));
        // Existing records keep their residency assumption and all linked data.
        DB::table('minicrm_apartments')->where('is_active', true)->orderBy('id')->chunkById(100, function ($apartments) {
            foreach ($apartments as $apt) {
                $owners = DB::table('minicrm_memberships')->where('apartment_id', $apt->id)->where('role', 'owner')->where('status', 'active')->get();
                if ($owners->count() === 1 && $owners->first()->valid_until === null && (! $owners->first()->starts_at || now()->gte($owners->first()->starts_at))) continue;
                DB::table('minicrm_apartments')->where('id', $apt->id)->update(['is_active'=>false, 'updated_at'=>now()]);
                DB::table('minicrm_audit_logs')->insert(['actor'=>'migration','action'=>'apartment.activation','entity'=>'apartment','entity_id'=>$apt->id,'context'=>json_encode(['is_active'=>false,'reason'=>'apartment_owner_required']),'created_at'=>now()]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('minicrm_memberships', fn (Blueprint $t) => $t->dropColumn('is_residing'));
    }
};
