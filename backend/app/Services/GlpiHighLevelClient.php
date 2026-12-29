<?php

namespace App\Services;

use App\MiniCrm\Services\GlpiAssetSchema;
use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** GLPI High-Level API: OAuth password grant; never falls back to legacy API. */
final class GlpiHighLevelClient
{
    private ?string $token=null;
    private int $expires=0;
    private ?array $spec=null;
    private ?int $apiUser=null;

    public function __construct(private readonly string $base,private readonly array $credentials) {}

    public static function requiredCredentials(): array
    {
        return ['oauth_client_id'=>'GLPI_OAUTH_CLIENT_ID','oauth_client_secret'=>'GLPI_OAUTH_CLIENT_SECRET','oauth_username'=>'GLPI_OAUTH_USERNAME','oauth_password'=>'GLPI_OAUTH_PASSWORD'];
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(15);
    }

    private function authenticate(): string
    {
        if($this->token!==null&&$this->expires>time())return $this->token;
        if(!ServiceConnection::validBaseUrl($this->base,'glpi'))throw new GlpiApiException('GLPI_BASE_URL invalid for High-Level API.',true);
        foreach(self::requiredCredentials() as $key=>$env)if(blank($this->credentials[$key]??null))throw new GlpiApiException('Missing '.$env.' for GLPI OAuth.',true);
        try{
            $response=$this->http()->asForm()->post(rtrim($this->base,'/').'/api.php/token',[
                'grant_type'=>'password','scope'=>'api',
                'client_id'=>$this->credentials['oauth_client_id'],'client_secret'=>$this->credentials['oauth_client_secret'],
                'username'=>$this->credentials['oauth_username'],'password'=>$this->credentials['oauth_password'],
            ]);
        }catch(ConnectionException){throw new GlpiApiException('GLPI OAuth connection failed. Check GLPI_BASE_URL and network.',true);}
        if(!$response->successful())throw new GlpiApiException('GLPI OAuth HTTP '.$response->status().'. Check OAuth client, Password Grant, scope api and service user.',true);
        $token=$response->json('access_token');
        if(!is_string($token)||!preg_match('/\A[\x21-\x7e]{1,16384}\z/',$token)||strcasecmp((string)$response->json('token_type'),'Bearer')!==0)throw new GlpiApiException('Invalid GLPI OAuth token response.',true);
        $this->token=$token;$this->expires=time()+max(1,(int)$response->json('expires_in',3600)-30);
        return $token;
    }

    private function url(string $path): string
    {
        $version=$this->credentials['hl_version']??'3.0';
        if(!preg_match('/\A[23]\.\d+\z/',$version)||!preg_match('~\A/[A-Za-z0-9_./-]+\z~',$path)||str_contains($path,'..'))throw new GlpiApiException('Invalid GLPI High-Level API version or route.',true);
        return rtrim($this->base,'/').'/api.php/v'.$version.$path;
    }

    private function request(string $method,string $path,array $data=[],?int $entity=null): Response
    {
        $profile=(string)($this->credentials['hl_profile_id']??'');
        if($profile!==''&&!preg_match('/\A[1-9][0-9]{0,9}\z/',$profile))throw new GlpiApiException('Invalid GLPI_HL_PROFILE_ID; use an assigned profile ID.',true);
        $client=$this->http()->withToken($this->authenticate());
        // Explicit selection of an already authorized profile; GLPI enforces its assignment.
        if($profile!=='')$client->withHeaders(['GLPI-Profile'=>$profile]);
        if($entity!==null)$client->withHeaders(['GLPI-Entity'=>(string)$entity]);
        try{$response=match($method){'GET'=>$client->get($this->url($path),$data),'POST'=>$client->post($this->url($path),$data),'PATCH'=>$client->patch($this->url($path),$data),'DELETE'=>$client->delete($this->url($path).'?force=false'),default=>throw new GlpiApiException('Unsupported GLPI HL method.',true)};}
        catch(ConnectionException){throw new GlpiApiException('GLPI High-Level API network failure.');}
        if(!$response->successful()){
            // Do not expose raw bodies, titles, details, headers, or OAuth credentials.
            $status=$response->json('status');
            $code=is_string($status)&&preg_match('/\AERROR_[A-Z_]{1,64}\z/',$status)?' '.$status:'';
            $context=$response->status()===403?' (profile '.($profile!==''?$profile:'default').', entity '.($entity!==null?(string)$entity:'default').')':'';
            throw new GlpiApiException('GLPI High-Level '.$method.' '.$path.' HTTP '.$response->status().$code.$context.'. Check API endpoint, profile and entity permissions.',in_array($response->status(),[400,401,403,404,405,422,429],true),$response->status(),$code!==''?$status:null);
        }
        return $response;
    }

