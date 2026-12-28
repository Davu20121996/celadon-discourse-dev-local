<?php

namespace App\MiniCrm\Services;

use App\Models\User;
use App\Services\GlpiClient;
use App\Services\GlpiApiException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

/** Read-only reconciliation. Slot identity is derived from CRM, not from a UI selection. */
final class GlpiSlots
{
    public const UNKNOWN_LOCATION='Chưa xác định';
    /** Read, validate and project the selected GLPI apartment; never write to GLPI. */
    public static function apartmentImportPreview(string $reference): array
    {
        $type=GlpiAssetSchema::TYPES['apartment'];
        abort_unless(config('minicrm.glpi_asset_types.apartment')===$type,409,'glpi_asset_not_matched');
        $client=GlpiClient::configured();$entity=(int)config('minicrm.glpi_entity_id');
        try{
            $match=ctype_digit($reference)
                ?$client->assetById($type,(int)$reference,$entity)
                :$client->matchAssetCode($type,$reference,$entity);
            abort_unless($match['state']==='matched',409,'glpi_clone_not_found');
            $id=$match['id'];$raw=$match['record'];
            try{$labels=$client->assetLabels($type,$id);}catch(GlpiApiException $e){if($id!==GlpiAssetSchema::DEV_ASSET_ID)throw $e;$labels=[];}
            return self::projectApartment($raw,$labels,$entity);
        }catch(GlpiApiException $e){
            // GlpiApiException contains only locally sanitized diagnostics.
            abort(422,$e->getMessage());
        }
    }

    private static function projectApartment(array $raw,array $labels,int $entity): array
    {
        $id=(int)($raw['id']??0);$code=trim((string)($raw['name']??''));
        abort_unless($id>0&&$code!==''&&mb_strlen($code)<=64,409,'glpi_clone_missing_data');
        $dev=strcasecmp($code,GlpiAssetSchema::DEV_ASSET_CODE)===0;
        abort_if($dev!==($id===GlpiAssetSchema::DEV_ASSET_ID),409,'glpi_asset_not_matched');
        $fields=GlpiAssetSchema::fields('apartment',$raw,$labels);
        if($dev){
            if(!isset($fields['thap'])&&in_array($raw['custom_thap']??null,[4,'4'],true))$fields['thap']='A8';
            if(!isset($fields['so_phong_ngu'])&&in_array($raw['custom_so_phong_ngu']??null,[12,'12'],true))$fields['so_phong_ngu']='2PN';
        }
        $tower=$fields['thap']??null;
        $bedrooms=GlpiAssetSchema::bedroomCount($fields);
        // Use the prefix as a visibly provisional location, not as the authoritative GLPI tower.
        $buildingDefaulted=!is_string($tower)||trim($tower)===''||mb_strlen($tower)>64;
        if($buildingDefaulted){
            $tower=$dev?'A8':(preg_match('/\A([A-Z]+\d+)-(?:\d{1,2}-\d{2,3}|\d{3,4})\z/i',$code,$m)?strtoupper($m[1]):self::UNKNOWN_LOCATION);
        }
        // GLPI is authoritative when it provides a supported bedroom count.
        // A missing or unsupported label must not be interpreted as a real count.
        $defaulted=$bedrooms===null;
        if($defaulted)$bedrooms=2;
        // GLPI has no floor field: derive only from the structured asset-code convention.
        $floor=null;
        if(preg_match('/\A[A-Z]+\d+-([0-9]{1,2})-[0-9]{2,3}(?:-dev)?\z/i',$code,$m))$floor=(string)(int)$m[1];
        elseif(preg_match('/\A[A-Z]+\d+-([0-9]{1,2})[0-9]{2}\z/i',$code,$m))$floor=(string)(int)$m[1];
        $floorDefaulted=$floor===null;
        if($dev)abort_if($floorDefaulted,409,'glpi_clone_missing_data');
        if(!$buildingDefaulted&&preg_match('/\A(A[5-8])-/i',$code,$m))abort_unless(strcasecmp($m[1],$tower)===0,409,'glpi_asset_not_matched');
        return ['glpi_asset_id'=>$id,'entity_id'=>$entity,'code'=>$code,'building'=>$tower,'floor'=>$floor??self::UNKNOWN_LOCATION,'building_defaulted'=>$buildingDefaulted,'floor_defaulted'=>$floorDefaulted,'bedrooms'=>$bedrooms,'bedrooms_defaulted'=>$defaulted,'fields'=>$fields];
    }

