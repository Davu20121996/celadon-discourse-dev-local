<?php

namespace App\Services;

use App\Models\ServiceConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * GLPI REST API V1, server-side only. Never forwards tokens to the Mini App.
 * Each operation opens and closes its own session.
 */
final class GlpiClient
{
    private ?GlpiHighLevelClient $highLevel=null;

    public function __construct(private readonly string $baseUrl, private readonly array $credentials)
    {
        if(($credentials['api_version']??'v1')==='v2')$this->highLevel=new GlpiHighLevelClient($baseUrl,$credentials);
        elseif(($credentials['api_version']??'v1')!=='v1')throw new GlpiApiException('GLPI_API_VERSION must be v1 or v2.',true);
    }

    public function assertTicketCapabilities(int $requester,?int $asset,bool $approval=false): void
    {
        $this->highLevel?->assertTicketCapabilities($requester,$asset,$approval);
    }

    public function supportsTicketAssetLinks(): bool
    {
        return $this->highLevel?->supportsTicketAssetLinks()??true;
    }

    /** Resolve only server-derived form data; no resident-supplied GLPI IDs. */
    public function ticketFormFields(int $impact,?string $tower,string $reference,int $entity,string $openingDate): array
    {
        return $this->highLevel?->ticketFormFields($impact,$tower,$reference,$entity,$openingDate)??['impact'=>$impact];
    }

    public function usesHighLevelApi(): bool { return $this->highLevel!==null; }

    public function verifyServiceTicket(int $id,string $title,int $entity,?int $status=null): void
    {
        if(!$this->highLevel)throw new GlpiApiException('GLPI High-Level service ticket mode requires the High-Level API.');
        $this->highLevel->verifyServiceTicket($id,$title,$entity,$status);
    }

    /** The current High-Level contract exposes Group records, not Group_User. */
    public function supportsGroupMemberships(): bool
    {
        return $this->highLevel === null;
    }


    public function ensureTicketRequester(int $ticket,int $requester,int $entity,string $title): void
    {
        $this->highLevel?->ensureTicketRequester($ticket,$requester,$entity,$title);
    }

    public static function configured(): self
    {
        $settings = ServiceConnection::settings('glpi');

        return new self($settings['base_url'], $settings['credentials']);
    }

    public function check(): void
    {
        if($this->highLevel){$this->highLevel->check();return;}
        $this->withSession(fn (PendingRequest $client) => null);
    }

    /** Move a verified MiniCRM ticket to GLPI Trash; never purge any item. */
    public function trashTicket(int $id,string $title,int $entity,?int $requester=null): void
    {
        if($this->highLevel){$this->highLevel->trashTicket($id,$title,$entity,$requester);return;}
        if($id<1)throw new GlpiApiException('Invalid ticket ID.');
        $this->withSession(function(PendingRequest $client)use($id,$title,$entity,$requester){
            $path='Ticket/'.$id;$row=$this->read($client,$path);
            if(($row['name']??null)!==$title||!isset($row['entities_id'])||(int)$row['entities_id']!==$entity||!array_key_exists('is_deleted',$row))throw new GlpiApiException('GLPI ticket identity mismatch.');
            if((int)$row['is_deleted']===1)return; // a previous successful trash can be reconciled safely
            if($requester!==null){
                $actors=$this->read($client,$path.'/Ticket_User',['range'=>'0-99']);
                if(!collect($actors)->contains(fn($a)=>is_array($a)&&(int)($a['tickets_id']??0)===$id&&(int)($a['users_id']??0)===$requester&&(int)($a['type']??0)===1))throw new GlpiApiException('GLPI requester mismatch.');
            }
            $response=$client->delete($this->url($path).'?force_purge=0');
            $this->ensureSuccess($response,'GLPI trash ticket');
            if($response->status()!==204)throw new GlpiApiException('GLPI did not confirm ticket trash.');
        });
    }

    public function getItem(string $type, int $id): array
    {
        if($this->highLevel){return $this->highLevel->getItem($type,$id);}
        $this->validateType($type);
        if ($id < 1) throw new GlpiApiException('ID GLPI không hợp lệ.');

        return $this->withSession(fn (PendingRequest $client) => $this->read($client, $type.'/'.$id));
    }

