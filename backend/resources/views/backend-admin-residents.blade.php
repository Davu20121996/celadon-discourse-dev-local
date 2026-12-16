<form class="directory-toolbar" id="resident-form" method="post" action="{{ route('admin.discourse-admins.residents', absolute: false) }}">
    @csrf
    <input type="hidden" name="forum_key" value="{{ $directoryKey }}">
    <label for="resident-file">Thêm cư dân vào nhóm cu-dan</label>
    <p class="optional">Excel .xlsx, tối đa 2 MB và 500 dòng. Dùng một trang tính có cột SĐT hoặc đặt số ở cột A nếu không có tiêu đề. Chấp nhận 0… và +84…</p>
    <input type="file" id="resident-file" accept=".xlsx" data-url="{{ route('admin.discourse-admins.residents.preview', absolute: false) }}">
    <div id="resident-preview" aria-live="polite"></div>
    <label for="resident-query">Chọn thêm hoặc nhập @username</label>
    <select multiple name="residents[]" aria-label="Tài khoản cư dân">
        @foreach ($directoryAccounts['candidates'] as $candidate)
            <option data-username="{{ $candidate['username'] }}" value="{{ $candidate['id'] }}" @selected(in_array($candidate['id'], (array) old('residents', []), true))>{{ $candidate['name'] }}</option>
        @endforeach
    </select>
    <div class="resident-tags"></div>
    <div class="directory-search">
        <input id="resident-query" type="search" autocomplete="off" placeholder="Tìm theo tên hoặc @username" aria-controls="resident-options">
        <button type="submit">Thêm vào nhóm</button>
    </div>
    <div id="resident-options" hidden></div>
    <small role="status"></small>
</form>
<script defer src="/backend-admin-residents.js?v={{ filemtime(public_path('backend-admin-residents.js')) }}"></script>