    public static function cloneApartmentPage(Request $r,int $offset): array
    {
        $type=GlpiAssetSchema::TYPES['apartment'];$entity=(int)config('minicrm.glpi_entity_id');
        abort_unless(config('minicrm.glpi_asset_types.apartment')===$type,409,'glpi_asset_not_matched');
        try{$page=GlpiClient::configured()->apartmentAssetPage($type,$offset);}catch(GlpiApiException $e){abort(422,$e->getMessage());}
        $result=['created'=>0,'existing'=>0,'skipped'=>0,'skipped_dev'=>0,'defaulted'=>0,'location_defaulted'=>0,'location_updated'=>0,'bedrooms_updated'=>0,'bedrooms_conflicts'=>[],'errors'=>[],'next'=>$page['next']];
        $lock=Cache::lock('minicrm-glpi-apartment-import',60);
        abort_unless($lock->get(),409,'glpi_clone_busy');
        try{
            foreach($page['rows'] as $row){
                $raw=$row['raw'];
                if(!isset($raw['entities_id'])||(int)$raw['entities_id']!==$entity||(int)($raw['is_deleted']??0)!==0){$result['skipped']++;continue;}
                $code=trim((string)($raw['name']??''));$id=(int)($raw['id']??0);
                // Keep the one explicitly designated demo asset; all other dev assets stay excluded.
                $approvedDemo=$id===GlpiAssetSchema::DEV_ASSET_ID&&strcasecmp($code,GlpiAssetSchema::DEV_ASSET_CODE)===0;
                if(!$approvedDemo&&($id===GlpiAssetSchema::DEV_ASSET_ID||preg_match('/(?:^|[-_\s])dev(?:$|[-_\s])|\A[A-Z]+\d+dev-/i',$code))){$result['skipped']++;$result['skipped_dev']++;continue;}
                try{
                    $data=self::projectApartment($raw,$row['labels'],$entity);
                    $saved=self::storeApartment($r,$data);
                    $result[$saved['created']?'created':'existing']++;
                    if($saved['bedrooms_defaulted'])$result['defaulted']++;
                    if($saved['building_defaulted']||$saved['floor_defaulted'])$result['location_defaulted']++;
                    if($saved['location_updated'])$result['location_updated']++;
                    if($saved['bedrooms_updated'])$result['bedrooms_updated']++;
                    if($saved['bedrooms_conflict'])$result['bedrooms_conflicts'][]=['id'=>$data['glpi_asset_id'],'code'=>$data['code'],'reason'=>$saved['bedrooms_conflict']];
                }catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){
                    $result['skipped']++;$result['errors'][]=['id'=>(int)$raw['id'],'code'=>mb_substr((string)($raw['name']??''),0,64),'reason'=>$e->getMessage()];
                }
            }
        }finally{$lock->release();}
        return $result;
    }

    /** Resolve the trusted local projection, then revalidate the actual GLPI ID, entity and code before writes. */
    public static function ticketApartment(GlpiClient $client,int $apartment,int $entity): ?int
    {
        $a=Crm::apartment($apartment);
        $snapshot=Crm::table('glpi_apartment_snapshots')->where('apartment_id',$apartment)->first();
        if(!$snapshot)return null;
        if((int)$snapshot->entity_id!==$entity)throw new GlpiApiException('GLPI apartment entity mismatch.',true);
        $slot=self::apartmentSlot($a);
        $type=GlpiAssetSchema::TYPES['apartment'];
        if($slot['glpi_type']!==$type||$slot['remote_state']==='ambiguous'||$snapshot->code!==$a->code||$snapshot->building!==$a->building||$snapshot->remote_code!==($slot['lookup_code']??$a->code))throw new GlpiApiException('GLPI apartment mapping mismatch.',true);
        $id=(int)$snapshot->glpi_asset_id;
        if(Crm::table('glpi_apartment_snapshots')->where('entity_id',$entity)->where('glpi_asset_id',$id)->where('apartment_id','!=',$apartment)->exists())throw new GlpiApiException('Duplicate GLPI apartment mapping.',true);
        $remote=$client->assetById($type,$id,$entity);
        if($remote['state']!=='matched'||strcasecmp((string)($remote['record']['name']??''),$snapshot->remote_code)!==0||((strcasecmp($snapshot->remote_code,GlpiAssetSchema::DEV_ASSET_CODE)===0)!==($id===GlpiAssetSchema::DEV_ASSET_ID)))throw new GlpiApiException('GLPI apartment mapping mismatch.',true);
        return $id;
    }

    /** Only physical, coded local assets belonging to the chosen apartment. */
    public static function ticketTargets(int $apartment): array
    {
        $view=self::view($apartment);$targets=[];
        $add=function(array $slot,?array $parent=null)use(&$targets){
            if(!$slot['record_id']||!$slot['code']||$slot['glpi_type']!==(GlpiAssetSchema::TYPES[$slot['kind']]??null))return;
            $targets[]=['kind'=>$slot['kind'],'id'=>(int)$slot['record_id'],'code'=>$slot['code'],'parent'=>$parent];
        };
        foreach($view['resident_cards'] as $slot)$add($slot);
        foreach($view['parking'] as $space){
            $add($space);
            foreach($space['cards'] as $card)$add($card,['id'=>(int)$space['record_id'],'code'=>$space['code']]);
        }
        return $targets;
    }

    /** Resolve by unique code and verify the complete GLPI parent chain before linking. */
    public static function ticketTarget(GlpiClient $client,int $apartment,string $kind,int $localId,string $code,int $entity): ?int
    {
        if($entity!==(int)config('minicrm.glpi_entity_id'))return null;
        $target=collect(self::ticketTargets($apartment))->first(fn($t)=>$t['kind']===$kind&&$t['id']===$localId&&$t['code']===$code);
        if(!$target)return null;
        $parent=self::ticketApartment($client,$apartment,$entity);
        if(!$parent)return null;
        $resolve=function(string $type,string $code,string $relation,int $parent)use($client,$entity){
            if(config('minicrm.glpi_asset_types.'.$type)!==GlpiAssetSchema::TYPES[$type])return null;
            $match=$client->matchAssetCode(GlpiAssetSchema::TYPES[$type],$code,$entity);
            if($match['state']!=='matched'||(GlpiAssetSchema::fields($type,$match['record'])[$relation]??null)!==$parent)return null;
            return (int)$match['id'];
        };
        if($kind==='car_card'){
            $parent=$resolve('parking',$target['parent']['code'],'can_ho',$parent);
            if(!$parent)return null;
        }
        return $resolve($kind,$code,$kind==='car_card'?'o_xe':'can_ho',$parent);
    }

    public static function cloneApartment(Request $r,int $id,string $expectedCode): array
    {
        $data=self::apartmentImportPreview((string)$id);
        abort_unless($data['code']===$expectedCode,409,'glpi_asset_not_matched');
        $lock=Cache::lock('minicrm-glpi-apartment-import',30);
        abort_unless($lock->get(),409,'glpi_clone_busy');
        try{
            return self::storeApartment($r,$data);
        }finally{$lock->release();}
    }

    private static function storeApartment(Request $r,array $data): array
    {
        return DB::transaction(function()use($r,$data){
            $id=$data['glpi_asset_id'];$entity=$data['entity_id'];
            $snapshots=Crm::table('glpi_apartment_snapshots')->where('entity_id',$entity)->where('glpi_asset_id',$id)->lockForUpdate()->get();
            abort_if($snapshots->count()>1,409,'glpi_clone_duplicate');
            $snapshot=$snapshots->first();
            $existing=Crm::table('apartments')->get(['id','code','building','floor','bedrooms','bedrooms_defaulted','building_defaulted','floor_defaulted','archived_at'])->filter(fn($a)=>strcasecmp(GlpiAssetSchema::apartmentCode($a),$data['code'])===0||strcasecmp($a->code,$data['code'])===0)->values();
            abort_if($existing->count()>1,409,'glpi_clone_duplicate');
            $a=$existing->first();
            abort_if($snapshot&&(!$a||(int)$snapshot->apartment_id!==(int)$a->id||$snapshot->remote_code!==$data['code']),409,'glpi_clone_duplicate');
            $locationUpdated=false;$bedroomsUpdated=false;$bedroomsConflict=null;
            if($a){
                $a=Crm::apartment((int)$a->id,true);
                abort_if($a->archived_at,409,'glpi_clone_archived');
                abort_if(Crm::table('glpi_apartment_snapshots')->where('apartment_id',$a->id)->where(fn($q)=>$q->where('entity_id','!=',$entity)->orWhere('glpi_asset_id','!=',$id))->exists(),409,'glpi_clone_duplicate');
                abort_unless(strcasecmp($a->code,$data['code'])===0||strcasecmp(GlpiAssetSchema::apartmentCode($a),$data['code'])===0,409,'glpi_clone_duplicate');
                $changes=[];
                foreach(['building','floor'] as $key){
                    $flag=$key.'_defaulted';
                    // Match an unlinked legacy row only if its verified location is not contradicted.
                    if(!$snapshot&&!$a->$flag&&!$data[$flag]&&strcasecmp((string)$a->$key,(string)$data[$key])!==0)abort(409,'glpi_clone_duplicate');
                    // Never replace a confirmed local field with fallback data or a conflicting remote value.
                    if($a->$flag&&!$data[$flag]){$changes[$key]=$data[$key];$changes[$flag]=false;}
                }
                if($changes){
                    Crm::table('apartments')->where('id',$a->id)->update($changes+['updated_at'=>now()]);
                    Crm::audit($r,'glpi.apartment_location_updated','apartment',$a->id,$changes);
                    $a=(object)array_replace((array)$a,$changes);$locationUpdated=true;
                }
                if(!$data['bedrooms_defaulted']&&((int)$a->bedrooms!==$data['bedrooms']||$a->bedrooms_defaulted)){
                    $bedrooms=$data['bedrooms'];
                    // A quota downgrade must not invalidate existing residents or issued cards.
                    if(Crm::occupancy($a->id)>($bedrooms===2?7:10)||CardPolicy::counts($a->id)['used']>($bedrooms===2?4:7)){
                        $bedroomsConflict='glpi_asset_capacity_conflict';
                    }else{
                        $changes=['bedrooms'=>$bedrooms,'bedrooms_defaulted'=>false];
                        Crm::table('apartments')->where('id',$a->id)->update($changes+['updated_at'=>now()]);
                        Crm::audit($r,'glpi.bedrooms_synced','apartment',$a->id,['previous_bedrooms'=>(int)$a->bedrooms,'bedrooms'=>$bedrooms]);
                        $a=(object)array_replace((array)$a,$changes);$bedroomsUpdated=true;
                    }
                }
                $localId=$a->id;
            }else{
                $localId=Crm::table('apartments')->insertGetId(array_intersect_key($data,array_flip(['code','building','floor','bedrooms','bedrooms_defaulted','building_defaulted','floor_defaulted']))+['is_active'=>false,'created_at'=>now(),'updated_at'=>now()]);
            }
            // Retain the most recently known non-empty GLPI values when a later API page omits them.
            $fields=$snapshot?array_replace(json_decode($snapshot->fields,true)??[],array_filter($data['fields'],fn($value)=>$value!==null&&$value!=='')):$data['fields'];
            Crm::table('glpi_apartment_snapshots')->updateOrInsert(['apartment_id'=>$localId],['code'=>$a->code??$data['code'],'remote_code'=>$data['code'],'building'=>$a->building??$data['building'],'glpi_asset_id'=>$id,'entity_id'=>$entity,'fields'=>json_encode($fields,JSON_THROW_ON_ERROR),'checked_at'=>now()]);
            if(!$a||!$snapshot)Crm::audit($r,'glpi.apartment_cloned','apartment',$localId,['glpi_asset_id'=>$id]);
            return ['id'=>$localId,'code'=>$a->code??$data['code'],'created'=>!$a,'bedrooms_defaulted'=>(bool)($a->bedrooms_defaulted??$data['bedrooms_defaulted']),'building_defaulted'=>(bool)($a->building_defaulted??$data['building_defaulted']),'floor_defaulted'=>(bool)($a->floor_defaulted??$data['floor_defaulted']),'location_updated'=>$locationUpdated,'bedrooms_updated'=>$bedroomsUpdated,'bedrooms_conflict'=>$bedroomsConflict];
        },3);
    }

    /** Provision the explicitly approved GLPI dev source without copying members or cards. */
    public static function cloneDevApartment(Request $r,int $fallbackBedrooms): array
    {
        $data=self::apartmentImportPreview((string)GlpiAssetSchema::DEV_ASSET_ID);
        abort_unless($data['code']===GlpiAssetSchema::DEV_ASSET_CODE&&$data['building']==='A8'&&$data['floor']==='0'&&$data['bedrooms']===$fallbackBedrooms,409,'glpi_asset_not_matched');
        $entity=$data['entity_id'];$fields=$data['fields'];
        $bedrooms=$fallbackBedrooms; // dev quota explicitly chosen by the admin, not applied to the source GLPI asset
        $lock=Cache::lock('minicrm-glpi-apartment-import',60);
        abort_unless($lock->get(),409,'glpi_clone_busy');
        try{
        return DB::transaction(function()use($r,$entity,$fields,$bedrooms){
            $a=Crm::table('apartments')->whereRaw('LOWER(code) = ?',['s2-0-28-dev'])->lockForUpdate()->first();
            if($a){abort_if($a->archived_at,409,'glpi_clone_archived');abort_unless($a->building==='A8'&&(string)$a->floor==='0',409,'glpi_asset_not_matched');$id=$a->id;}
            else{
                $id=Crm::table('apartments')->insertGetId(['code'=>'S2-0-28-dev','building'=>'A8','floor'=>'0','bedrooms'=>$bedrooms,'is_active'=>false,'created_at'=>now(),'updated_at'=>now()]);
                Crm::audit($r,'glpi.dev_apartment_cloned','apartment',$id,['glpi_asset_id'=>GlpiAssetSchema::DEV_ASSET_ID]);
            }
            Crm::table('glpi_apartment_snapshots')->updateOrInsert(['apartment_id'=>$id],['code'=>$a->code??'S2-0-28-dev','remote_code'=>GlpiAssetSchema::DEV_ASSET_CODE,'building'=>'A8','glpi_asset_id'=>GlpiAssetSchema::DEV_ASSET_ID,'entity_id'=>$entity,'fields'=>json_encode($fields,JSON_THROW_ON_ERROR),'checked_at'=>now()]);
            $retired=[];
            foreach(Crm::table('apartments')->whereIn('code',['A6dev-1501','A6dev-1502','A6dev-1503'])->orderBy('id')->lockForUpdate()->get() as $old){
                if($old->is_active){
                    Crm::table('apartments')->where('id',$old->id)->update(['is_active'=>false,'updated_at'=>now()]);
                    Crm::audit($r,'apartment.activation','apartment',$old->id,['is_active'=>false,'replacement_dev'=>$id]);
                }
                $retired[]=$old->code;
            }
            return ['id'=>$id,'code'=>'S2-0-28-dev','created'=>!$a,'retired'=>$retired];
        });
        }finally{$lock->release();}
    }
    private static function apartmentSlot(object $a): array
    {
        $slot=self::asset('apartment',$a,$a->code)+['building'=>$a->building,'floor'=>$a->floor,'building_defaulted'=>(bool)$a->building_defaulted,'floor_defaulted'=>(bool)$a->floor_defaulted,'local_bedrooms'=>(int)$a->bedrooms,'local_bedrooms_defaulted'=>(bool)$a->bedrooms_defaulted];
        if($slot['glpi_type']!==GlpiAssetSchema::TYPES['apartment'])return $slot;
        $slot['lookup_code']=GlpiAssetSchema::apartmentCode($a);
        // Two local records must never point at the same canonical asset.
        $duplicate=Crm::table('apartments')->where('id','!=',$a->id)->get(['code','building','floor'])->contains(fn($other)=>strcasecmp(GlpiAssetSchema::apartmentCode($other),$slot['lookup_code'])===0);
        if($duplicate)$slot['remote_state']='ambiguous';
        return $slot;
    }
    private static function asset(string $kind,?object $record,?string $code=null): array
    {
        return ['kind'=>$kind,'record_id'=>$record?->id,'code'=>$code,'status'=>$record?->status??null,'glpi_type'=>config('minicrm.glpi_asset_types.'.$kind),'remote_state'=>$record?($code?'unchecked':'no_code'):'empty','remote_id'=>null];
    }

    public static function view(int $apartment): array
    {
        $a=Crm::apartment($apartment);
        $members=Crm::active(Crm::table('memberships'))->where('apartment_id',$apartment)->orderByRaw("CASE role WHEN 'owner' THEN 0 WHEN 'co_owner' THEN 1 WHEN 'tenant_representative' THEN 2 ELSE 3 END")->orderBy('id')->get();
        $users=User::whereIn('id',$members->pluck('user_id'))->get(['id','name','bridge_subject'])->keyBy('id');
        $operational=Crm::systemActive()&&(bool)$a->is_active;
        $membershipState=config('services.glpi.api_version','v1')==='v2'?'members_unsupported':'unchecked';
        $people=$members->map(fn($m)=>['membership_id'=>$m->id,'user_id'=>$m->user_id,'name'=>$users->get($m->user_id)?->name,'role'=>$m->role,'effective'=>$operational,'remote_state'=>$operational?$membershipState:'inactive','remote_user_id'=>null])->all();
        $household=Crm::householdMembers($apartment)->orderBy('id')->get()->map(fn($m)=>['id'=>$m->id,'name'=>$m->name,'remote_state'=>'no_account'])->all();
        $cards=Crm::cardRows()->where('apartment.id',$apartment)->whereIn('minicrm_cards.status',CardPolicy::RESERVED)->orderBy('minicrm_cards.id')->get();
        $residentCards=$cards->whereIn('type',['resident','motorcycle'])->values();
        $resident=[];
        for($i=0;$i<max(CardPolicy::limit($a),$residentCards->count());$i++){
            $card=$residentCards->get($i);
            $resident[]=self::asset('resident_card',$card,$card?->code)+['slot'=>$i+1,'holder'=>$card?->user_name,'card_type'=>$card?->type];
        }
        $parking=[];
        foreach(CardPolicy::parking($apartment) as $space){
            $car=$cards->where('type','car')->where('parking_space_id',$space['id'])->values();
            $slots=[];
            for($i=0;$i<max(2,$car->count());$i++){
                $card=$car->get($i);
                $slots[]=self::asset('car_card',$card,$card?->code)+['slot'=>$i+1,'holder'=>$card?->user_name,'card_type'=>'car'];
            }
            $parking[]=self::asset('parking',(object)$space,$space['code'])+['cards'=>$slots];
        }
        $unassigned=$cards->where('type','car')->whereNull('parking_space_id')->values()->map(fn($card,$i)=>self::asset('car_card',$card,$card->code)+['slot'=>$i+1,'holder'=>$card->user_name,'card_type'=>'car'])->all();
        $apartmentSlot=self::apartmentSlot($a);
        return ['apartment'=>$apartmentSlot,'department'=>['code'=>$apartmentSlot['lookup_code']??$a->code,'local_code'=>$a->code,'glpi_type'=>'Group','remote_state'=>'unchecked','remote_id'=>null,'members'=>$people,'household'=>$household,'capacity'=>(int)$a->bedrooms===2?7:10,'occupied'=>Crm::occupancy($apartment),'ticket_requester_mode'=>config('helpdesk.requester_mode','service')],
            'glpi_apartment'=>self::apartmentSnapshot($a),
            'resident_cards'=>$resident,'parking'=>$parking,'unassigned_car_cards'=>$unassigned,'checked_at'=>null,'department_write_enabled'=>(bool)config('minicrm.glpi_department_write_enabled')&&!\App\Helpdesk\Demo::enabled()&&strcasecmp($a->code,'S2-0-28-dev')!==0];
    }

    public static function apartmentSnapshot(object $a): ?array
    {
        $row=Crm::table('glpi_apartment_snapshots')->where('apartment_id',$a->id)->where('code',$a->code)->where('building',$a->building)->where('entity_id',(int)config('minicrm.glpi_entity_id'))->first();
        if(!$row)return null;
        $slot=self::apartmentSlot($a);
        if($slot['remote_state']==='ambiguous'||$row->remote_code!==($slot['lookup_code']??$a->code))return null;
        if(strcasecmp($a->code,GlpiAssetSchema::DEV_ASSET_CODE)===0&&(int)$row->glpi_asset_id!==GlpiAssetSchema::DEV_ASSET_ID)return null;
        return ['code'=>$row->code,'remote_code'=>$row->remote_code,'fields'=>json_decode($row->fields,true)??[],'checked_at'=>$row->checked_at];
    }

    private static function compareAsset(array $slot,GlpiClient $client,bool $available=true,?int $parent=null): array
    {
        if ($slot['remote_state']!=='unchecked') return $slot;
        if (!$slot['glpi_type']) { $slot['remote_state']='type_unconfigured'; return $slot; }
        if (!$available) { $slot['remote_state']='unavailable'; return $slot; }
        try {
            $match=$client->matchAssetCode($slot['glpi_type'],$slot['lookup_code']??$slot['code'],(int)config('minicrm.glpi_entity_id'));$slot['remote_state']=$match['state'];$slot['remote_id']=$match['id'];
            if($match['state']!=='matched')return $slot;
            $kind=$slot['kind'];
            if($slot['glpi_type']!==GlpiAssetSchema::TYPES[$kind])return $slot;
            $raw=$match['record'];
            $relation=match($kind){'parking','resident_card'=>'can_ho','car_card'=>'o_xe',default=>null};
            $fields=GlpiAssetSchema::fields($kind,$raw);
            if($relation!==null && (!$parent || ($fields[$relation]??null)!==$parent)){
                $slot['remote_state']=$parent?'relation_mismatch':'parent_unverified';
                $slot['remote_id']=null; // Do not expose another apartment's metadata.
                return $slot;
            }
            try{$labels=$client->assetLabels($slot['glpi_type'],$match['id']);}catch(GlpiApiException){$labels=[];}
            $fields=GlpiAssetSchema::fields($kind,$raw,$labels);
            if($kind==='apartment'&&strcasecmp($slot['code'],'S2-0-28-dev')===0&&$match['id']===GlpiAssetSchema::DEV_ASSET_ID&&!isset($fields['thap'])&&in_array($raw['custom_thap']??null,[4,'4'],true))$fields['thap']='A8';
            if($kind==='apartment'&&strcasecmp($slot['code'],GlpiAssetSchema::DEV_ASSET_CODE)===0&&$match['id']===GlpiAssetSchema::DEV_ASSET_ID&&!isset($fields['so_phong_ngu'])&&in_array($raw['custom_so_phong_ngu']??null,[12,'12'],true))$fields['so_phong_ngu']='2PN';
            if($kind==='apartment'&&strcasecmp($slot['code'],GlpiAssetSchema::DEV_ASSET_CODE)===0&&$match['id']!==GlpiAssetSchema::DEV_ASSET_ID){$slot['remote_state']='relation_mismatch';$slot['remote_id']=null;return $slot;}
            if($kind==='apartment'){
                $exactCode=($slot['lookup_code']??$slot['code'])===$slot['code'];
                $provisional=$slot['building_defaulted']&&$exactCode;
                $towerMismatch=isset($fields['thap'])&&strcasecmp($fields['thap'],$slot['building'])!==0;
                $canonicalMismatch=isset($fields['thap'])&&preg_match('/\A(A[5-8])-/i',$slot['lookup_code']??$slot['code'],$m)&&strcasecmp($m[1],$fields['thap'])!==0;
                if($canonicalMismatch||($towerMismatch&&!$provisional)||(!$exactCode&&!isset($fields['thap']))){$slot['remote_state']='relation_mismatch';$slot['remote_id']=null;return $slot;}
            }
            $slot['fields']=$fields;
            if($kind==='apartment')$slot['glpi_bedrooms']=GlpiAssetSchema::bedroomCount($fields);
        }
        catch(GlpiApiException) { $slot['remote_state']='unavailable'; }
        return $slot;
    }

    public static function compare(int $apartment): array
    {
        $data=self::view($apartment);$client=GlpiClient::configured();
        $data['checked_at']=now()->toISOString();
        try{$client->check();$available=true;}catch(GlpiApiException){$available=false;}
        $data['apartment']=self::compareAsset($data['apartment'],$client,$available);
        if(!$available)$data['department']['remote_state']='unavailable';
        elseif($data['apartment']['glpi_type']===GlpiAssetSchema::TYPES['apartment']&&$data['apartment']['remote_state']!=='matched')$data['department']['remote_state']='parent_unverified';
        else $data['department']=self::compareDepartment($data['department'],$client);
        foreach($data['department']['members'] as &$member){if($member['effective']&&$member['remote_state']==='unchecked')$member['remote_state']='group_unverified';}
        unset($member);
        $parent=$data['apartment']['remote_state']==='matched'?$data['apartment']['remote_id']:null;
        foreach($data['resident_cards'] as &$slot) $slot=self::compareAsset($slot,$client,$available,$parent);
        unset($slot);
        foreach($data['unassigned_car_cards'] as &$slot) $slot=self::compareAsset($slot,$client,$available);
        unset($slot);
        foreach($data['parking'] as &$space){$space=self::compareAsset($space,$client,$available,$parent);foreach($space['cards'] as &$slot)$slot=self::compareAsset($slot,$client,$available,$space['remote_state']==='matched'?$space['remote_id']:null);unset($slot);}
        unset($space);
        $data['linked_assets']=self::linkedPreview($data,$client,$parent);
        // Save only verified apartment attributes. No user/card permissions or quotas are inferred from GLPI.
        DB::transaction(function() use ($apartment,&$data){
            $a=Crm::apartment($apartment,true);$slot=$data['apartment'];
            if($a->code!==$slot['code']||$a->building!==$slot['building']||$a->floor!==$slot['floor'])return;
            if($slot['remote_state']==='matched'&&isset($slot['fields'])){
                $remoteCode=$slot['lookup_code']??$a->code;$entity=(int)config('minicrm.glpi_entity_id');
                $previous=Crm::table('glpi_apartment_snapshots')->where('apartment_id',$apartment)->where('entity_id',$entity)->where('glpi_asset_id',$slot['remote_id'])->where('remote_code',$remoteCode)->first();
                $fields=$previous?array_replace(json_decode($previous->fields,true)??[],array_filter($slot['fields'],fn($value)=>$value!==null&&$value!=='')):$slot['fields'];
                Crm::table('glpi_apartment_snapshots')->updateOrInsert(['apartment_id'=>$apartment],['code'=>$a->code,'remote_code'=>$remoteCode,'building'=>$a->building,'glpi_asset_id'=>$slot['remote_id'],'entity_id'=>$entity,'fields'=>json_encode($fields,JSON_THROW_ON_ERROR),'checked_at'=>now()]);
            }elseif(in_array($slot['remote_state'],['not_found','ambiguous','relation_mismatch'],true))Crm::table('glpi_apartment_snapshots')->where('apartment_id',$apartment)->delete();
            $data['glpi_apartment']=self::apartmentSnapshot($a);
        });
        return $data;
    }

    private static function linkedPreview(array $data,GlpiClient $client,?int $parent): array
    {
        $result=['parking'=>[],'resident_cards'=>[],'car_cards'=>[],'unavailable'=>[]];
        if(!$parent||$data['apartment']['glpi_type']!==GlpiAssetSchema::TYPES['apartment'])return $result;
        $read=function(string $kind,string $relation,int $id)use($client,&$result){
            if(config('minicrm.glpi_asset_types.'.$kind)!==GlpiAssetSchema::TYPES[$kind])return [];
            try{return $client->linkedAssets(GlpiAssetSchema::TYPES[$kind],$relation,$id,(int)config('minicrm.glpi_entity_id'));}
            catch(GlpiApiException){$result['unavailable'][]=$kind;return [];}
        };
        $safe=function($id,$row){return ['remote_id'=>(int)$id,'code'=>mb_substr((string)($row['name']??''),0,128)];};
        foreach($read('parking','custom_can_ho',$parent) as $id=>$row){
            $parking=$safe($id,$row)+['fields'=>GlpiAssetSchema::fields('parking',$row)];
            $parking['local_match']=collect($data['parking'])->contains(fn($slot)=>$slot['remote_state']==='matched'&&$slot['remote_id']===$id);
            $parking['cards']=[];
            foreach($read('car_card','custom_o_xe',$id) as $cardId=>$card)$parking['cards'][]=$safe($cardId,$card);
            $result['parking'][]=$parking;
        }
        foreach($read('resident_card','custom_can_ho',$parent) as $id=>$row)$result['resident_cards'][]=$safe($id,$row)+['local_match'=>collect($data['resident_cards'])->contains(fn($slot)=>$slot['remote_state']==='matched'&&$slot['remote_id']===$id)];
        $result['unavailable']=array_values(array_unique($result['unavailable']));
        return $result;
    }

    /** Import only unassigned local parking asset records, never reassign an existing parking space. */
    public static function importParking(Request $r,int $apartment): array
    {
        $a=Crm::apartment($apartment);
        $client=GlpiClient::configured();$entity=(int)config('minicrm.glpi_entity_id');
        abort_unless(config('minicrm.glpi_asset_types.apartment')===GlpiAssetSchema::TYPES['apartment']&&config('minicrm.glpi_asset_types.parking')===GlpiAssetSchema::TYPES['parking'],409,'glpi_asset_not_matched');
        try{
            $parent=self::compareAsset(self::apartmentSlot($a),$client);
            abort_unless($parent['remote_state']==='matched',409,'glpi_asset_not_matched');
            $rows=$client->linkedAssets(GlpiAssetSchema::TYPES['parking'],'custom_can_ho',$parent['remote_id'],$entity);
        }catch(GlpiApiException){abort(409,'glpi_asset_unavailable');}
        $created=0;$conflicts=0;
        foreach($rows as $remoteId=>$row){
            $code=mb_strtoupper(trim((string)($row['name']??'')));
            if(!preg_match('/\A[A-Z0-9_-]{1,64}\z/',$code)){$conflicts++;continue;}
            try{$match=$client->matchAssetCode(GlpiAssetSchema::TYPES['parking'],$code,$entity);}catch(GlpiApiException){$conflicts++;continue;}
            if($match['state']!=='matched'||$match['id']!==$remoteId||(GlpiAssetSchema::fields('parking',$match['record'])['can_ho']??null)!==$parent['remote_id']){$conflicts++;continue;}
            DB::transaction(function()use($r,$apartment,$a,$code,$remoteId,&$created,&$conflicts){
                $locked=Crm::apartment($apartment,true);
                if($locked->code!==$a->code||$locked->building!==$a->building||$locked->floor!==$a->floor){$conflicts++;return;}
                $existing=Crm::table('parking_spaces')->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])->first();
                if($existing){if((int)$existing->apartment_id!==$apartment)$conflicts++;return;}
                $id=Crm::table('parking_spaces')->insertGetId(['apartment_id'=>$apartment,'code'=>$code,'created_at'=>now(),'updated_at'=>now()]);
                Crm::audit($r,'glpi.parking_imported','apartment',$apartment,['parking_id'=>$id,'glpi_asset_id'=>$remoteId]);$created++;
            });
        }
        return ['created'=>$created,'conflicts'=>$conflicts];
    }

    /** Apply the authoritative bedroom label only after an explicit staff action and capacity checks. */
    public static function applyBedrooms(Request $r,int $apartment): array
    {
        $a=Crm::apartment($apartment);$slot=self::compareAsset(self::apartmentSlot($a),GlpiClient::configured());
        $bedrooms=$slot['glpi_bedrooms']??null;
        abort_unless($slot['remote_state']==='matched'&&in_array($bedrooms,[2,3],true),409,'glpi_asset_not_matched');
        return DB::transaction(function() use($r,$apartment,$a,$bedrooms){
            $locked=Crm::apartment($apartment,true);
            abort_unless($locked->code===$a->code&&$locked->building===$a->building&&$locked->floor===$a->floor,409,'glpi_asset_not_matched');
            abort_if(Crm::occupancy($apartment)>($bedrooms===2?7:10)||CardPolicy::counts($apartment)['used']>($bedrooms===2?4:7),409,'glpi_asset_capacity_conflict');
            if((int)$locked->bedrooms!==$bedrooms||$locked->bedrooms_defaulted){
                Crm::table('apartments')->where('id',$apartment)->update(['bedrooms'=>$bedrooms,'bedrooms_defaulted'=>false,'updated_at'=>now()]);
                Crm::audit($r,'glpi.bedrooms_applied','apartment',$apartment,['previous_bedrooms'=>(int)$locked->bedrooms,'bedrooms'=>$bedrooms]);
            }
            return ['bedrooms'=>$bedrooms];
        });
    }

    public static function compareDepartment(array $department,GlpiClient $client): array
    {
        // The capability is independent of whether the Group lookup succeeds.
        // A failed Group lookup must not leave an active resident falsely pending comparison.
        $supportsMembers=$client->supportsGroupMemberships();
        if(!$supportsMembers){
            foreach($department['members'] as &$member){if($member['effective'])$member['remote_state']='members_unsupported';}
            unset($member);
        }
        try{
            $match=$client->matchAssetCode('Group',$department['code'],(int)config('minicrm.glpi_entity_id'));
            $department['remote_state']=$match['state'];$department['remote_id']=$match['id'];
            if($match['state']!=='matched')return $department;
            if(!$supportsMembers){
                $department['remote_state']='members_unsupported';
                return $department;
            }
            $remote=$client->groupMembers($match['id']);
            $users=User::whereIn('id',array_column($department['members'],'user_id'))->get(['id','bridge_subject'])->keyBy('id');
            foreach($department['members'] as &$member){
                if(!$member['effective'])continue;
                $subject=$users->get($member['user_id'])?->bridge_subject;
                if(!is_string($subject)||!preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/',$subject)){$member['remote_state']='no_account';continue;}
                try{$id=$client->helpdeskRequester('zalo-'.$subject);}catch(GlpiApiException){$member['remote_state']='unavailable';continue;}
                $member['remote_user_id']=$id?:null;
                $member['remote_state']=$id?(collect($remote)->contains(fn($r)=>(int)$r['users_id']===$id)?'in_group':'ready_to_add'):'no_account';
            }
            unset($member);
            $department['remote_member_count']=count($remote);
        }catch(GlpiApiException $e){$department['remote_state']='unavailable';$department['remote_error']=$e->getMessage();}
        return $department;
    }

    /** Explicit staff action after the read-only comparison. No user/group IDs are accepted from the client. */
    public static function addDepartmentMembers(Request $r,int $apartment): array
    {
        abort_unless(config('minicrm.glpi_department_write_enabled'),409,'glpi_department_write_disabled');
        abort_if(strcasecmp(Crm::apartment($apartment)->code,'S2-0-28-dev')===0,409,'glpi_department_write_disabled');
        abort_if(\App\Helpdesk\Demo::enabled(),409,'glpi_department_demo_active');
        $lock=Cache::lock('minicrm-department-'.$apartment,180);
        abort_unless($lock->get(),409,'glpi_department_busy');
        try {
            $client=GlpiClient::configured();
            $view=self::view($apartment);
            if($view['apartment']['glpi_type']===GlpiAssetSchema::TYPES['apartment'])abort_unless(self::compareAsset($view['apartment'],$client)['remote_state']==='matched',409,'glpi_department_not_matched');
            $department=self::compareDepartment($view['department'],$client);
            abort_unless($department['remote_state']==='matched',409,'glpi_department_not_matched');
            $group=(int)$department['remote_id'];$added=0;$failed=0;
            foreach($department['members'] as $member){
                if($member['remote_state']!=='ready_to_add')continue;
                try {
                    DB::transaction(function()use($r,$client,$apartment,$member,$department,$group,&$added){
                        $a=Crm::apartment($apartment,true);
                        // Revalidate local eligibility and identity immediately before any external write.
                        $slot=self::apartmentSlot($a);
                        if($a->code!==$department['local_code']||($slot['lookup_code']??$a->code)!==$department['code']||$slot['remote_state']==='ambiguous' || !Crm::systemActive(true) || !$a->is_active || !Crm::operationalMemberships()->where('id',$member['membership_id'])->where('apartment_id',$apartment)->where('user_id',$member['user_id'])->exists())return;
                        $subject=User::where('id',$member['user_id'])->value('bridge_subject');
                        if(!is_string($subject)||!preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/',$subject))return;
                        $uid=$client->helpdeskRequester('zalo-'.$subject);
                        if(!$uid || $uid!==(int)$member['remote_user_id'])return;
                        $checked=$client->matchAssetCode('Group',$department['code'],(int)config('minicrm.glpi_entity_id'));
                        if($checked['state']!=='matched'||$checked['id']!==$group)return;
                        if(collect($client->groupMembers($group))->contains(fn($row)=>(int)$row['users_id']===$uid))return;
                        $relation=$client->createItem('Group_User',['groups_id'=>$group,'users_id'=>$uid,'is_manager'=>0,'is_userdelegate'=>0,'is_dynamic'=>0]);
                        Crm::audit($r,'glpi.department_member_added','apartment',$apartment,['user_id'=>$member['user_id'],'group_id'=>$group,'glpi_user_id'=>$uid,'relation_id'=>$relation]);
                        $added++;
                    });
                }catch(GlpiApiException){$failed++;break;} // Stop on an uncertain remote write; next comparison reconciles instead of blindly retrying.
            }
            return ['added'=>$added,'failed'=>$failed,'department'=>self::compareDepartment(self::view($apartment)['department'],$client)];
        }finally{$lock->release();}
    }
}
