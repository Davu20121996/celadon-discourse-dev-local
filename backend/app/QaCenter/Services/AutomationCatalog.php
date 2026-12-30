<?php

namespace App\QaCenter\Services;

use App\MiniCrm\Services\GlpiAssetSchema;
use App\Services\GlpiApiException;
use App\Services\GlpiClient;
use Illuminate\Support\Facades\DB;

final class AutomationCatalog
{
    public static function checks(): array
    {
        $ui = [
            ['dashboard','Tổng quan','.stat-grid','.stat-grid'],
            ['users','Người dùng','[data-users-table]','table,.state-block--empty'],
            ['apartments','Căn hộ','[data-apts-table]','table,.state-block--empty'],
            ['groups','Nhóm (Group)','[data-groups-table]','table,.state-block--empty'],
            ['tickets','Quản lý ticket','[data-ticket-table]','table,.state-block--empty'],
            ['helpdesk-categories','Danh mục ticket','[data-category-list]','table'],
            ['cards','Thẻ & phương tiện','[data-cards-table]','table,.state-block--empty'],
            ['voting','Đợt biểu quyết','[data-voting-table]','table,.state-block--empty'],
            ['audit-logs','Nhật ký hoạt động','[data-audit-table]','table,.state-block--empty'],
        ];
        $checks = array_map(fn($c)=>['key'=>'AUTO-UI-'.$c[0],'label'=>$c[1],'source'=>'browser-ui','path'=>'/admin/minicrm#/'.$c[0],'title'=>$c[1],'container'=>$c[2],'ready'=>$c[3]],$ui);
        foreach ([
            ['content','Giao diện Mini App (API nội dung)','/api/v1/miniapp/content','content'],
            ['features','Feature flags / Review','/api/v1/miniapp/features','features'],
            ['forum','Diễn đàn (API chuyên mục công khai)','/api/v1/forum/topics','topics'],
        ] as $c) $checks[]=['key'=>'AUTO-API-'.$c[0],'label'=>$c[1],'source'=>'browser-api','path'=>$c[2],'shape'=>$c[3]];
        foreach ([
            ['database','Database: các bảng nghiệp vụ'],
            ['glpi-auth','GLPI: xác thực tài khoản tích hợp'],
            ['glpi-apartment','GLPI: đọc 1 căn hộ'],
            ['glpi-asset','GLPI: API gắn tài sản với ticket'],
        ] as $c) $checks[]=['key'=>'AUTO-SERVER-'.$c[0],'label'=>$c[1],'source'=>'server'];
        return $checks;
    }

    public static function serverResult(string $key): array
    {
        try {
            switch ($key) {
                case 'AUTO-SERVER-database':
                    foreach (['minicrm_apartments','minicrm_memberships','qa_runs','qa_automation_runs'] as $table) DB::table($table)->limit(1)->exists();
                    return ['pass','Các bảng truy vấn được; không ghi dữ liệu.'];
                case 'AUTO-SERVER-glpi-auth':
                    GlpiClient::configured()->check();
                    return ['pass','Xác thực API thành công; chưa tạo ticket.'];
                case 'AUTO-SERVER-glpi-apartment':
                    $page=GlpiClient::configured()->apartmentAssetPage(GlpiAssetSchema::TYPES['apartment'],0,1);
                    return empty($page['rows'])?['blocked','Không có căn hộ để đối chiếu.']:['pass','Đọc được căn hộ; không clone hoặc sửa dữ liệu.'];
                case 'AUTO-SERVER-glpi-asset':
                    return GlpiClient::configured()->supportsTicketAssetLinks()
                        ? ['pass','API công bố hỗ trợ liên kết; chưa thực hiện gắn asset.']
                        : ['blocked','API không công bố route gắn asset phù hợp.'];
            }
        } catch (GlpiApiException $e) {
            // Never persist the response body, account data, credentials or arbitrary exception messages.
            $http=$e->httpStatus;
            $code=is_string($e->apiCode)&&preg_match('/^ERROR_[A-Z_]{1,64}$/D',$e->apiCode)?' '.$e->apiCode:'';
            return ['fail','GLPI từ chối hoặc lỗi kết nối'.($http?' (HTTP '.$http.$code.')':'').'. Xem cấu hình/quyền API.'];
        } catch (\Throwable) {
            return ['fail','Kiểm tra thất bại; xem nhật ký backend đã lọc.'];
        }
        return ['blocked','Không có bộ kiểm tra tương ứng.'];
    }

    public const BROWSER_DETAILS = [
        'rendered'=>'Màn hình thật đã render bảng/empty state, không có lỗi tải rõ ràng.',
        'json'=>'API trả JSON đúng dạng dữ liệu tối thiểu.',
        'http'=>'HTTP hoặc lỗi mạng; chưa xác minh được dữ liệu.',
        'shape'=>'JSON không đúng dạng dự kiến.',
        'ui_error'=>'Giao diện hiển thị trạng thái lỗi tải.',
        'timeout'=>'Không thấy trạng thái hoàn tất trong thời gian chờ.',
        'popup'=>'Trình duyệt chặn hoặc đã đóng cửa sổ kiểm thử.',
        'auth'=>'Phiên đăng nhập hoặc quyền truy cập chưa hợp lệ.',
    ];
}
