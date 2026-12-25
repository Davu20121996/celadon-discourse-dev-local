<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chỉnh giao diện Mini App · Celadon Admin</title>
    <link rel="stylesheet" href="/backend-admin.css?v={{ filemtime(public_path('backend-admin.css')) }}">
</head>
<body class="admin-body">
    <div class="admin-shell">
        @include('backend-admin-nav')

        <div class="admin-main">
            <header class="topbar">
                <div class="topbar-heading">
                    <p class="eyebrow"><span class="eyebrow-dot"></span> Quản trị nội dung</p>
                    <h1>Chỉnh giao diện Mini App</h1>
                    <p class="topbar-subtitle">Cập nhật nội dung đầu trang, logo và hình ảnh cho từng slide.</p>
                </div>
                <div class="topbar-actions">
                    <a class="admin-return" href="{{ route('admin.index', absolute: false) }}">Về quản trị backend</a>
                </div>
            </header>

            <main class="admin-content">
                @if ($message)
                    <p class="feedback error" role="alert">{{ $message }}</p>
                @endif
                @if (session('miniapp_content_saved'))
                    <p class="feedback success" role="status">{{ session('miniapp_content_saved') }}</p>
                @endif
                @if ($errors->any())
                    <div class="feedback error" role="alert">
                        <div>
                            @foreach ($errors->all() as $error)
                                <p>{{ $error }}</p>
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="editor-note">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/></svg>
                    <p>Nội dung và ảnh được lưu vào {{ $media->storageLabel() }}. Ảnh JPG, PNG, WebP hoặc GIF, tối đa 3 MB mỗi ảnh.</p>
                </div>

                <form method="post" enctype="multipart/form-data" action="{{ route('admin.miniapp-content.update', absolute: false) }}">
                    @csrf
                    <input type="hidden" name="revision" value="{{ $content['revision'] }}">
                    @php
                        $textValue = static function (string $key, string $default): string {
                            $value = old($key, $default);

                            return is_string($value) ? $value : '';
                        };
                    @endphp

            @include('backend-admin-tabs', ['sectionLabel' => 'Nội dung Mini App', 'sections' => ['home-header' => 'Đầu trang chủ', 'featured-events' => 'Sự kiện nổi bật']])
                    <fieldset id="home-header" class="content-section" @disabled(! $ready)>
                        <legend>Đầu trang chủ</legend>
                        <div class="settings-grid">
                            <div class="field">
                                <label for="hero-line1">Chữ vàng dòng 1</label>
                                <input id="hero-line1" name="hero[line1]" maxlength="65" required value="{{ $textValue('hero.line1', $content['hero']['line1']) }}">
                            </div>
                            <div class="field">
                                <label for="hero-line2">Chữ vàng dòng 2</label>
                                <input id="hero-line2" name="hero[line2]" maxlength="65" value="{{ $textValue('hero.line2', $content['hero']['line2']) }}">
                            </div>
                            <div class="field">
                                <label for="hero-contact">Liên hệ · Link bài viết Discourse hoặc ID topic</label>
                                <input id="hero-contact" name="hero[contact_topic]" maxlength="1024"
                                    placeholder="https://forum.alnataplus.com/t/cac-so-lien-he-khan-cap/…"
                                    value="{{ $textValue('hero.contact_topic', $content['hero']['contact_topic'] ?? '') }}">
                                <small>Dán link bài “Các số liên hệ khẩn cấp” cho nút Liên hệ cạnh ảnh đại diện. Nếu để trống, nút sẽ báo chưa có thông tin liên hệ.</small>
                            </div>
                            @foreach (['logo' => 'Logo tùy chỉnh', 'image' => 'Ảnh nền header'] as $field => $label)
                                <div class="field">
                                    <label for="hero-{{ $field }}">{{ $label }}</label>
                                    @if ($preview = $media->imageUrl($content['hero'][$field]))
                                        <img class="content-image {{ $field === 'logo' ? 'content-image--logo' : '' }}" src="{{ $preview }}" alt="{{ $label }} đang dùng">
                                    @elseif ($field === 'logo')
                                        <p class="optional">Đang dùng logo Diamond Alnata Plus chữ trắng với hiệu ứng sáng vàng.</p>
                                    @endif
                                    <input id="hero-{{ $field }}" type="file" name="hero[{{ $field }}]" accept="image/jpeg,image/png,image/webp,image/gif">
                                    @if ($preview)
                                        <label class="checkbox"><input type="checkbox" name="hero[reset_{{ $field }}]" value="1"> Dùng {{ $field === 'logo' ? 'logo' : 'ảnh nền' }} mặc định</label>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </fieldset>

                    <section id="featured-events">
                    <p>Ảnh và nội dung hiển thị theo thứ tự dưới đây. Để trống link để dùng bài viết mặc định của banner.</p>
                    @foreach (['banner-events' => $content['slides']['banner-events']] + $content['slides'] as $key => $slide)
                        <details class="admin-fold slide-fold" @if ($errors->has('slides.'.$key.'.*')) data-tab-error open @endif>
                            <summary>{{ $loop->iteration }} · {{ $slide['title'] }}</summary>
                        <fieldset class="content-section" @disabled(! $ready)>
                            <legend class="account-search-label">Slide {{ $slide['title'] }}</legend>
                            <div class="settings-grid">
                                <div class="field">
                                    <label for="{{ $key }}-title">Nhãn (tối đa 32 ký tự)</label>
                                    <input id="{{ $key }}-title" name="slides[{{ $key }}][title]" maxlength="32" required value="{{ $textValue('slides.'.$key.'.title', $slide['title']) }}">
                                    <label for="{{ $key }}-heading">Tiêu đề (tối đa {{ $bannerLimits['title'] }} ký tự)</label>
                                    <input id="{{ $key }}-heading" name="slides[{{ $key }}][heading]" maxlength="{{ $bannerLimits['title'] }}" required value="{{ $textValue('slides.'.$key.'.heading', $slide['heading']) }}">
                                    <label for="{{ $key }}-description">Mô tả (tối đa {{ $bannerLimits['body'] }} ký tự)</label>
                                    <input id="{{ $key }}-description" name="slides[{{ $key }}][description]" maxlength="{{ $bannerLimits['body'] }}" value="{{ $textValue('slides.'.$key.'.description', $slide['description']) }}">
                                    <label for="{{ $key }}-topic">Link bài viết Discourse hoặc ID topic</label>
                                    <input id="{{ $key }}-topic" name="slides[{{ $key }}][topic]" maxlength="1024" placeholder="https://forum.alnataplus.com/t/ten-bai-viet/93" value="{{ $textValue('slides.'.$key.'.topic', $slide['topic'] ?? '') }}">
                                </div>
                                <div class="field">
                                    <label for="{{ $key }}-image">Ảnh slide</label>
                                    @if ($preview = $media->imageUrl($slide['image']))
                                        <img class="content-image" src="{{ $preview }}" alt="Ảnh đang dùng cho slide {{ $slide['title'] }}" loading="lazy">
                                    @endif
                                    <input id="{{ $key }}-image" type="file" name="slides[{{ $key }}][image]" accept="image/jpeg,image/png,image/webp,image/gif">
                                    @if ($preview)
                                        <label class="checkbox"><input type="checkbox" name="slides[{{ $key }}][reset_image]" value="1"> Dùng ảnh slide mặc định</label>
                                    @endif
                                </div>
                            </div>
                        </fieldset>
                        </details>
                    @endforeach
                    </section>

                    <div class="sticky-save">
                        <button type="submit" @disabled(! $ready)>Lưu giao diện Mini App</button>
                    </div>
                </form>

                <footer class="admin-footer">
                    <span>Celadon Admin Console · Giao diện Mini App</span>
                    <span>{{ auth('backend_admin')->user()?->email }}</span>
                </footer>
            </main>
        </div>
    </div>
</body>
</html>
