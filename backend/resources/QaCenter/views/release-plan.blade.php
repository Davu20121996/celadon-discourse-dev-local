<section class="qa-card" id="release-plan">
    <h2>Kế hoạch test nhanh trước bàn giao</h2>
    <p>Ưu tiên các luồng P0 trên giao diện thật. Chọn phạm vi tương ứng khi tạo đợt ở bên dưới; mỗi build và mỗi thiết bị tạo một đợt riêng. Đây là thời gian dự kiến, chưa bao gồm sửa lỗi, chờ đồng bộ hoặc chuẩn bị dữ liệu.</p>
    <div class="qa-table"><table><thead><tr><th>Đợt test</th><th>Môi trường thật</th><th>Số ca</th><th>Dự kiến</th></tr></thead><tbody>
        @foreach($plans as $plan)
        <tr><td><strong>{{ $plan['scope']==='release-admin'?'1. Admin + GLPI':'2. Mini App' }}</strong><small>{{ $plan['scope']==='release-admin'?'Edge/Chrome, staging':'Android và iOS, mỗi máy một đợt' }}</small></td><td>{{ $plan['scope']==='release-admin'?'Admin/GLPI QA trên trình duyệt':'Zalo bản Testing thật, quét QR' }}</td><td>{{ $plan['count'] }}{{ $plan['scope']==='release-miniapp'?' / máy':'' }}</td><td>{{ $plan['minutes'] }} phút{{ $plan['scope']==='release-miniapp'?' / máy':'' }}</td></tr>
        @endforeach
        <tr><td><strong>3. Retest & bàn giao</strong></td><td>Build đã sửa lỗi; chạy lại Fail/Blocked và luồng phụ thuộc</td><td>Theo lỗi</td><td>30–60 phút dự phòng; sửa lỗi tính riêng</td></tr>
    </tbody></table></div>
    <details><summary>Danh sách ca P0 theo thứ tự thực hiện</summary>
        @foreach($plans as $plan)<h3>{{ $plan['scope']==='release-admin'?'Admin & GLPI':'Mini App thật' }}</h3><div class="qa-table"><table><thead><tr><th>ID</th><th>Màn hình / vai trò</th><th>Phút</th></tr></thead><tbody>@foreach($plan['cases'] as $c)<tr><td><a href="{{ route('admin.qa.catalog',['q'=>$c['key']]) }}">{{ $c['key'] }}</a></td><td>{{ $c['screen'] }}<small>{{ $c['role'] }}</small></td><td>{{ $c['minutes'] }}</td></tr>@endforeach</tbody></table></div>@endforeach
    </details>
    <h3>Cách chạy trên Zalo thật</h3>
    <ol class="qa-steps"><li>Chuẩn bị backend staging, dữ liệu QA, tài khoản Zalo QA theo vai trò, Android và iOS. Không dùng thông tin/ảnh cư dân thật.</li><li>Trong VS Code mở thư mục <code>mini-app</code>. <code>npm run start</code> dùng để xem và sửa UI trình duyệt; không dùng kết quả đó thay cho Zalo SDK thật.</li><li>Kiểm tra cấu hình Testing trỏ staging, đăng nhập Zalo CLI bằng tài khoản có quyền, rồi chạy <code>npm run deploy:testing</code>. Quét QR phiên bản Testing trên điện thoại; không publish production.</li><li>Chạy Admin QA song song với Android/iOS, dùng chung mã căn và ticket QA nhưng không thực hiện đồng thời thao tác ghi trên cùng đối tượng. Kết quả từng ca ghi vào QA Center kèm build, thiết bị, vai trò và bằng chứng đã che dữ liệu.</li></ol>
    <p class="qa-warn">Điều kiện bàn giao: Không còn P0 Fail/Blocked hoặc chưa test trên thiết bị bắt buộc; không tính N/A thay cho Pass nếu chưa thống nhất phạm vi. Các ca ngoài nhóm nhanh vẫn cần regression theo rủi ro, không coi 22 ca là toàn bộ kiểm thử.</p>
    <div class="qa-actions"><a class="qa-btn" href="#qa-create">Tạo đợt test</a>@if($links['miniapp'])<a class="qa-btn" href="{{ $links['miniapp'] }}" target="_blank" rel="noopener">Mở link Zalo Testing</a>@endif <a class="qa-btn" href="{{ $links['admin'] }}" target="_blank" rel="noopener">Mở MiniCRM Admin</a></div>
</section>
<section class="qa-card"><h2>Tổng hợp giao diện Admin & Mini App</h2><p>Danh mục theo source hiện tại, chưa phải kết quả thực thi trên thiết bị.</p>
@foreach(['Mini App'=>fn($s)=>str_starts_with($s['route'],'miniapp/'),'Admin'=>fn($s)=>str_starts_with($s['route'],'/admin'),'Hệ thống tích hợp'=>fn($s)=>!str_starts_with($s['route'],'miniapp/')&&!str_starts_with($s['route'],'/admin')] as $name=>$filter)
    @php($group=array_values(array_filter($screens,$filter)))
    <details><summary>{{ $name }} ({{ count($group) }} màn hình / nhóm)</summary><div class="qa-table"><table><thead><tr><th>Màn hình / chức năng</th><th>Route tham chiếu</th><th>Test case</th></tr></thead><tbody>@foreach($group as $s)<tr><td>{{ $s['label'] }}</td><td><small>{{ $s['route'] }}</small></td><td>@foreach($s['cases'] as $key)<a href="{{ route('admin.qa.catalog',['q'=>$key]) }}">{{ $key }}</a> @endforeach</td></tr>@endforeach</tbody></table></div></details>
@endforeach
</section>