    public function getItems(string $type, int $start = 0, int $limit = 50): array
    {
        if($this->highLevel){return $this->highLevel->getItems($type,$start,$limit);}
        $this->validateType($type);
        if ($start < 0 || $limit < 1 || $limit > 100) throw new GlpiApiException('Phạm vi dữ liệu GLPI không hợp lệ.');

        return $this->withSession(fn (PendingRequest $client) => $this->read($client, $type, ['range'=>$start.'-'.($start+$limit-1)]));
    }

    public function createItem(string $type, array $input): int
    {
        if($this->highLevel){return $this->highLevel->createItem($type,$input);}
        $this->validateType($type);
        $attempted = false;
        try {
            return $this->withSession(function (PendingRequest $client) use ($type, $input, &$attempted) {
                $attempted = true;
                $response = $client->post($this->url($type), ['input'=>$input]);
                $this->ensureSuccess($response, 'GLPI create '.$type);
                $id = (int) $response->json('id');
                if ($id < 1) throw new GlpiApiException('GLPI did not return an item ID.');
                return $id;
            }, true);
        } catch (GlpiApiException $error) {
            if (!$attempted) throw new GlpiApiException($error->getMessage(), true);
            throw $error;
        }
    }

    /** Read-only recovery: an empty result never proves a ticket was not created. */
    public function findTicketByTitle(string $title, int $entityId): ?int
    {
        if($this->highLevel){return $this->highLevel->findTicketByTitle($title,$entityId);}
        return $this->withSession(function (PendingRequest $client) use ($title, $entityId) {
            $result = $this->read($client, 'search/Ticket', [
                'criteria'=>[['field'=>1,'searchtype'=>'contains','value'=>$title]],
                'forcedisplay'=>[1,2], 'range'=>'0-49',
            ]);
            $data = $result['data'] ?? [];
            if (!is_array($data) || !isset($result['totalcount']) || (int)$result['totalcount'] > count($data)) return null;
            $matches = [];
            foreach ($data as $candidate) {
                $id = (int)($candidate[2] ?? 0);
                if ($id < 1) return null;
                $ticket = $this->read($client, 'Ticket/'.$id);
                if (($ticket['name'] ?? '') === $title && isset($ticket['entities_id']) && (int)$ticket['entities_id'] === $entityId) $matches[$id] = $id;
            }
            return count($matches) === 1 ? reset($matches) : null;
        });
    }

    /** Resolve only an exact, active, provisioned SSO username. */
    public function helpdeskRequester(string $username): int
    {
        if($this->highLevel){return $this->highLevel->helpdeskRequester($username);}
        return $this->withSession(function (PendingRequest $client) use ($username) {
            $result = $this->read($client, 'search/User', [
                'criteria'=>[['field'=>1,'searchtype'=>'equals','value'=>$username]],
                'forcedisplay'=>[1,2], 'range'=>'0-49',
            ]);
            $data = $result['data'] ?? [];
            if (!is_array($data) || !isset($result['totalcount']) || (int)$result['totalcount'] !== count($data)) return 0;
            $matches = [];
            foreach ($data as $candidate) {
                $id = (int)($candidate[2] ?? 0);
                if ($id < 1) continue;
                $user = $this->read($client, 'User/'.$id);
                if (($user['name'] ?? '') === $username && (int)($user['is_active'] ?? 0) === 1 && (int)($user['is_deleted'] ?? 0) === 0) $matches[$id] = $id;
            }
            return count($matches) === 1 ? reset($matches) : 0;
        });
    }