    private function read(string $path,array $query=[],?int $entity=null): array
    {
        $data=$this->request('GET',$path,$query,$entity)->json();
        if(!is_array($data))throw new GlpiApiException('Invalid GLPI High-Level JSON.');
        return $data;
    }

    public function check(): void { $this->authenticatedUserId(); }

    public function authenticatedUserId(int $expected=0): int
    {
        if($this->apiUser===null){
            try{$id=$this->id($this->read('/Administration/User/Me')['id']??null)??0;}
            catch(GlpiApiException $e){
                // Some restricted profiles allow User read, but deny the Me endpoint.
                // The OAuth password grant already authenticated this exact configured
                // username. Resolve only that unique, active account with the same
                // bearer token and profile; never use a frontend-supplied user ID.
                if($e->httpStatus!==403||$e->apiCode!=='ERROR_RIGHT_MISSING')throw $e;
                $username=$this->credentials['oauth_username']??null;
                if(!is_string($username)||$username==='')throw $e;
                $id=$this->helpdeskRequester($username);
                if($id<1)throw new GlpiApiException('GLPI OAuth account could not be uniquely verified. Check the configured OAuth username and Users Read permission.',true);
            }
            if($id>0)$this->apiUser=$id;
        }
        $id=$this->apiUser??0;
        if($id<1)throw new GlpiApiException('GLPI OAuth API user ID could not be verified.',true);
        if($expected>0&&$id!==$expected)throw new GlpiApiException("GLPI OAuth user ID {$id} does not match configured approver ID {$expected}. Set MINICRM_GLPI_APPROVER_ID={$id} or 0 to use the authenticated service account (not the GLPI profile ID).",true);
        return $id;
    }

    private function path(string $type): string
    {
        if(in_array($type,GlpiAssetSchema::TYPES,true)){
            $name=substr($type,strrpos($type,'\\')+1,-5); // CanHoAsset -> CanHo
            return '/Assets/Custom/'.$name;
        }
        return match($type){'User'=>'/Administration/User','Group'=>'/Administration/Group','Ticket'=>'/Assistance/Ticket','ITILCategory'=>'/Dropdowns/ITILCategory','Location'=>'/Dropdowns/Location','RequestType'=>'/Dropdowns/RequestType',default=>throw new GlpiApiException('GLPI High-Level API does not expose a verified route for '.$type.'.',true)};
    }

    private function id(mixed $value): ?int
    {
        if(is_array($value))$value=$value['id']??null;
        return (is_int($value)||is_string($value)&&ctype_digit($value))&&(int)$value>=0?(int)$value:null;
    }

