<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>@yield('title','QA Center') · Celadon</title><link rel="stylesheet" href="/backend-admin.css"><link rel="stylesheet" href="{{ route('admin.qa.styles', absolute:false) }}"></head>
<body class="admin-body"><div class="admin-shell">@include('backend-admin-nav')<main class="admin-main qa"><header class="qa-top"><div><p class="qa-kicker">Kiểm thử giao diện thật · Staging</p><h1>@yield('title','QA Center')</h1></div><nav class="qa-actions"><a href="{{ route('admin.qa.index') }}">Đợt kiểm thử</a><a href="{{ route('admin.qa.catalog') }}">Kho test case</a></nav></header>
@if(session('saved'))<p class="qa-message">{{ session('saved') }}</p>@endif
@if($errors->any())<div role="alert" class="qa-error"><strong>Chưa lưu được:</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@yield('content')</main></div></body></html>