    /** Exact name and entity match; multiple candidates are never silently selected. */
    public function matchAssetCode(string $type,string $code,int $entity): array
    {
        if($this->highLevel){return $this->highLevel->matchAssetCode($type,$code,$entity);}
        // Custom GLPI itemtypes may be PHP-qualified names. Only accept a class
        // name, configured on the server; never an arbitrary URL or path.
        if (!preg_match('/\A[A-Za-z][A-Za-z0-9_]*(?:\\\\[A-Za-z][A-Za-z0-9_]*)*\z/',$type) || strlen($type)>160) throw new GlpiApiException('Invalid GLPI itemtype.');
        $endpoint=rawurlencode($type);
        return $this->withSession(function(PendingRequest $client)use($endpoint,$code,$entity){
            $result=$this->read($client,'search/'.$endpoint,['criteria'=>[['field'=>1,'searchtype'=>'contains','value'=>$code]],'forcedisplay'=>[1,2],'range'=>'0-49']);
            $data=$result['data']??[];
            if (!is_array($data)||!isset($result['totalcount'])||(int)$result['totalcount']!==count($data)) return ['state'=>'ambiguous','id'=>null];
            $matches=[];
            foreach($data as $candidate){
                $id=(int)($candidate[2]??0);
                if($id<1) return ['state'=>'ambiguous','id'=>null];
                $row=$this->read($client,$endpoint.'/'.$id);
                if(isset($row['entities_id']) && (int)$row['entities_id']===$entity && mb_strtolower(trim((string)($row['name']??'')))===mb_strtolower(trim($code)) && (int)($row['is_deleted']??0)===0) $matches[$id]=$row;
            }
            return count($matches)===1?['state'=>'matched','id'=>array_key_first($matches),'record'=>reset($matches)]:['state'=>count($matches)>1?'ambiguous':'not_found','id'=>null];
        });
    }

    /** Page through custom assets without a separate API session per apartment. */
    public function apartmentAssetPage(string $type,int $offset,int $limit=50): array
    {
        if($this->highLevel){return $this->highLevel->apartmentAssetPage($type,$offset,$limit);}
        if ($type!==\App\MiniCrm\Services\GlpiAssetSchema::TYPES['apartment'] || $offset<0 || $limit<1 || $limit>100) throw new GlpiApiException('Invalid GLPI apartment page.');
        return $this->withSession(function(PendingRequest $client)use($type,$offset,$limit){
            $endpoint=rawurlencode($type);
            $query=['range'=>$offset.'-'.($offset+$limit-1),'sort'=>'id','order'=>'ASC'];
            $response=$client->get($this->url($endpoint),$query);
            $this->ensureSuccess($response,'GLPI apartment list');
            $raw=$response->json();
            if(!is_array($raw)||!array_is_list($raw)||count($raw)>$limit)throw new GlpiApiException('Invalid GLPI apartment list.');
            if(!$raw)return ['rows'=>[],'next'=>null];
            $expanded=$this->read($client,$endpoint,$query+['expand_dropdowns'=>true]);
            $labels=[];
            foreach($expanded as $row)if(is_array($row)&&isset($row['id']))$labels[(int)$row['id']]=$row;
            $rows=[];
            foreach($raw as $row){
                if(!is_array($row)||!isset($row['id'])||(int)$row['id']<1)throw new GlpiApiException('Invalid GLPI apartment ID.');
                $id=(int)$row['id'];
                $label=$labels[$id]??[];
                if(($label['name']??null)!==($row['name']??null))throw new GlpiApiException('GLPI apartment list changed; retry import.');
                $rows[]=['raw'=>$row,'labels'=>$label];
            }
            $next=count($raw)===$limit?$offset+$limit:null;
            if(preg_match('/(?:items\s+)?(\d+)-(\d+)\/(\d+)/i',(string)$response->header('Content-Range'),$range)){
                if((int)$range[1]!==$offset||(int)$range[2]!==$offset+count($raw)-1)throw new GlpiApiException('GLPI apartment pagination mismatch.');
                $next=(int)$range[2]+1<(int)$range[3]?(int)$range[2]+1:null;
            }
            return ['rows'=>$rows,'next'=>$next];
        });
    }

    /** Link the verified asset to a ticket as a real GLPI associated item. */
    public function ensureTicketApartment(int $ticket,int $asset): void
    {
        $this->ensureTicketAsset($ticket,'apartment',$asset);
    }