    private function project(string $type,array $row): array
    {
        $entity=$this->id($row['entity']??$row['entities_id']??null);
        if($entity!==null)$row['entities_id']=$entity;
        if(array_key_exists('is_deleted',$row))$row['is_deleted']=in_array($row['is_deleted'],[0,'0',false],true)?0:1;
        if(array_key_exists('is_active',$row))$row['is_active']=in_array($row['is_active'],[1,'1',true],true)?1:0;
        elseif(array_key_exists('active',$row))$row['is_active']=in_array($row['active'],[1,'1',true],true)?1:0;
        if($type==='ITILCategory'){
            $row['is_incident']=$row['is_incident_visible']??$row['is_incident']??false;
            $row['is_request']=$row['is_request_visible']??$row['is_request']??false;
        }
        $kind=array_search($type,GlpiAssetSchema::TYPES,true);
        if($kind!==false){
            foreach(GlpiAssetSchema::FIELDS[$kind] as $name=>$fieldType){
                $key='custom_'.$name;
                $value=$row[$key]??$row[$name]??$row['custom_fields'][$key]??$row['custom_fields'][$name]??$row['custom'][$name]??null;
                if($value===null)continue;
                if($fieldType==='relation')$value=$this->id($value);
                elseif($fieldType==='dropdown'&&is_array($value))$value=$value['name']??$value['label']??$value['id']??null;
                $row[$key]=$value;
            }
            // The HL list returns active items by default, where is_deleted is absent.
            $row['is_deleted']??=0;
        }
        if($type==='Ticket'){
            if(is_array($row['status']??null))$row['status']=$row['status']['id']??null;
            if(is_string($row['status']??null)&&!is_numeric($row['status']))$row['status']=match(strtolower($row['status'])){'new'=>1,'processing (assigned)','assigned'=>2,'processing (planned)','planned'=>3,'pending'=>4,'solved'=>5,'closed'=>6,default=>null};
            $row['is_deleted']??=0;
            if(!isset($row['content'])&&isset($row['content_html']))$row['content']=$row['content_html'];
            if(is_array($row['global_validation']??null))$row['global_validation']=$row['global_validation']['id']??null;
        }
        return $row;
    }

    /** A V2/V3 list uses start/limit and a Content-Range, not legacy range. */
    private function page(string $type,int $offset,int $limit,?int $entity=null,?string $filter=null): array
    {
        if($offset<0||$limit<1||$limit>100)throw new GlpiApiException('Invalid High-Level API pagination.',true);
        $query=['start'=>$offset,'limit'=>$limit];if($filter!==null)$query['filter']=$filter;
        $path=$this->path($type);
        $response=$this->request('GET',$path,$query,$entity);
        $rows=$response->json();if(!is_array($rows)||!array_is_list($rows)||count($rows)>$limit)throw new GlpiApiException('Invalid High-Level list response.');
        $result=[];
        foreach($rows as $row){if(!is_array($row)||$this->id($row['id']??null)<1)throw new GlpiApiException('Invalid High-Level item ID.');$result[]=$this->project($type,$row);}
        $next=count($rows)===$limit?$offset+$limit:null;
        if(preg_match('/\A(?:items\s+)?(\d+)-(\d+)\/(\d+)\z/i',trim((string)$response->header('Content-Range')),$range)&&$rows){
            $start=(int)$range[1];$end=(int)$range[2];$total=(int)$range[3];
            $actualEnd=$offset+count($rows)-1;
            // GLPI ResourceAccessor can report end=total instead of total-1
            // when the requested inclusive end equals the total. Accept only
            // this exact terminal-page case, with the complete body confirmed.
            $terminalOffByOne=$response->status()===200&&$end===$total&&$actualEnd===$total-1&&$end===$offset+$limit-1;
            if($start!==$offset||($end!==$actualEnd&&!$terminalOffByOne)||$actualEnd>=$total){
                throw new GlpiApiException("GLPI High-Level pagination mismatch at {$path} (offset {$offset}, limit {$limit}, returned ".count($rows).", range {$start}-{$end}/{$total}).");
            }
            $next=$actualEnd+1<$total?$actualEnd+1:null;
        }
        return ['rows'=>$result,'next'=>$next];
    }

    private function exact(string $value): string { return '"'.str_replace(['\\','"'],['\\\\','\\"'],$value).'"'; }

