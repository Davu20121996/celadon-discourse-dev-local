<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        foreach (['minicrm_verifications','minicrm_cards','minicrm_service_requests'] as $name) {
            Schema::table($name,fn (Blueprint $table) => $table->string('workflow_stage',20)->default('submitted'));
        }
        // Preserve known historical outcomes without treating new requests as completed.
        DB::table('minicrm_service_requests')->orderBy('id')->chunkById(100,function ($rows) {
            foreach ($rows as $row) {
                $decision=json_decode($row->decision ?? '{}',true) ?: [];
                $stage='submitted';
                if (in_array($row->kind,['verification','card_request'],true)) {
                    if ($row->status==='rejected') $stage='rejected';
                    elseif ($row->status==='approved') $stage=($decision['link_status'] ?? null)==='blocked'?'processing':'done';
                } elseif ($row->kind!=='member_unlink' && $row->ticket_id && $row->sync_status==='synced' && $row->revision===$row->synced_revision) {
                    if ($row->status==='approved') $stage='done';
                    elseif ($row->status==='rejected') $stage='rejected';
                }
                if ($stage!=='submitted') DB::table('minicrm_service_requests')->where('id',$row->id)->update(['workflow_stage'=>$stage]);
            }
        });
    }

    public function down(): void
    {
        foreach (['minicrm_verifications','minicrm_cards','minicrm_service_requests'] as $name) {
            Schema::table($name,fn (Blueprint $table) => $table->dropColumn('workflow_stage'));
        }
    }
};