    public function ensureTicketAsset(int $ticket,string $kind,int $asset): void
    {
        $type=\App\MiniCrm\Services\GlpiAssetSchema::TYPES[$kind]??null;
        if($ticket<1||$asset<1||!$type)throw new GlpiApiException('Invalid GLPI ticket asset.');
        if($this->highLevel){$this->highLevel->ensureTicketAsset($ticket,$kind,$asset);return;}
        $lock=\Illuminate\Support\Facades\Cache::lock('glpi-ticket-apartment-'.$ticket,90);
        if(!$lock->get())throw new GlpiApiException('GLPI asset link busy.');
        try{
            $this->withSession(function(PendingRequest $client)use($ticket,$asset,$type){
                $path='Ticket/'.$ticket.'/Item_Ticket';
                $linked=fn(array $rows)=>collect($rows)->contains(fn($row)=>is_array($row)&&(int)($row['tickets_id']??0)===$ticket&&($row['itemtype']??null)===$type&&(int)($row['items_id']??0)===$asset);
                $rows=$this->read($client,$path,['range'=>'0-99']);
                if($linked($rows))return;
                if(count($rows)>=100||collect($rows)->contains(fn($row)=>($row['itemtype']??null)===$type))throw new GlpiApiException('GLPI ticket has conflicting or incomplete asset associations.');
                $response=$client->post($this->url('Item_Ticket'),['input'=>['tickets_id'=>$ticket,'itemtype'=>$type,'items_id'=>$asset]]);
                $this->ensureSuccess($response,'GLPI link ticket asset');
                if(!$linked($this->read($client,$path,['range'=>'0-99'])))throw new GlpiApiException('GLPI asset link not confirmed.');
            });
        }finally{$lock->release();}
    }

    /** Read an explicitly selected asset without relying on deployment-specific search option IDs. */
    public function assetById(string $type,int $id,int $entity): array
    {
        if($this->highLevel){return $this->highLevel->assetById($type,$id,$entity);}
        if (!preg_match('/\A[A-Za-z][A-Za-z0-9_]*(?:\\\\[A-Za-z][A-Za-z0-9_]*)*\z/',$type) || $id<1) throw new GlpiApiException('Invalid GLPI asset.');
        return $this->withSession(function(PendingRequest $client)use($type,$id,$entity){
            $row=$this->read($client,rawurlencode($type).'/'.$id);
            if((int)($row['id']??0)!==$id || !isset($row['entities_id']) || (int)$row['entities_id']!==$entity || (int)($row['is_deleted']??0)!==0)
                return ['state'=>'not_found','id'=>null];
            return ['state'=>'matched','id'=>$id,'record'=>$row];
        });
    }

    /** Resolve a known asset only; expanded dropdown labels are display data, never relationship IDs. */
    public function assetLabels(string $type,int $id): array
    {
        if($this->highLevel){$match=$this->highLevel->assetById($type,$id,(int)config('minicrm.glpi_entity_id'));if($match['state']!=='matched')throw new GlpiApiException('GLPI asset labels unavailable.');return $match['record'];}
        if (!preg_match('/\A[A-Za-z][A-Za-z0-9_]*(?:\\\\[A-Za-z][A-Za-z0-9_]*)*\z/',$type) || $id<1) throw new GlpiApiException('Invalid GLPI asset.');
        return $this->withSession(fn(PendingRequest $client)=>$this->read($client,rawurlencode($type).'/'.$id,['expand_dropdowns'=>true]));
    }

