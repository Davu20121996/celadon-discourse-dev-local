@extends('qa::layout')
@section('title','QA Automation')
@section('content')
<section class="qa-card"><h2>Kiểm thử tự động · chỉ đọc</h2>
    <p>Chạy kiểm tra giao diện Admin thật trong một cửa sổ mới, API Mini App/Discourse và kết nối GLPI. Không tạo, duyệt, xóa ticket, không thay đổi căn hộ, thẻ, quyền hoặc cấu hình.</p>
    <p class="qa-warn">Pass ở đây chỉ xác nhận phép kiểm tra đã ghi rõ, không thay thế test nghiệp vụ P0. Zalo SDK, lời mời qua hai tài khoản, FaceID, thao tác ghi và trạng thái ticket thực tế vẫn cần đợt riêng trên dữ liệu QA.</p>
    <div class="qa-actions"><a class="qa-btn" href="{{ route('admin.qa.index') }}">QA Center</a><a class="qa-btn" href="{{ route('admin.qa.automation') }}">Đợt tự động</a></div>
</section>
<section class="qa-card"><h2>Runner máy dev & Android thật</h2><p>Trong thư mục project, chạy <code>node qa-local.mjs</code> để test backend bằng SQLite in-memory và test Node Mini App, chặn HTTP ngoài giả lập. Báo cáo <code>qa-local-report.json</code> không xác nhận staging hoặc Zalo thật.</p><p>Android: cắm một điện thoại QA có ADB, mở bản Testing trong Zalo, xử lý consent/popup rồi chạy <code>node qa-android.mjs "Testing version"</code>. Runner thử điều hướng 3 màn hình qua accessibility; nếu không đọc được UI thì Blocked, không bấm theo tọa độ đoán. Báo cáo <code>qa-android-report.json</code>.</p><form method="post" action="{{ route('admin.qa.automation.import-local') }}" enctype="multipart/form-data" class="qa-form">@csrf<label>File báo cáo JSON<input type="file" name="report" accept=".json,application/json" required></label><button class="qa-btn" type="submit">Nhập kết quả runner</button></form></section>
@if(!$run)
<section class="qa-card"><h2>Tạo đợt tự động ({{ count($checks) }} kiểm tra)</h2>
    <form class="qa-form" method="post" action="{{ route('admin.qa.automation.create') }}">@csrf
        <label>Build đang kiểm thử<input name="build" required maxlength="120" placeholder="Commit / image tag / version staging" value="{{ old('build') }}"></label>
        <label class="qa-check"><input type="checkbox" name="qa_only" value="1" required> Tôi chạy trên staging; chỉ đọc, không dùng test ghi trên dữ liệu thật.</label>
        <button class="qa-primary" type="submit">Tạo đợt tự động</button>
    </form>
</section>
<section class="qa-card"><h2>Lịch sử tự động</h2><div class="qa-table"><table><thead><tr><th>Đợt / Build</th><th>Pass</th><th>Fail</th><th>Blocked</th><th>Chưa chạy</th><th></th></tr></thead><tbody>
@forelse($runs as $r) @php($s=($counts->get($r->id)??collect())->pluck('total','status'))<tr><td>#{{ $r->id }} · {{ $r->build }}<small>{{ $r->created_at }}</small></td><td>{{ $s['pass']??0 }}</td><td>{{ $s['fail']??0 }}</td><td>{{ $s['blocked']??0 }}</td><td>{{ $s['untested']??0 }}</td><td><a class="qa-btn" href="{{ route('admin.qa.automation.run',$r->id) }}">Xem / tiếp tục</a></td></tr>@empty<tr><td colspan="6">Chưa có đợt tự động.</td></tr>@endforelse
</tbody></table></div>{{ $runs->links() }}</section>
@else
@php($stats=$items->countBy('status'))
<div class="qa-metrics">@foreach(['pass'=>'Pass','fail'=>'Fail','blocked'=>'Blocked','untested'=>'Chưa chạy'] as $key=>$label)<div><small>{{ $label }}</small><strong data-auto-count="{{ $key }}" class="qa-{{ $key }}">{{ $stats[$key]??0 }}</strong></div>@endforeach</div>
<section class="qa-card" id="qa-auto-run" data-csrf="{{ csrf_token() }}">
    <div class="qa-actions qa-between"><div><h2>Đợt #{{ $run->id }} · {{ $run->build }}</h2><p>Giữ tab QA Center mở; cho phép popup cùng tên miền. Có thể tiếp tục các ca chưa chạy nếu ngắt kết nối.</p></div>
        <button type="button" class="qa-primary" id="qa-auto-start" @disabled(!$stats->get('untested'))>▶ Chạy tất cả / tiếp tục</button>
        <button type="button" class="qa-btn" id="qa-auto-stop" disabled>Dừng sau ca hiện tại</button>
    </div>
    <progress id="qa-auto-progress" max="{{ $items->count() }}" value="{{ $items->count()-($stats['untested']??0) }}"></progress><p id="qa-auto-message" role="status" aria-live="polite"></p>
    <div class="qa-table"><table><thead><tr><th>Kiểm tra</th><th>Phương thức</th><th>Kết quả</th><th>Chi tiết</th></tr></thead><tbody>
    @foreach($items as $item) @php($d=json_decode($item->definition,true))
    <tr data-auto-check="{{ $item->id }}" data-definition="{{ json_encode($d,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR) }}" data-status="{{ $item->status }}" data-endpoint="{{ route('admin.qa.automation.execute',[$run->id,$item->id],absolute:false) }}"><td><strong>{{ $d['label'] }}</strong><small>{{ $item->check_key }}</small></td><td>{{ ['browser-ui'=>'UI Admin thật','browser-api'=>'HTTP API','server'=>'Kiểm tra server','local-report'=>'Báo cáo runner local','android-report'=>'Báo cáo Android thật'][$d['source']] }}</td><td><span class="qa-tag qa-{{ $item->status }}" data-result>{{ ['untested'=>'Chưa chạy','pass'=>'Pass','fail'=>'Fail','blocked'=>'Blocked'][$item->status] }}</span></td><td data-detail>{{ $item->detail??'—' }} @if($item->duration_ms!==null)<small>{{ $item->duration_ms }} ms</small>@endif</td></tr>
    @endforeach
    </tbody></table></div>
</section>
<script src="/qa-automation.js?v={{ filemtime(public_path('qa-automation.js')) }}" type="module"></script>
@endif
@endsection
