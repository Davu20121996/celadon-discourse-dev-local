<?php

namespace App\Helpdesk;

use App\MiniCrm\Services\Crm;
use App\Services\GlpiApiException;
use App\Services\GlpiClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class AdminCategoryController
{
    private function validateMapping(string $kind,int $id): void
    {
        try { $remote=GlpiClient::configured()->getItem('ITILCategory',$id); }
        catch (GlpiApiException) { abort(503,'helpdesk_category_glpi_unavailable'); }
        $entity=(int)config('helpdesk.entity_id');
        $scope=isset($remote['entities_id']) && ((int)$remote['entities_id']===$entity || ((int)$remote['entities_id']===0 && (int)($remote['is_recursive']??0)===1));
        abort_unless($scope && (int)($remote['id']??0)===$id && (int)($remote['is_'.$kind]??0)===1,422,'helpdesk_category_glpi_invalid');
    }

    public function index(Request $r)
    {
        Crm::allow($r,'bql');
        return response()->json(['data'=>array_merge(Categories::all('incident'),Categories::all('request'))]);
    }

    public function store(Request $r)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['kind'=>'required|in:incident,request','label'=>'required|string|max:200','glpi_id'=>'nullable|integer|min:1|max:999999999999','asset_kind'=>'nullable|in:'.implode(',',array_keys(Categories::ASSET_LABELS))]);
        $label=trim($d['label']);
        abort_if($label==='',422,'helpdesk_category_name_required');
        $kind=$d['kind'];$assetKind=$d['asset_kind']??null;
        $lock=Cache::lock('helpdesk-category-create',90);
        abort_unless($lock->get(),409,'helpdesk_category_busy');
        try {
            $existing=Categories::all($kind);
            $remote=isset($d['glpi_id'])?(int)$d['glpi_id']:null;
            abort_if(collect($existing)->contains(fn ($item)=>($remote && $item['glpi_id']===$remote) || mb_strtolower($item['label'])===mb_strtolower($label)),409,'helpdesk_category_duplicate');
            if ($remote) $this->validateMapping($kind,$remote);
            $id=DB::transaction(function () use ($r,$kind,$remote,$label,$assetKind) {
                $id=Categories::LOCAL_BASE+DB::table('helpdesk_categories')->insertGetId(['kind'=>$kind,'glpi_id'=>$remote,'is_local'=>true,'asset_kind'=>$assetKind,'label'=>$label,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
                Crm::audit($r,'helpdesk.category_created','helpdesk_category',$id,['kind'=>$kind,'label'=>$label,'glpi_id'=>$remote,'asset_kind'=>$assetKind]);
                return $id;
            });
            return response()->json(['data'=>Categories::find($kind,$id)],201);
        } finally { $lock->release(); }
    }

    public function update(Request $r,string $kind,int $id)
    {
        Crm::allow($r,'bql');
        abort_unless(in_array($kind,Categories::KINDS,true),404);
        $d=$r->validate(['label'=>'required|string|max:200','is_active'=>'required|boolean','glpi_id'=>'sometimes|nullable|integer|min:1|max:999999999999']);
        $label=trim($d['label']);
        abort_if($label==='',422,'helpdesk_category_name_required');
        $lock=Cache::lock('helpdesk-category-create',90);
        abort_unless($lock->get(),409,'helpdesk_category_busy');
        try {
            $items=collect(Categories::all($kind));
            $previous=$items->firstWhere('id',$id);
            abort_unless($previous,404);
            $local=$id>=Categories::LOCAL_BASE;
            $remote=$local && array_key_exists('glpi_id',$d) ? ($d['glpi_id']===null?null:(int)$d['glpi_id']) : $previous['glpi_id'];
            abort_if($items->contains(fn($item)=>$item['id']!==$id && (mb_strtolower($item['label'])===mb_strtolower($label) || ($remote && $item['glpi_id']===$remote))),409,'helpdesk_category_duplicate');
            if ($remote && $remote!==$previous['glpi_id']) $this->validateMapping($kind,$remote);
            DB::transaction(function () use ($r,$kind,$id,$label,$d,$previous,$local,$remote) {
                $values=['label'=>$label,'is_active'=>(bool)$d['is_active'],'updated_at'=>now()];
                if ($local) DB::table('helpdesk_categories')->where('id',$id-Categories::LOCAL_BASE)->where('kind',$kind)->where('is_local',true)->update($values+['glpi_id'=>$remote]);
                else DB::table('helpdesk_categories')->upsert([$values+['kind'=>$kind,'glpi_id'=>$id,'is_local'=>false,'created_at'=>now()]],['kind','glpi_id'],['label','is_active','updated_at']);
                Crm::audit($r,'helpdesk.category_updated','helpdesk_category',$id,['kind'=>$kind,'before'=>$previous,'after'=>['label'=>$label,'is_active'=>(bool)$d['is_active'],'glpi_id'=>$remote]]);
            });
            return response()->json(['data'=>Categories::find($kind,$id)]);
        } finally { $lock->release(); }
    }
}
