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
    public function __construct(private readonly string $baseUrl, private readonly array $credentials) {}

    public static function configured(): self
    {
        $settings = ServiceConnection::settings('glpi');

        return new self($settings['base_url'], $settings['credentials']);
    }

    public function check(): void
    {
        $this->withSession(fn (PendingRequest $client) => null);
    }

    public function getItem(string $type, int $id): array
    {
        $this->validateType($type);
        if ($id < 1) throw new GlpiApiException('ID GLPI không hợp lệ.');

        return $this->withSession(fn (PendingRequest $client) => $this->read($client, $type.'/'.$id));
    }

    public function getItems(string $type, int $start = 0, int $limit = 50): array
    {
        $this->validateType($type);
        if ($start < 0 || $limit < 1 || $limit > 100) throw new GlpiApiException('Phạm vi dữ liệu GLPI không hợp lệ.');

        return $this->withSession(fn (PendingRequest $client) => $this->read($client, $type, ['range'=>$start.'-'.($start+$limit-1)]));
    }

    public function createItem(string $type, array $input): int
    {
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

    /** Never return a ticket before checking its remote requester and entity. */
    public function helpdeskSnapshot(int $id, int $requester, int $entity, bool $timeline = false): ?array
    {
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

    public function updateItem(string $type, int $id, array $input): void
    {
        $this->validateType($type);
        if ($id < 1) throw new GlpiApiException('Invalid GLPI item ID.');
        $this->withSession(function (PendingRequest $client) use ($type, $id, $input) {
            $this->ensureSuccess($client->put($this->url($type.'/'.$id), ['input'=>['id'=>$id]+$input]), 'GLPI update '.$type);
        });
    }

    public function authenticatedUserId(int $expectedUserId = 0): int
    {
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
            'ERROR_LOGIN_WITH_TOKEN_DISABLED' => 'Bật đăng nhập bằng External token trong cấu hình REST API V1 của GLPI.',
            'ERROR_GLPI_ADD', 'ERROR_RIGHT_MISSING' => 'GLPI rejected creation or access. Check the API user profile and entity permissions.',
            default => null,
        };
        $error = $response->redirect()
            ? 'Dịch vụ trả chuyển hướng. Kiểm tra URL API và lớp proxy.'
            : ($hint === null ? 'Dịch vụ trả HTTP '.$response->status().'. Kiểm tra token, quyền API và URL.'
                : 'GLPI trả HTTP '.$response->status().' ('.$code.'). '.$hint);
        // Only explicit GLPI client-error responses are definite rejections.
        $rejected = in_array($response->status(), [400,401,403,404,405,422,429], true)
            && is_string($code) && preg_match('/\AERROR_[A-Z0-9_]+\z/', $code);
        throw new GlpiApiException($operation.' · '.$error, (bool)$rejected);
    }
}
