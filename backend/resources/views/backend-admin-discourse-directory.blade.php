<section class="card settings-card" id="discourse-users" aria-labelledby="directory-heading">
    <h2 id="directory-heading">Tài khoản diễn đàn</h2>
    @if (isset($directoryAccounts['error']))
        <p role="status">{{ $directoryAccounts['error'] }}</p>
    @else
        <p class="optional">Đang kết nối với {{ $directoryUrl }}</p>
        <form action="{{ route('admin.discourse-admins', absolute: false) }}" method="get">
            <label for="users-query">Tên đăng nhập Discourse</label>
            <div class="directory-search">
                <input id="users-query" name="users_query" value="{{ $directoryFilters['users_query'] }}" maxlength="80">
                <button type="submit">Tìm</button>
                @if ($directoryFilters['users_query'] !== '')
                    <a href="{{ route('admin.discourse-admins', absolute: false) }}#discourse-users">Xem tất cả</a>
                @endif
            </div>
        </form>
        <ul class="directory-accounts">
            @forelse ($directoryAccounts['users'] as $account)
                @php
                    $accountParams = ['user' => $account['id']] + $directoryFilters;
                    $phone = $contactPhones->get($account['id']);
                    $phoneId = 'contact-phone-'.$account['id'];
                @endphp
                <li class="directory-account">
                    <div>
                        <a href="{{ $directoryUrl.'/admin/users/'.$account['id'].'/'.rawurlencode($account['username']) }}" target="_blank" rel="noopener noreferrer">
                            <strong>{{ $account['name'] ?: $account['username'] }}</strong>
                        </a>
                        <div class="optional">{{ '@'.$account['username'] }}</div>
                    </div>
                    @if ($account['admin'])
                        <span class="success">Quản trị viên</span>
                    @else
                        <form method="post" action="{{ route('admin.discourse-admins.users.grant', $accountParams, absolute: false) }}">
                            @csrf
                            <input type="hidden" name="forum_key" value="{{ $directoryKey }}">
                            <input type="hidden" name="username" value="{{ $account['username'] }}">
                            <button type="submit" aria-label="Cấp quyền Admin cho {{ $account['username'] }}">Cấp quyền Admin</button>
                        </form>
                    @endif
                    <details>
                        <summary>{{ $phone ? 'Sửa số điện thoại' : 'Thêm số điện thoại' }}</summary>
                        <form method="post" action="{{ route('admin.discourse-admins.users.phone', $accountParams, absolute: false) }}">
                            @csrf
                            <input type="hidden" name="forum_key" value="{{ $directoryKey }}">
                            <input type="hidden" name="username" value="{{ $account['username'] }}">
                            <label for="{{ $phoneId }}">Số điện thoại liên hệ</label>
                            <input id="{{ $phoneId }}" type="tel" name="discourse_contact_phone" value="{{ $phone }}" maxlength="32" autocomplete="off">
                            <p class="optional">Chỉ dùng để liên hệ. Để trống nếu muốn xóa.</p>
                            <button type="submit" class="secondary">Lưu số điện thoại</button>
                        </form>
                    </details>
                </li>
            @empty
                <li>Không tìm thấy tài khoản nào ở trang này.</li>
            @endforelse
        </ul>
        @if ($directoryFilters['users_page'] > 1 || $directoryAccounts['has_next'])
            <nav class="actions" aria-label="Trang danh sách tài khoản Discourse">
                @if ($directoryFilters['users_page'] > 1)
                    <a href="{{ route('admin.discourse-admins', ['users_page' => $directoryFilters['users_page'] - 1] + $directoryFilters, absolute: false) }}#discourse-users">Trang trước</a>
                @endif
                <span>Trang {{ $directoryFilters['users_page'] }}</span>
                @if ($directoryAccounts['has_next'])
                    <a href="{{ route('admin.discourse-admins', ['users_page' => $directoryFilters['users_page'] + 1] + $directoryFilters, absolute: false) }}#discourse-users">Trang sau</a>
                @endif
            </nav>
        @endif
    @endif
</section>