    /** Read children by the configured relationship, then verify the raw parent ID and entity.
     * Search option IDs are installation-specific; resolve them from GLPI, never hard-code them.
     */
    public function linkedAssets(string $type,string $field,int $parent,int $entity): array
    {
        if($this->highLevel){return $this->highLevel->linkedAssets($type,$field,$parent,$entity);}
        if (!preg_match('/\A[A-Za-z][A-Za-z0-9_]*(?:\\\\[A-Za-z][A-Za-z0-9_]*)*\z/',$type)||!in_array($field,['custom_can_ho','custom_o_xe'],true)||$parent<1)throw new GlpiApiException('Invalid GLPI relation.');
        $endpoint=rawurlencode($type);
        return $this->withSession(function(PendingRequest $client) use($endpoint,$field,$parent,$entity){
            // Query the API's current itemtype-specific search schema.
            $options=$this->read($client,'listSearchOptions/'.$endpoint);
            $ids=[];
            foreach($options as $id=>$option)if(ctype_digit((string)$id)&&is_array($option)&&($option['field']??null)===$field)$ids[]=(int)$id;
            if(!$ids){
                $label=$field==='custom_can_ho'?'Căn hộ':'Ô xe';
                foreach($options as $id=>$option)if(ctype_digit((string)$id)&&is_array($option)&&($option['name']??null)===$label)$ids[]=(int)$id;
            }
            if(count($ids)!==1)throw new GlpiApiException('GLPI relation search option not available.');
            $result=$this->read($client,'search/'.$endpoint,['criteria'=>[['field'=>$ids[0],'searchtype'=>'equals','value'=>$parent]],'forcedisplay'=>[2],'range'=>'0-99']);
            $data=$result['data']??[];
            if(!is_array($data)||!isset($result['totalcount'])||(int)$result['totalcount']!==count($data)||count($data)>100)throw new GlpiApiException('Incomplete GLPI relation results.');
            $rows=[];
            foreach($data as $candidate){
                $id=(int)($candidate[2]??0);
                if($id<1)throw new GlpiApiException('Invalid GLPI asset result.');
                $row=$this->read($client,$endpoint.'/'.$id);
                if(!isset($row['entities_id'])||(int)$row['entities_id']!==$entity||(int)($row['is_deleted']??0)!==0)continue;
                $relation=$row[$field]??null;
                if((is_int($relation)||is_string($relation)&&ctype_digit($relation))&&(int)$relation===$parent)$rows[$id]=$row;
            }
            return $rows;
        });
    }

    /** Read the group membership relation, not the users from another entity. */
    public function groupMembers(int $group): array
    {
        if($this->highLevel){throw new GlpiApiException('GLPI High-Level group membership route is not verified.',true);}
        if($group<1) throw new GlpiApiException('Invalid group ID.');
        return $this->withSession(function(PendingRequest $client)use($group){
            $rows=$this->read($client,'Group/'.$group.'/Group_User',['range'=>'0-99']);
            if(count($rows)>=100) throw new GlpiApiException('Group membership list exceeds safe comparison limit.');
            foreach($rows as $row) if(!is_array($row) || (int)($row['groups_id']??0)!==$group || (int)($row['users_id']??0)<1) throw new GlpiApiException('Invalid group membership response.');
            return $rows;
        });
    }

    /** Never return a ticket before checking its remote requester and entity. */
    public function helpdeskSnapshot(int $id, int $requester, int $entity, bool $timeline = false): ?array
    {
        if($this->highLevel){return $this->highLevel->helpdeskSnapshot($id,$requester,$entity,$timeline);}
        return $this->withSession(function (PendingRequest $client) use ($id,$requester,$entity,$timeline) {
            $ticket = $this->read($client, 'Ticket/'.$id);
            if (!isset($ticket['entities_id']) || (int)$ticket['entities_id'] !== $entity || (int)($ticket['is_deleted'] ?? 0) !== 0) return null;
            $actors = $this->read($client, 'Ticket/'.$id.'/Ticket_User', ['range'=>'0-99']);
            $allowed = false;
            foreach ($actors as $actor) {
                if (is_array($actor) && (int)($actor['tickets_id'] ?? 0) === $id && (int)($actor['users_id'] ?? 0) === $requester && (int)($actor['type'] ?? 0) === 1) $allowed = true;
            }
            if (!$allowed) return null;
            $followups = $timeline ? $this->read($client, 'Ticket/'.$id.'/ITILFollowup', ['range'=>'0-99','sort'=>'date','order'=>'DESC']) : [];
            return ['ticket'=>$ticket,'followups'=>array_values(array_filter($followups, fn($f) => is_array($f)
                && ($f['itemtype'] ?? null) === 'Ticket' && (int)($f['items_id'] ?? 0) === $id
                && array_key_exists('is_private',$f) && in_array($f['is_private'],[0,'0',false],true)))];
        });
    }

    public function updateItem(string $type, int $id, array $input, ?int $entity=null): void
    {
        if($this->highLevel){$this->highLevel->updateItem($type,$id,$input,$entity);return;}
        $this->validateType($type);
        if ($id < 1) throw new GlpiApiException('Invalid GLPI item ID.');
        $this->withSession(function (PendingRequest $client) use ($type, $id, $input) {
            $this->ensureSuccess($client->put($this->url($type.'/'.$id), ['input'=>['id'=>$id]+$input]), 'GLPI update '.$type);
        });
    }