    public function getItems(string $type,int $start,int $limit): array { return $this->page($type,$start,$limit)['rows']; }
    public function getItem(string $type,int $id): array
    {
        if($id<1)throw new GlpiApiException('Invalid GLPI ID.',true);
        if(in_array($type,GlpiAssetSchema::TYPES,true)){
            $page=$this->page($type,0,2,null,'id=='.$id);
            $rows=array_values(array_filter($page['rows'],fn($r)=>(int)$r['id']===$id));
            if(count($rows)!==1||$page['next']!==null)throw new GlpiApiException('GLPI custom asset ID not uniquely returned.',true);
            return $rows[0];
        }
        $row=$this->project($type,$this->read($this->path($type).'/'.$id));
        if((int)($row['id']??0)!==$id)throw new GlpiApiException('High-Level item ID mismatch.');
        return $row;
    }

    public function apartmentAssetPage(string $type,int $offset,int $limit): array
    {
        if($type!==GlpiAssetSchema::TYPES['apartment'])throw new GlpiApiException('Invalid apartment asset type.',true);
        $p=$this->page($type,$offset,$limit,(int)config('minicrm.glpi_entity_id'));
        return ['rows'=>array_map(fn($row)=>['raw'=>$row,'labels'=>$row],$p['rows']),'next'=>$p['next']];
    }

    public function assetById(string $type,int $id,int $entity): array
    {
        $page=$this->page($type,0,2,$entity,'id=='.$id);
        $rows=array_values(array_filter($page['rows'],fn($row)=>(int)$row['id']===$id&&isset($row['entities_id'])&&(int)$row['entities_id']===$entity&&(int)($row['is_deleted']??0)===0));
        if(count($rows)!==1||$page['next']!==null)return ['state'=>'not_found','id'=>null];
        return ['state'=>'matched','id'=>$id,'record'=>$rows[0]];
    }

    public function matchAssetCode(string $type,string $code,int $entity): array
    {
        $p=$this->page($type,0,50,$entity,'name=='.$this->exact($code));
        $matches=array_values(array_filter($p['rows'],fn($row)=>isset($row['entities_id'])&&(int)$row['entities_id']===$entity&&strcasecmp(trim((string)($row['name']??'')),trim($code))===0&&(int)($row['is_deleted']??0)===0));
        if($p['next']!==null||count($matches)>1)return ['state'=>'ambiguous','id'=>null];
        if(!$matches)return ['state'=>'not_found','id'=>null];
        return ['state'=>'matched','id'=>(int)$matches[0]['id'],'record'=>$matches[0]];
    }

    public function linkedAssets(string $type,string $field,int $parent,int $entity): array
    {
        if(!in_array($type,GlpiAssetSchema::TYPES,true)||!in_array($field,['custom_can_ho','custom_o_xe'],true)||$parent<1)throw new GlpiApiException('Invalid GLPI asset relation.',true);
        // Don't assume the server accepts filtering on dynamic custom fields: scan scoped pages and compare actual IDs.
        $result=[];$offset=0;
        do{$p=$this->page($type,$offset,100,$entity);foreach($p['rows'] as $row)if(isset($row['entities_id'])&&(int)$row['entities_id']===$entity&&(int)($row['is_deleted']??0)===0&&($row[$field]??null)===$parent)$result[(int)$row['id']]=$row;$offset=$p['next'];if($offset!==null&&$offset>20000)throw new GlpiApiException('GLPI custom relation scan exceeds safe limit.');}while($offset!==null);
        return $result;
    }

    public function helpdeskRequester(string $username): int
    {
        // The High-Level User schema exposes username (GLPI database name is legacy-only).
        $p=$this->page('User',0,50,null,'username=='.$this->exact($username));
        $matches=array_values(array_filter($p['rows'],fn($r)=>($r['username']??null)===$username&&(int)($r['is_active']??0)===1&&(int)($r['is_deleted']??0)===0));
        return $p['next']===null&&count($matches)===1?(int)$matches[0]['id']:0;
    }

