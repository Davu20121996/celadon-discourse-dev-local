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
    public function index(Request $r)
    {
        Crm::allow($r,'bql');
        return response()->json(['data'=>array_merge(Categories::all('incident'),Categories::all('request'))]);
    }

    public function store(Request $r)
    {
        Crm::allow($r,'bql');
        $d=$r->validate(['kind'=>'required|in:incident,request','label'=>'required|string|max:200','glpi_id'=>'nullable|integer|min:1']);
        $label=trim($d['label']);
        abort_if($label==='',422,'helpdesk_category_name_required');
        $kind=$d['kind'];
        $lock=Cache::lock('helpdesk-category-create',90);
        abort_unless($lock->get(),409,'helpdesk_category_busy');
        try {
            $existing=Categories::all($kind);
            $id=(int)($d['glpi_id']??0);
            abort_if(collect($existing)->contains(fn ($item)=>($id && $item['id']===$id) || mb_strtolower($item['label'])===mb_strtolower($label)),409,'helpdesk_category_duplicate');
            $client=GlpiClient::configured();
            $entity=(int)config('helpdesk.entity_id');
            try {
                if ($id) {
                    $remote=$client->getItem('ITILCategory',$id);
                    // Do not publish a category from an unrelated entity or of the wrong type.
                    $scope=isset($remote['entities_id']) && ((int)$remote['entities_id']===$entity || ((int)$remote['entities_id']===0 && (int)($remote['is_recursive']??0)===1));
                    abort_unless($scope && (int)($remote['id']??0)===$id && (int)($remote['is_'.$kind]??0)===1,422,'helpdesk_category_glpi_invalid');
                } else {
                    $id=$client->createItem('ITILCategory',[
                        'name'=>$label,'entities_id'=>$entity,'is_recursive'=>0,
                        'is_incident'=>$kind==='incident'?1:0,'is_request'=>$kind==='request'?1:0,
                        'is_problem'=>0,'is_change'=>0,'is_helpdeskvisible'=>1,
                    ]);
                }
            } catch (GlpiApiException $e) {
                abort(503,empty($d['glpi_id']) && !$e->createRejected?'helpdesk_category_create_uncertain':'helpdesk_category_glpi_unavailable');
            }
            DB::transaction(function () use ($r,$kind,$id,$label) {
                DB::table('helpdesk_categories')->insert(['kind'=>$kind,'glpi_id'=>$id,'label'=>$label,'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
                Crm::audit($r,'helpdesk.category_created','helpdesk_category',$id,['kind'=>$kind,'label'=>$label]);
            });
            return response()->json(['data'=>['id'=>$id,'kind'=>$kind,'label'=>$label,'is_active'=>true]],201);
        } finally { $lock->release(); }
    }

    public function update(Request $r,string $kind,int $id)
    {
        Crm::allow($r,'bql');
        abort_unless(in_array($kind,Categories::KINDS,true),404);
        $d=$r->validate(['label'=>'required|string|max:200','is_active'=>'required|boolean']);
        $label=trim($d['label']);
        abort_if($label==='',422,'helpdesk_category_name_required');
        $items=collect(Categories::all($kind));
        $previous=$items->firstWhere('id',$id);
        abort_unless($previous,404);
        abort_if($items->contains(fn($item)=>$item['id']!==$id && mb_strtolower($item['label'])===mb_strtolower($label)),409,'helpdesk_category_duplicate');
        DB::transaction(function () use ($r,$kind,$id,$label,$d,$previous) {
            DB::table('helpdesk_categories')->upsert([['kind'=>$kind,'glpi_id'=>$id,'label'=>$label,'is_active'=>(bool)$d['is_active'],'created_at'=>now(),'updated_at'=>now()]],['kind','glpi_id'],['label','is_active','updated_at']);
            Crm::audit($r,'helpdesk.category_updated','helpdesk_category',$id,['kind'=>$kind,'before'=>$previous,'after'=>['label'=>$label,'is_active'=>(bool)$d['is_active']]]);
        });
        return response()->json(['data'=>['id'=>$id,'kind'=>$kind,'label'=>$label,'is_active'=>(bool)$d['is_active']]]);
    }
}