    public function authenticatedUserId(int $expectedUserId = 0): int
    {
        if($this->highLevel){return $this->highLevel->authenticatedUserId($expectedUserId);}
        return $this->withSession(function (PendingRequest $client) use ($expectedUserId) {
            $id = $this->sessionUserId($client);
            if ($expectedUserId > 0 && $id !== $expectedUserId) {
                throw new GlpiApiException("GLPI token belongs to user ID {$id}; expected MiniCRM approver ID {$expectedUserId}. Check GLPI_USER_TOKEN and MINICRM_GLPI_APPROVER_ID.");
            }
            return $id;
        });
    }

    private function sessionUserId(PendingRequest $client): int
    {
        $session = $this->read($client,'getFullSession');
        $id = (int) ($session['session']['glpiID'] ?? 0);
        if ($id < 1) throw new GlpiApiException('GLPI did not identify the API user.');
        return $id;
    }

    /** Only the actual authenticated GLPI approver may answer a pending validation. */
    public function decideTicketValidation(int $approvalId, int $ticketId, int $configuredApprover, int $decision, string $comment): void
    {
        if($this->highLevel){throw new GlpiApiException('GLPI High-Level ticket approval route is not verified.',true);}
        $this->withSession(function (PendingRequest $client) use ($approvalId,$ticketId,$configuredApprover,$decision,$comment) {
            $path = 'TicketValidation/'.$approvalId;
            $approval = $this->read($client,$path);
            $target = (int) ($approval['items_id_target'] ?? $approval['users_id_validate'] ?? 0);
            if ((int) ($approval['tickets_id'] ?? 0) !== $ticketId || $target < 1 ||
                (isset($approval['itemtype_target']) && $approval['itemtype_target'] !== 'User') ||
                ($configuredApprover > 0 && $target !== $configuredApprover)) {
                throw new GlpiApiException('GLPI approval target mismatch.');
            }
            // Never overwrite an existing opposite decision. A prior same decision
            // can be reapplied locally after a lost response or database rollback.
            if ((int) ($approval['status'] ?? 0) === $decision) return;
            if ((int) ($approval['status'] ?? 0) !== 2) throw new GlpiApiException('GLPI approval already decided.');
            if ($this->sessionUserId($client) !== $target) throw new GlpiApiException('GLPI API user is not the assigned approver.');
            $this->ensureSuccess($client->put($this->url($path),['input'=>[
                'id'=>$approvalId,'status'=>$decision,
                'comment_validation'=>htmlspecialchars($comment,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'),
            ]]),'GLPI decide approval');
            $confirmed = $this->read($client,$path);
            if ((int) ($confirmed['status'] ?? 0) !== $decision) throw new GlpiApiException('GLPI decision was not confirmed.');
        });
    }

    private function validateType(string $type): void
    {
        // Accept GLPI item type names, never a caller-supplied URL or path.
        if (! preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,63}\z/', $type)) {
            throw new GlpiApiException('Loại dữ liệu GLPI không hợp lệ.');
        }
    }

    private function url(string $endpoint): string
    {
        return rtrim($this->baseUrl, '/').'/apirest.php/'.$endpoint;
    }

