@php
    $navAdmin = $admin ?? auth('backend_admin')->user();
    $routeName = request()->route()?->getName() ?? '';
    $initial = \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr((string) ($navAdmin->email ?? 'A'), 0, 1));
    $icons = [
        'grid' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>',
        'plug' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 2v5M15 2v5"/><path d="M6 7h12v3a6 6 0 0 1-12 0V7Z"/><path d="M12 16v6"/></svg>',
        'link' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.07.07l2-2a5 5 0 0 0-7.07-7.07l-1.15 1.15"/><path d="M14 11a5 5 0 0 0-7.07-.07l-2 2a5 5 0 0 0 7.07 7.07l1.14-1.14"/></svg>',
        'chat' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 8.8 8.8 0 0 1-3.9-.9L3 20l1-4.1A8.4 8.4 0 1 1 21 11.5Z"/><path d="M8 10h8M8 14h5"/></svg>',
        'shield' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-3.7 8-10V5l-8-3-8 3v7c0 6.3 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/></svg>',
        'image' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2.5"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m21 15-5-5L5 21"/></svg>',
        'users' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        'logout' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5M21 12H9"/></svg>',
        'building' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M9 21v-4h6v4M8 7h2m4 0h2M8 11h2m4 0h2"/></svg>',
    ];
@endphp

<aside class="admin-sidebar">
    <div class="sidebar-brand">
        <span class="brand-mark" aria-hidden="true">C</span>
        <div>
            <span class="brand-name">Celadon</span>
            <span class="brand-sub">Admin Console</span>
        </div>
    </div>

    <details class="mobile-admin-menu">
        <summary aria-controls="admin-navigation admin-user-actions">Menu</summary>
    </details>
    <nav id="admin-navigation" class="sidebar-nav" aria-label="Điều hướng quản trị">
        <div class="nav-group">
            <span class="nav-label">Cấu hình</span>
            <a class="nav-link {{ in_array($routeName, ['admin.index', 'admin.discourse-categories'], true) ? 'is-active' : '' }}"
                href="{{ route('admin.index', absolute: false) }}" @if (in_array($routeName, ['admin.index', 'admin.discourse-categories'], true)) aria-current="page" @endif>
                {!! $icons['grid'] !!}
                <span>Kết nối dịch vụ</span>
            </a>
        </div>

        <div class="nav-group">
            <span class="nav-label">Quản trị</span>
            <a class="nav-link {{ $routeName === 'admin.miniapp-content.edit' ? 'is-active' : '' }}"
                href="{{ route('admin.miniapp-content.edit', absolute: false) }}" @if ($routeName === 'admin.miniapp-content.edit') aria-current="page" @endif>
                {!! $icons['image'] !!}
                <span>Chỉnh giao diện Mini App</span>
            </a>
            <a class="nav-link {{ request()->routeIs('admin.campaigns.*') ? 'is-active' : '' }}" href="{{ route('admin.campaigns.index', absolute: false) }}">
                {!! $icons['image'] !!}<span>Banner &amp; Popup</span>
            </a>
            <a class="nav-link {{ request()->routeIs('admin.documents.*') ? 'is-active' : '' }}"
                href="{{ route('admin.documents.index', absolute: false) }}" @if (request()->routeIs('admin.documents.*')) aria-current="page" @endif>
                {!! $icons['link'] !!}
                <span>Tài liệu HTML</span>
            </a>
            <a class="nav-link {{ $routeName === 'admin.discourse-admins' ? 'is-active' : '' }}"
                href="{{ route('admin.discourse-admins', absolute: false) }}" @if ($routeName === 'admin.discourse-admins') aria-current="page" @endif>
                {!! $icons['users'] !!}
                <span>Quản trị viên Discourse</span>
            </a>
            <a class="nav-link {{ $routeName === 'admin.forum-interactions' ? 'is-active' : '' }}"
                href="{{ route('admin.forum-interactions', absolute: false) }}" @if ($routeName === 'admin.forum-interactions') aria-current="page" @endif>
                {!! $icons['chat'] !!}
                <span>Nhật ký diễn đàn</span>
            </a>
            <a class="nav-link {{ $routeName === 'admin.minicrm' ? 'is-active' : '' }}"
                href="{{ route('admin.minicrm', absolute: false) }}" @if ($routeName === 'admin.minicrm') aria-current="page" @endif>
                {!! $icons['building'] !!}
                <span>Mini CRM</span>
            </a>
            @if (config('qa.enabled'))
                <a class="nav-link {{ request()->routeIs('admin.qa.*') ? 'is-active' : '' }}" href="{{ route('admin.qa.index', absolute: false) }}">
                    {!! $icons['shield'] !!}<span>QA Center</span>
                </a>
            @endif
        </div>
    </nav>

    <div id="admin-user-actions" class="sidebar-footer">
        <div class="sidebar-status">
            <span class="status-dot" aria-hidden="true"></span>
            <span>Backend đang hoạt động</span>
        </div>
        <div class="sidebar-user">
            <span class="user-avatar" aria-hidden="true">{{ $initial }}</span>
            <div class="user-meta">
                <strong>Quản trị viên</strong>
                <span>{{ $navAdmin->email ?? '' }}</span>
            </div>
        </div>
        <form method="post" action="{{ route('admin.logout', absolute: false) }}">
            @csrf
            <button class="sidebar-logout" type="submit">
                {!! $icons['logout'] !!}
                <span>Đăng xuất</span>
            </button>
        </form>
    </div>
</aside>