    public function findTicketByTitle(string $title,int $entity): ?int
    {
        $p=$this->page('Ticket',0,50,$entity,'name=='.$this->exact($title));
        $matches=array_values(array_filter($p['rows'],fn($r)=>($r['name']??null)===$title&&isset($r['entities_id'])&&(int)$r['entities_id']===$entity));
        return $p['next']===null&&count($matches)===1?(int)$matches[0]['id']:null;
    }

    /** Read the deployment's actual OpenAPI contract. Do not assume an upstream PR is installed. */
    private function spec(): array
    {
        if($this->spec!==null)return $this->spec;
        $spec=$this->read('/doc.json');
        if(!is_array($spec['paths']??null))throw new GlpiApiException('GLPI High-Level OpenAPI document unavailable; cannot safely verify write capabilities.',true);
        return $this->spec=$spec;
    }

    private function operation(string $suffix,string $method): ?array
    {
        foreach($this->spec()['paths'] as $path=>$ops){
            if(preg_replace('/\{[^}]+\}/','{}',rtrim($path,'/'))===$suffix&&is_array($ops[$method]??null))return $ops[$method];
        }
        return null;
    }

    private function props(array $op): array
    {
        $schema=$op['requestBody']['content']['application/json']['schema']??[];
        for($i=0;$i<5&&isset($schema['$ref']);$i++){$ref=$schema['$ref'];if(!str_starts_with($ref,'#/components/schemas/'))return [];$schema=$this->spec()['components']['schemas'][substr($ref,21)]??[];}
        return $schema['properties']??[];
    }

    public function supportsTicketAssetLinks(): bool
    {
        $op=$this->operation('/Assistance/Ticket/{}/Item','post');
        if($op===null||$this->operation('/Assistance/Ticket/{}/Item','get')===null)return false;
        $props=$this->props($op);
        return isset($props['itemtype'],$props['items_id'])&&!($props['itemtype']['readOnly']??false)&&!($props['items_id']['readOnly']??false);
    }

    public function assertTicketCapabilities(int $requester,?int $asset,bool $approval=false): void
    {
        if($asset!==null){
            $op=$this->operation('/Assistance/Ticket/{}/Item','post');
            if($op===null||$this->operation('/Assistance/Ticket/{}/Item','get')===null)throw new GlpiApiException('GLPI High-Level API has no Ticket associated-item endpoint. Asset ticket remains queued; GLPI needs a version exposing this route.',true);
            $props=$this->props($op);
            if(!isset($props['itemtype'],$props['items_id']))throw new GlpiApiException('GLPI High-Level ticket asset payload is not supported by this adapter.',true);
        }
        if($approval)throw new GlpiApiException('GLPI High-Level ticket approval route is not verified; request remains queued.',true);
        if($requester<1)throw new GlpiApiException('Invalid GLPI requester.',true);
        if($requester!==$this->authenticatedUserId()){
            $op=$this->operation('/Assistance/Ticket/{}/TeamMember','post');
            $props=$op?$this->props($op):[];
            if($op===null||$this->operation('/Assistance/Ticket/{}/TeamMember','get')===null||!isset($props['type'],$props['id'],$props['role'])||($props['id']['readOnly']??false))throw new GlpiApiException('GLPI High-Level requester assignment is not verified; ticket remains queued rather than assigning the service account.',true);
        }
        if(!$this->operation('/Assistance/Ticket','post'))throw new GlpiApiException('GLPI High-Level ticket create endpoint unavailable.',true);
    }