    private function withSession(callable $operation, bool $preserveWriteResult = false): mixed
    {
        if($this->highLevel)throw new GlpiApiException('Legacy GLPI operation unavailable in High-Level mode.',true);
        if (! ServiceConnection::validBaseUrl($this->baseUrl, 'glpi')) {
            throw new GlpiApiException('URL API GLPI không hợp lệ hoặc chưa được cấu hình.');
        }
        $userToken = $this->credentials['user_token'] ?? '';
        $appToken = $this->credentials['app_token'] ?? '';
        if (! is_string($userToken) || ! preg_match('/\A[\x21-\x7e]{1,4096}\z/', $userToken)) {
            throw new GlpiApiException('Chưa cấu hình User Token GLPI hợp lệ.');
        }
        if (! is_string($appToken) || ($appToken !== '' && ! preg_match('/\A[\x21-\x7e]{1,4096}\z/', $appToken))) {
            throw new GlpiApiException('App-Token GLPI không hợp lệ.');
        }
        $client = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(5);
        if ($appToken !== '') $client->withHeaders(['App-Token'=>$appToken]);

        try {
            $response = (clone $client)->withHeaders(['Authorization'=>'user_token '.$userToken])->get($this->url('initSession'));
            $this->ensureSuccess($response, 'GLPI initSession');
            $session = $response->json('session_token');
            if (! is_string($session) || ! preg_match('/\A[\x21-\x7e]{1,4096}\z/', $session)) {
                throw new GlpiApiException('GLPI chưa trả phiên REST API V1 hợp lệ.');
            }
            $sessionClient = $client->withHeaders(['Session-Token'=>$session]);
            $completed = false;
            try {
                $result = $operation($sessionClient);
                $completed = true;

                return $result;
            } finally {
                try {
                    $this->ensureSuccess($sessionClient->get($this->url('killSession')), 'GLPI đã mở phiên nhưng chưa đóng được phiên');
                } catch (GlpiApiException|ConnectionException $error) {
                    // Do not hide the original operation failure.
                    if ($completed && !$preserveWriteResult) throw $error;
                    if ($completed) report(new GlpiApiException('GLPI session cleanup failed after successful create.'));
                }
            }
        } catch (ConnectionException) {
            throw new GlpiApiException('Không kết nối được từ backend. Kiểm tra URL, mạng và chứng chỉ HTTPS.');
        }
    }

    private function read(PendingRequest $client, string $endpoint, array $query = []): array
    {
        $response = $client->get($this->url($endpoint), $query);
        $this->ensureSuccess($response, 'GLPI đọc dữ liệu');
        $data = $response->json();
        if (! is_array($data)) throw new GlpiApiException('GLPI chưa trả dữ liệu JSON hợp lệ.');

        return $data;
    }

    private function ensureSuccess(Response $response, string $operation): void
    {
        if ($response->successful()) return;
        $code = $response->json('0');
        $hint = match ($code) {
            'ERROR_NOT_ALLOWED_IP' => 'IP nguồn chưa được API client cho phép. Mở cấu hình GLPI và kiểm tra dải IP của client đang bật.',
            'ERROR_APP_TOKEN_PARAMETERS_MISSING' => 'Nhập App-Token của API client đang bật.',
            'ERROR_WRONG_APP_TOKEN_PARAMETER' => 'App-Token không khớp với API client của GLPI.',
            'ERROR_GLPI_LOGIN_USER_TOKEN' => 'User Token không hợp lệ. Sao chép lại API token trong tùy chọn tài khoản GLPI.',
            'ERROR_LOGIN_PARAMETERS_MISSING' => 'GLPI chưa nhận được User Token.',
            'ERROR_API_DISABLED', 'ERROR_API_NOT_ENABLED' => 'REST API V1 GLPI chưa được bật. Kiểm tra cấu hình API của GLPI.',
            'ERROR_LOGIN_WITH_TOKEN_DISABLED' => 'Bật đăng nhập bằng External token trong cấu hình REST API V1 của GLPI.',
            'ERROR_GLPI_ADD', 'ERROR_RIGHT_MISSING' => 'GLPI rejected creation or access. Check the API user profile and entity permissions.',
            default => null,
        };
        $error = $response->redirect()
            ? 'Dịch vụ trả chuyển hướng. Kiểm tra URL API và lớp proxy.'
            : ($response->status()===400 && !is_array($response->json())
                ? 'Dịch vụ trả HTTP 400 không phải JSON của REST API. Kiểm tra hostname, reverse proxy và GLPI_BASE_URL.'
                : ($hint === null ? 'Dịch vụ trả HTTP '.$response->status().(is_string($code)&&preg_match('/\AERROR_[A-Z0-9_]{1,100}\z/',$code)?' ('.$code.')':'').'. Kiểm tra token, quyền API và URL.'
                : 'GLPI trả HTTP '.$response->status().' ('.$code.'). '.$hint));
        // Only explicit GLPI client-error responses are definite rejections.
        $rejected = in_array($response->status(), [400,401,403,404,405,422,429], true)
            && is_string($code) && preg_match('/\AERROR_[A-Z0-9_]+\z/', $code);
        throw new GlpiApiException($operation.' · '.$error, (bool)$rejected);
    }
}
