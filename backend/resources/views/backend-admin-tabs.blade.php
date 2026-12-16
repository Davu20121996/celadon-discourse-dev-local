<nav class="account-tabs admin-tabs" aria-label="{{ $sectionLabel }}" data-admin-tabs>
    @foreach ($sections as $id => $caption)
        <a href="#{{ $id }}" aria-controls="{{ $id }}">{{ $caption }}</a>
    @endforeach
</nav>
<script defer src="/backend-admin-tabs.js?v={{ filemtime(public_path('backend-admin-tabs.js')) }}"></script>