    public function ticketFormFields(int $impact,?string $tower,string $reference,int $entity,string $openingDate): array
    {
        $props=$this->props($this->operation('/Assistance/Ticket','post')??[]);
        $writable=fn($field)=>isset($props[$field])&&!($props[$field]['readOnly']??false);
        $fields=[];
        if($writable('impact'))$fields['impact']=$impact;
        if($writable('external_id'))$fields['external_id']=$reference;
        if($writable('date'))$fields['date']=$openingDate;
        // Location and request source are optional metadata. Never guess IDs or
        // block the resident's ticket if the dropdown is unavailable or ambiguous.
        if($tower&&$writable('location')&&$this->operation('/Dropdowns/Location','get')!==null){
            try{
                $page=$this->page('Location',0,50,$entity,'name=='.$this->exact($tower));
                $rows=array_values(array_filter($page['rows'],fn($r)=>($r['name']??null)===$tower&&isset($r['entities_id'])&&(int)$r['entities_id']===$entity));
                if($page['next']===null&&count($rows)===1)$fields['locations_id']=(int)$rows[0]['id'];
            }catch(GlpiApiException $e){report($e);}
        }
        if($writable('request_type')&&$this->operation('/Dropdowns/RequestType','get')!==null){
            try{
                $page=$this->page('RequestType',0,50,$entity,'name=='.$this->exact('Helpdesk'));
                $rows=array_values(array_filter($page['rows'],fn($r)=>($r['name']??null)==='Helpdesk'&&(int)($r['is_active']??0)===1&&in_array($r['is_visible_ticket']??false,[true,1,'1'],true)));
                if($page['next']===null&&count($rows)===1)$fields['requesttypes_id']=(int)$rows[0]['id'];
            }catch(GlpiApiException $e){report($e);}
        }
        return $fields;
    }

    public function createItem(string $type,array $input): int
    {
        if($type==='ITILFollowup'){
            if(($input['itemtype']??null)!=='Ticket'||(int)($input['items_id']??0)<1||($input['is_private']??null)!==0)throw new GlpiApiException('Invalid public GLPI followup.',true);
            if(!$this->operation('/Assistance/Ticket/{}/Timeline/Followup','post'))throw new GlpiApiException('GLPI High-Level followup endpoint unavailable.',true);
            $response=$this->request('POST','/Assistance/Ticket/'.(int)$input['items_id'].'/Timeline/Followup',['content'=>$input['content'],'is_private'=>false]);
            $id=$this->id($response->json('id'));if(!$id)throw new GlpiApiException('GLPI High-Level followup ID not confirmed.');return $id;
        }
        if($type!=='Ticket')throw new GlpiApiException('GLPI High-Level create '.$type.' is not verified.',true);
        $this->assertTicketCapabilities((int)($input['_users_id_requester']??0),null);
        $props=$this->props($this->operation('/Assistance/Ticket','post')??[]);
        $contentKey=isset($props['content_html'])?'content_html':'content';
        $payload=['name'=>$input['name'],$contentKey=>$input['content'],'entity'=>(int)$input['entities_id'],'type'=>(int)$input['type']];
        if(isset($input['urgency']))$payload['urgency']=(int)$input['urgency'];
        if(isset($input['impact']))$payload['impact']=(int)$input['impact'];
        if(isset($input['external_id']))$payload['external_id']=(string)$input['external_id'];
        if(isset($input['date']))$payload['date']=(string)$input['date'];
        foreach(['locations_id'=>'location','requesttypes_id'=>'request_type'] as $key=>$field){
            if(!empty($input[$key]))$payload[$field]=($props[$field]['type']??null)==='object'?['id'=>(int)$input[$key]]:(int)$input[$key];
        }
        if(!empty($input['itilcategories_id'])){
            $category=(int)$input['itilcategories_id'];
            // GLPI 3.0's live Ticket schema describes category as an object with an ID.
            $payload['category']=($props['category']['type']??null)==='object'?['id'=>$category]:$category;
        }
        foreach($payload as $field=>$value)if(!isset($props[$field])||($props[$field]['readOnly']??false))throw new GlpiApiException('GLPI High-Level ticket schema lacks writable '.$field.'.',true);
        $response=$this->request('POST','/Assistance/Ticket',$payload,(int)$input['entities_id']);
        $id=$this->id($response->json('id'));if(!$id)throw new GlpiApiException('GLPI High-Level create ticket ID not confirmed.');
        return $id;
    }

