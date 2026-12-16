<section class="card directory-panel" id="discourse-users" aria-labelledby="directory-heading">
    <div class="directory-panel__heading">
        <div>
            <h2 id="directory-heading">Tài khoản diễn đàn</h2>
            @if ($directoryUrl)
                <p class="optional">{{ $directoryUrl }}</p>
            @endif
        </div>
        @if (! isset($directoryAccounts['error']))
            <span class="directory-count">{{ number_format($directoryAccounts['total'], 0, ',', '.') }} tài khoản</span>
        @endif
    </div>

    @if (isset($directoryAccounts['error']))
        <p class="directory-empty feedback error" role="alert">{{ $directoryAccounts['error'] }}</p>
    @else
        @include('backend-admin-residents')
        <form class="directory-toolbar" action="{{ route('admin.discourse-admins', absolute: false) }}#discourse-users" method="get" role="search">
            <label for="users-query">Tìm theo tên hoặc tên đăng nhập</label>
            <div class="directory-search">
                <input id="users-query" name="users_query" type="search" value="{{ $directoryFilters['users_query'] }}" maxlength="80" placeholder="@username">
                <button type="submit">Tìm</button>
                @if ($directoryFilters['users_query'] !== '')
                    <a href="{{ route('admin.discourse-admins', absolute: false) }}#discourse-users">Xem tất cả</a>
                @endif
            </div>
        </form>

        @if ($callback && $directoryUrl && $callback === $directoryUrl.'/session/sso_login')
            <details class="directory-provision" id="discourse-provision" @if ($errors->has('authentik_account')) open @endif>
                <summary>Tạo tài khoản từ Authentik</summary>
                <form action="{{ route('admin.discourse-admins.provision', $directoryFilters, absolute: false) }}" method="post">
                    @csrf
                    <label for="authentik-account">Tên tài khoản Authentik hoặc mã UUID</label>
                    <div class="directory-search">
                        <input id="authentik-account" name="authentik_account" value="{{ old('authentik_account') }}" placeholder="zalo-…" maxlength="41" autocomplete="off" required>
                        <button type="submit">Tạo tài khoản</button>
                    </div>
                </form>
            </details>
        @endif

        @if ($directoryAccounts['users'] === [])
            <p class="directory-empty" role="status">Không tìm thấy tài khoản phù hợp.</p>
        @else
            <div class="directory-table-wrap">
                <table class="directory-table" role="table" aria-labelledby="directory-heading">
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">Tài khoản</th>
                            <th scope="col" role="columnheader">Quyền</th>
                            <th scope="col" role="columnheader">Thao tác</th>
                            <th scope="col" role="columnheader">Ghi chú quyền thao tác</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($directoryAccounts['users'] as $account)
                            @php
                                $displayName = $account['name'] ?: $account['username'];
                                $accountParams = ['user' => $account['id']] + $directoryFilters;
                                $contact = $directoryContacts->get($account['id']);
                                $phone = $contact?->phone;
                                $zalo = $contact?->zaloIdentity;
                                $phoneId = 'contact-phone-'.$account['id'];
                            @endphp
                            <tr role="row">
                                <td role="cell">
                                    <div class="directory-identity">
                                        <span class="directory-avatar" aria-hidden="true">
                                            @if ($zalo?->avatar_url)
                                                <img src="{{ $zalo->avatar_url }}" alt="" width="32" height="32" loading="lazy" referrerpolicy="no-referrer" style="width:100%;height:100%;border-radius:50%;object-fit:cover">
                                            @else
                                                {{ \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($displayName, 0, 1)) }}
                                            @endif
                                        </span>
                                        <div>
                                            @if ($account['system'])
                                                <strong>{{ $displayName }}</strong>
                                            @else
                                                <a href="{{ $directoryUrl.'/admin/users/'.$account['id'].'/'.rawurlencode($account['username']) }}" target="_blank" rel="noopener noreferrer">{{ $displayName }}</a>
                                            @endif
                                            <span class="directory-username">{{ '@'.$account['username'] }}</span>
                                            @if ($syncNotice = $directorySyncNotices->get($account['id'])?->profile_notice_sent_at)
                                                <span class="directory-username">Đã gửi thông báo đồng bộ · {{ $syncNotice->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i') }}</span>
                                            @endif
                                            @if (! $account['system'] && $zalo?->provider === 'zalo'
                                                && $zalo->app_scope === config('bridge.zalo.miniapp_app_scope')
                                                && $zalo->forum_profile_synced_at && config('bridge.discourse.provision_via_api'))
                                                <form method="post" action="{{ route('admin.discourse-admins.users.sync-profile', $accountParams, absolute: false) }}">
                                                    @csrf
                                                    <input type="hidden" name="forum_key" value="{{ $directoryKey }}">
                                                    <input type="hidden" name="username" value="{{ $account['username'] }}">
                                                    <button type="submit" class="secondary">Đồng bộ tên và ảnh</button>
                                                </form>
                                            @endif
                                            @if ($zalo?->hasSharedMiniAppPhone() && $zalo->phone_encrypted)
                                                <span class="directory-username">Số Zalo đã xác minh · {{ $zalo->phone_encrypted }}</span>
                                            @elseif ($zalo)
                                                <span class="directory-username">Chưa xác minh số Zalo</span>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                                <td role="cell">
                                    @if ($account['system'])
                                        <span class="directory-role">Hệ thống</span>
                                    @elseif ($account['admin'])
                                        <span class="directory-role directory-role--admin">Quản trị viên</span>
                                    @else
                                        <span class="directory-role">Thành viên</span>
                                    @endif
                                    @unless ($account['active'])
                                        <span class="directory-inactive">Chưa kích hoạt</span>
                                    @endunless
                                </td>
                                <td role="cell" @class(['directory-controls', 'directory-controls--system' => $account['system']])>
                                    @if ($account['system'])
                                        <span>Chỉ xem</span>
                                    @else
                                        @unless ($account['admin'])
                                            <form method="post" action="{{ route('admin.discourse-admins.users.grant', $accountParams, absolute: false) }}">
                                                @csrf
                                                <input type="hidden" name="forum_key" value="{{ $directoryKey }}">
                                                <input type="hidden" name="username" value="{{ $account['username'] }}">
                                                <button type="submit" class="secondary" aria-label="Cấp quyền Admin cho {{ $account['username'] }}">Cấp quyền Admin</button>
                                            </form>
                                        @endunless
                                        <details class="directory-phone">
                                            <summary>{{ $phone ? 'Sửa số điện thoại' : 'Thêm số điện thoại' }}</summary>
                                            <form method="post" action="{{ route('admin.discourse-admins.users.phone', $accountParams, absolute: false) }}">
                                                @csrf
                                                <input type="hidden" name="forum_key" value="{{ $directoryKey }}">
                                                <input type="hidden" name="username" value="{{ $account['username'] }}">
                                                <label for="{{ $phoneId }}">Số điện thoại liên hệ</label>
                                                <input id="{{ $phoneId }}" type="tel" name="discourse_contact_phone" value="{{ $phone }}" maxlength="32" autocomplete="off">
                                                <p class="optional">Để trống để xóa số đã lưu.</p>
                                                <button type="submit">Lưu số điện thoại</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                                <td role="cell" class="directory-permissions">
                                    @if ($account['system'])
                                        Dành cho tác vụ hệ thống.
                                    @elseif (! $account['active'])
                                        Tài khoản cần được kích hoạt để tương tác.
                                    @elseif ($account['admin'])
                                        Có quyền quản trị diễn đàn.
                                    @else
                                        Bình luận cần quyền <strong>Trả lời</strong> của nhóm trong từng chuyên mục.
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($directoryAccounts['last_page'] > 1)
            <nav class="directory-pagination" aria-label="Trang danh sách tài khoản Discourse">
                <span>Trang {{ $directoryAccounts['page'] }} / {{ $directoryAccounts['last_page'] }}</span>
                <div>
                    @if ($directoryAccounts['page'] > 1)
                        <a href="{{ route('admin.discourse-admins', ['users_page' => $directoryAccounts['page'] - 1] + $directoryFilters, absolute: false) }}#discourse-users">Trang trước</a>
                    @endif
                    @if ($directoryAccounts['page'] < $directoryAccounts['last_page'])
                        <a href="{{ route('admin.discourse-admins', ['users_page' => $directoryAccounts['page'] + 1] + $directoryFilters, absolute: false) }}#discourse-users">Trang sau</a>
                    @endif
                </div>
            </nav>
        @endif
    @endif
</section>