    public function ensureTicketApartment(int $ticket,int $asset): void
    {
        $this->ensureTicketAsset($ticket,'apartment',$asset);
    }

    public function ensureTicketAsset(int $ticket,string $kind,int $asset): void
    {
        $type=GlpiAssetSchema::TYPES[$kind]??null;
        if(!$type||$ticket<1||$asset<1)throw new GlpiApiException('Invalid GLPI ticket asset.');
        $lock=\Illuminate\Support\Facades\Cache::lock('glpi-hl-ticket-apartment-'.$ticket,90);
        if(!$lock->get())throw new GlpiApiException('GLPI ticket asset sync busy.');
        try{
            $this->assertTicketCapabilities($this->authenticatedUserId(),$asset);
            $path='/Assistance/Ticket/'.$ticket.'/Item';
            $rows=$this->read($path);if(!array_is_list($rows)||count($rows)>=100)throw new GlpiApiException('Incomplete GLPI ticket associated items.');
            $found=fn($r)=>($r['itemtype']??null)===$type&&$this->id($r['items_id']??null)===$asset;
            if(collect($rows)->contains($found))return;
            if(collect($rows)->contains(fn($r)=>($r['itemtype']??null)===$type))throw new GlpiApiException('Conflicting GLPI ticket asset.');
            $this->request('POST',$path,['itemtype'=>$type,'items_id'=>$asset]);
            if(!collect($this->read($path))->contains($found))throw new GlpiApiException('GLPI ticket asset link was not confirmed.');
        }finally{$lock->release();}
    }

    private function hasRequester(array $team,int $requester): bool
    {
        return collect($team)->contains(function($r)use($requester){
            if(!is_array($r)||strcasecmp((string)($r['role']??''),'requester')!==0)return false;
            // The Ticket schema also documents a nested UserTeamMember, whose
            // outer id is a relation id, not necessarily the actor ID.
            if(($r['_type']??null)==='UserTeamMember')return $this->id($r['user']??null)===$requester;
            // GLPI getCleanTeam sets id to the actor/resource ID.
            return strcasecmp((string)($r['type']??''),'User')===0&&$this->id($r['items_id']??$r['user']??$r['actor']??$r['id']??null)===$requester;
        });
    }

    public function ensureTicketRequester(int $ticket,int $requester,int $entity,string $title): void
    {
        $lock=\Illuminate\Support\Facades\Cache::lock('glpi-hl-requester-'.$ticket,90);
        if(!$lock->get())throw new GlpiApiException('GLPI requester sync busy.');
        try{
            $row=$this->project('Ticket',$this->read('/Assistance/Ticket/'.$ticket,[],$entity));
            if((int)($row['id']??0)!==$ticket||($row['name']??null)!==$title||!isset($row['entities_id'])||(int)$row['entities_id']!==$entity||(int)($row['is_deleted']??0)!==0)throw new GlpiApiException('GLPI ticket identity mismatch.');
            $path='/Assistance/Ticket/'.$ticket.'/TeamMember';
            if($this->hasRequester($this->read($path,[],$entity),$requester))return;
            $op=$this->operation('/Assistance/Ticket/{}/TeamMember','post');$props=$op?$this->props($op):[];
            if(!isset($props['type'],$props['id'],$props['role'])||($props['id']['readOnly']??false))throw new GlpiApiException('GLPI TeamMember requester assignment unavailable.');
            $this->request('POST',$path,['type'=>'User','id'=>$requester,'role'=>'requester'],$entity);
            if(!$this->hasRequester($this->read($path,[],$entity),$requester))throw new GlpiApiException('GLPI requester relation was not confirmed.');
        }finally{$lock->release();}
    }

    public function helpdeskSnapshot(int $id,int $requester,int $entity,bool $timeline): ?array
    {
        $ticket=$this->project('Ticket',$this->read('/Assistance/Ticket/'.$id,[],$entity));
        if((int)($ticket['id']??0)!==$id||!isset($ticket['entities_id'])||(int)$ticket['entities_id']!==$entity||(int)($ticket['is_deleted']??0)!==0)return null;
        $team=$this->read('/Assistance/Ticket/'.$id.'/TeamMember',[],$entity);
        if(!$this->hasRequester($team,$requester))return null;
        $followups=[];
        if($timeline){
            $rows=$this->read('/Assistance/Ticket/'.$id.'/Timeline',[],$entity);
            foreach($rows as $row){
                $f=$row['item']??null;
                if(($row['type']??null)==='Followup'&&is_array($f)&&($f['itemtype']??null)==='Ticket'&&(int)($f['items_id']??0)===$id&&array_key_exists('is_private',$f)&&in_array($f['is_private'],[false,0,'0'],true))$followups[]=$f;
            }
        }
        return ['ticket'=>$ticket,'followups'=>$followups];
    }

    /** GLPI HL deleteBySchema uses force=false for trash. Require the live contract to advertise it. */
    public function trashTicket(int $id,string $title,int $entity,?int $requester=null): void
    {
        if($id<1)throw new GlpiApiException('Invalid ticket ID.',true);
        $op=$this->operation('/Assistance/Ticket/{}','delete');
        $parameters=$op['parameters']??[];
        if(!$op||!collect($parameters)->contains(fn($p)=>($p['name']??null)==='force'&&($p['in']??null)==='query'&&($p['schema']['type']??null)==='boolean'))throw new GlpiApiException('GLPI High-Level ticket trash endpoint (force=false) is unavailable.',true);
        $path='/Assistance/Ticket/'.$id;
        $ticket=$this->project('Ticket',$this->read($path,[],$entity));
        if((int)($ticket['id']??0)!==$id||($ticket['name']??null)!==$title||!isset($ticket['entities_id'])||(int)$ticket['entities_id']!==$entity)throw new GlpiApiException('GLPI ticket identity mismatch.',true);
        if($requester!==null&&!$this->hasRequester($this->read($path.'/TeamMember',[],$entity),$requester))throw new GlpiApiException('GLPI requester mismatch.',true);
        if((int)$ticket['is_deleted']===1)return;
        $response=$this->request('DELETE',$path,[],$entity);
        if($response->status()!==204)throw new GlpiApiException('GLPI did not confirm ticket trash.');
    }

    public function updateItem(string $type,int $id,array $input,?int $entity=null): void
    {
        if($type!=='Ticket'||$id<1)throw new GlpiApiException('GLPI High-Level update is not verified.',true);
        $fields=array_intersect_key($input,array_flip(['content','status','global_validation']));
        if(count($fields)!==count($input))throw new GlpiApiException('Unsupported GLPI High-Level ticket fields.',true);
        $op=$this->operation('/Assistance/Ticket/{}','patch');
        if(!$op)throw new GlpiApiException('GLPI High-Level ticket update endpoint unavailable.',true);
        $props=$this->props($op);
        if(isset($fields['content'])&&isset($props['content_html'])){$fields['content_html']=$fields['content'];unset($fields['content']);}
        foreach($fields as $field=>$value)if(!isset($props[$field])||($props[$field]['readOnly']??false))throw new GlpiApiException('GLPI High-Level ticket update schema lacks '.$field.'.',true);
        $this->request('PATCH','/Assistance/Ticket/'.$id,$fields,$entity);
    }

    public function verifyServiceTicket(int $id,string $title,int $entity,?int $status=null): void
    {
        $ticket=$this->project('Ticket',$this->read('/Assistance/Ticket/'.$id,[],$entity));
        if((int)($ticket['id']??0)!==$id||($ticket['name']??null)!==$title||!isset($ticket['entities_id'])||(int)$ticket['entities_id']!==$entity||(int)$ticket['is_deleted']!==0)throw new GlpiApiException('GLPI service ticket identity mismatch.');
        if($status!==null&&(int)($ticket['status']??0)!==$status)throw new GlpiApiException('GLPI service ticket status update not confirmed.');
    }
}
