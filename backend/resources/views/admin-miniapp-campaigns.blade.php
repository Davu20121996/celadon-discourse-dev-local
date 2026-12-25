<!doctype html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Banner &amp; Popup · Celadon Admin</title>
    <link rel="stylesheet" href="/backend-admin.css?v={{ filemtime(public_path('backend-admin.css')) }}">
    <link rel="stylesheet" href="/community-banner.css?v={{ filemtime(public_path('community-banner.css')) }}">
    <link rel="stylesheet" href="/campaign-display.css?v={{ filemtime(public_path('campaign-display.css')) }}">
    <link rel="stylesheet" href="/backend-admin-campaigns.css?v={{ filemtime(public_path('backend-admin-campaigns.css')) }}">
    <script src="/backend-admin-campaigns.js?v={{ filemtime(public_path('backend-admin-campaigns.js')) }}" defer></script>
</head>
<body class="admin-body">
<div class="admin-shell">
    @include('backend-admin-nav')
    <div class="admin-main">
        <header class="topbar">
            <div class="topbar-heading">
                <h1>Banner &amp; Popup</h1>
                <p class="topbar-subtitle">Quản lý sự kiện nổi bật và thông báo hiển thị trên Mini App.</p>
            </div>
            <div class="topbar-actions"><a class="button secondary" href="{{ route('admin.miniapp-content.edit') }}">Chỉnh giao diện Mini App</a></div>
        </header>
        <main class="admin-content campaign-admin">
            @if(session('saved'))<p class="feedback success" role="status">{{ session('saved') }}</p>@endif
            @if($errors->any())<div class="feedback error" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
            <nav class="campaign-tabs" aria-label="Loại chiến dịch">
                <a href="{{ route('admin.campaigns.index',['kind'=>'banner']) }}" @if($kind==='banner') aria-current="page" @endif>Sự kiện nổi bật</a>
                <a href="{{ route('admin.campaigns.index',['kind'=>'popup']) }}" @if($kind==='popup') aria-current="page" @endif>Popup</a>
            </nav>
            @php
                $states=['draft'=>'Bản nháp','active'=>'Hoạt động','paused'=>'Tạm ngừng','ended'=>'Kết thúc'];
                $targets=['all'=>'Tất cả tài khoản Zalo','residents'=>'Cư dân có căn hộ','guest'=>'Khách vãng lai','role'=>'Vai trò','building'=>'Tòa nhà','apartment'=>'Căn hộ (ID)','group'=>'Nhóm (ID)','user'=>'Tài khoản (ID)'];
                $frequencies=['once'=>'Một lần/tài khoản/chiến dịch','daily'=>'Một lần/ngày','session'=>'Mỗi phiên mới','limited'=>'Tối đa N phiên'];
                $val=fn($key,$fallback=null)=>old($key,$edit->{$key}??$fallback);
                $dateVal=fn($key)=>old($key,isset($edit->{$key})?\Illuminate\Support\Carbon::parse($edit->{$key},'UTC')->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'):'');
                $isPopup=$kind==='popup';
                $previewImage=$edit?->image_mime?route('admin.campaigns.image',$edit->id):null;
                $bannerPreviewImage=$previewImage??asset('diamond-residences.webp');
                $defaultBannerBadge=\App\MiniAppContent\CampaignText::DEFAULT_BANNER_BADGE;
                $bannerBadge=$val('badge',$defaultBannerBadge);
                $selectedKind=$isPopup?'popup':'banner';
            @endphp
            <div class="campaign-layout">
                <section class="campaign-card campaign-library">
                    <div class="campaign-card-heading">
                        <div><h2>{{ $isPopup?'Danh sách popup':'Danh sách banner' }}</h2><p>{{ $rows->total() }} chiến dịch</p></div>
                        @if($edit)<a class="button secondary" href="{{ route('admin.campaigns.index',['kind'=>$kind]) }}#campaign-editor">+ Tạo mới</a>@endif
                    </div>
                    @forelse($rows as $row)
                        @php
                            $expired=$row->status==='active'&&$row->ends_at&&now()->gte($row->ends_at);
                            $scheduled=$row->status==='active'&&$row->starts_at&&now()->lt($row->starts_at);
                            $state=$expired?'Hết hạn':($scheduled?'Đã lên lịch':($states[$row->status]??$row->status));
                            $tone=$expired?'ended':($scheduled?'scheduled':$row->status);
                            $stat=$stats->get($row->id);
                        @endphp
                        <article class="campaign-item {{ $edit?->id===$row->id?'is-selected':'' }}">
                            <div class="campaign-thumbnail">
                                @if($row->image_mime)
                                    <img loading="lazy" src="{{ route('admin.campaigns.image',$row->id) }}" alt="">
                                @else
                                    <span aria-hidden="true">{{ $isPopup?'Popup':'Banner' }}</span>
                                @endif
                            </div>
                            <div class="campaign-item-info">
                                <div class="campaign-item-title"><strong>{{ $row->title }}</strong><span class="campaign-badge campaign-badge--{{ $tone }}">{{ $state }}</span></div>
                                <p>{{ $targets[$row->target_type]??$row->target_type }} {{ $row->target_value }}</p>
                                <p>Thứ tự {{ $row->sort_order }} @if($isPopup)· {{ $frequencies[$row->frequency]??$row->frequency }}@endif</p>
                                @if($isPopup)<div class="campaign-stats"><span><strong>{{ $stat->people??0 }}</strong> người</span><span><strong>{{ $stat->views??0 }}</strong> lượt xem</span><span><strong>{{ $stat->clicks??0 }}</strong> bấm</span><span><strong>{{ $stat->dismissals??0 }}</strong> đóng</span></div>@endif
                                @if($row->status!=='ended')<a class="button secondary campaign-edit-link" href="{{ route('admin.campaigns.index',['kind'=>$kind,'edit'=>$row->id]) }}#campaign-editor">{{ $edit?->id===$row->id?'Đang chỉnh sửa':'Chỉnh sửa' }}</a>@endif
                            </div>
                        </article>
                    @empty
                        <div class="campaign-empty"><strong>Chưa có {{ $selectedKind }}</strong><p>Tạo chiến dịch đầu tiên bằng biểu mẫu bên cạnh.</p></div>
                    @endforelse
                    <div class="campaign-pages">{{ $rows->links() }}</div>
                </section>

                <div class="campaign-editor-area" id="campaign-editor">
                    <section class="campaign-card campaign-editor">
                        <div class="campaign-card-heading">
                            <div><h2>{{ $edit?'Chỉnh sửa':'Tạo mới' }} {{ $selectedKind }}</h2><p>{{ $edit?'Cập nhật nội dung và thiết lập hiển thị.':'Điền nội dung trước, sau đó chọn đối tượng và thời gian.' }}</p></div>
                            <a class="button secondary" href="#campaign-preview">Xem trước</a>
                        </div>
                        <form class="campaign-form" data-campaign-form method="post" enctype="multipart/form-data" action="{{ $edit?route('admin.campaigns.update',$edit->id):route('admin.campaigns.create') }}">
                            @csrf
                            <input type="hidden" name="kind" value="{{ $kind }}">
                            <fieldset class="campaign-form-section">
                                <legend>Nội dung</legend>
                                @unless($isPopup)
                                    <label><span class="campaign-field-heading"><span>Nhãn banner</span><small data-count="badge">{{ mb_strlen((string)$bannerBadge) }}/{{ $limits['badge'] }} ký tự</small></span><input maxlength="{{ $limits['badge'] }}" name="badge" value="{{ $bannerBadge }}" placeholder="{{ $defaultBannerBadge }}"></label>
                                    <small>Dòng nhãn nhỏ phía trên tiêu đề. Để trống để dùng nhãn mặc định.</small>
                                @endunless
                                <label><span class="campaign-field-heading"><span>Tiêu đề <span class="campaign-required">*</span></span><small data-count="title">{{ mb_strlen((string)$val('title','')) }}/{{ $limits['title'] }} ký tự</small></span><input required maxlength="{{ $limits['title'] }}" name="title" value="{{ $val('title') }}" placeholder="Nhập tiêu đề"></label>
                                <label><span class="campaign-field-heading"><span>Nội dung</span><small data-count="body">{{ mb_strlen((string)$val('body','')) }}/{{ $limits['body'] }} ký tự</small></span><textarea name="body" rows="4" maxlength="{{ $limits['body'] }}" placeholder="Thông tin hiển thị cho cư dân">{{ $val('body') }}</textarea></label>
                                <label>Hình ảnh<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
                                <small>JPG, PNG hoặc WebP · Tối đa 1 MB. {{ $isPopup?'Ảnh giữ nguyên tỷ lệ; nếu không có ảnh, popup dùng ảnh nền và logo Diamond mặc định.':'Khuyến nghị ảnh vuông hoặc có chủ thể ở giữa; banner hiển thị ảnh bên phải.' }}</small>
                                @if($previewImage)<small>Giữ ảnh hiện tại nếu không chọn ảnh mới.</small>@endif
                                <small class="campaign-image-error" data-image-error hidden role="status"></small>
                                <label>Nút dẫn tới<select name="destination">@foreach([''=>'Không có','topic'=>'Bài viết Discourse','minicrm'=>'Căn hộ','service-requests'=>'Yêu cầu dịch vụ','requests'=>'Yêu cầu của tôi','forum'=>'Diễn đàn','notifications'=>'Thông báo'] as $key=>$label)<option value="{{ $key }}" @selected(($val('destination','')??'')===$key)>{{ $label }}</option>@endforeach</select></label>
                                <label data-topic-field>ID bài viết Discourse<input type="number" min="1" name="topic_id" value="{{ $val('topic_id') }}"></label>
                            </fieldset>
                            <fieldset class="campaign-form-section">
                                <legend>Đối tượng &amp; tần suất</legend>
                                <label>Đối tượng<select name="target_type">@foreach($targets as $key=>$label)<option value="{{ $key }}" @selected($val('target_type','all')===$key)>{{ $label }}</option>@endforeach</select></label>
                                <div class="campaign-dependent" data-target-field>
                                    <label>Giá trị đối tượng<input name="target_value" maxlength="100" value="{{ $val('target_value') }}" placeholder="owner, A6, ID căn hộ/nhóm/user"></label>
                                    <small data-target-hint>Vai trò: owner, co_owner, tenant_representative, resident; tòa nhập đúng mã; căn hộ, nhóm, user nhập ID trong Admin.</small>
                                </div>
                                @if($isPopup)
                                    <label>Tần suất<select name="frequency">@foreach($frequencies as $key=>$label)<option value="{{ $key }}" @selected($val('frequency','once')===$key)>{{ $label }}</option>@endforeach</select></label>
                                    <label data-limited-field>Số lần tối đa (chế độ N phiên)<input type="number" min="1" max="100" required name="max_views" value="{{ $val('max_views',1) }}"></label>
                                @else
                                    <input type="hidden" name="frequency" value="once"><input type="hidden" name="max_views" value="1">
                                @endif
                            </fieldset>
                            <fieldset class="campaign-form-section">
                                <legend>Lịch hiển thị</legend>
                                <div class="campaign-dates">
                                    <label>Bắt đầu (giờ Việt Nam)<input type="datetime-local" name="starts_at" value="{{ $dateVal('starts_at') }}"></label>
                                    <label>Kết thúc (giờ Việt Nam)<input type="datetime-local" name="ends_at" value="{{ $dateVal('ends_at') }}"></label>
                                </div>
                                <small>Để trống ngày bắt đầu hoặc kết thúc nếu không giới hạn theo mốc đó.</small>
                                <div class="campaign-dates">
                                    <label>Trạng thái<select name="status">@foreach($states as $key=>$label)<option value="{{ $key }}" @selected($val('status','draft')===$key)>{{ $label }}</option>@endforeach</select></label>
                                    <label>Thứ tự<input required type="number" min="0" max="10000" name="sort_order" value="{{ $val('sort_order',0) }}"></label>
                                </div>
                            </fieldset>
                            <div class="campaign-form-actions">
                                @if($edit)<a class="button secondary" href="{{ route('admin.campaigns.index',['kind'=>$kind]) }}">Hủy chỉnh sửa</a>@endif
                                <button class="button" type="submit">Lưu chiến dịch</button>
                            </div>
                        </form>
                    </section>
                    <aside class="campaign-card campaign-preview-card" id="campaign-preview" aria-label="Xem trước giao diện Mini App">
                        <div class="campaign-card-heading"><div><h2>Xem trước trên Mini App</h2><p>Cập nhật theo nội dung đang chỉnh, chưa phát hành.</p></div></div>
                        <div class="campaign-device {{ $isPopup?'campaign-device--popup':'' }}">
                            <div class="campaign-device-header">Diamond Alnata Plus</div>
                            <div class="campaign-device-content">
                                @if($isPopup)
                                    <div class="campaign-popup campaign-preview-popup {{ $previewImage?'campaign-has-image':'' }}" data-preview-card>
                                        <div class="campaign-popup-brand"><span class="campaign-popup-wordmark" aria-hidden="true"></span><span class="campaign-close" aria-hidden="true">×</span></div>
                                        <div class="campaign-popup-scroll">
                                            <img class="campaign-popup-photo" data-preview-image data-original="{{ $previewImage }}" @if($previewImage) src="{{ $previewImage }}" @else hidden @endif alt="">
                                            <div class="campaign-popup-copy"><h2 data-preview-title>{{ $val('title')?:'Tiêu đề popup' }}</h2><p data-preview-body @unless($val('body'))hidden @endunless>{{ $val('body') }}</p></div>
                                        </div>
                                        <div class="campaign-popup-actions"><span class="campaign-primary" data-preview-action @unless($val('destination'))hidden @endunless>Xem chi tiết <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12h17m-7-6 7 6-7 6"/></svg></span><span class="campaign-secondary">Đóng</span></div>
                                    </div>
                                @else
                                    <h3 class="campaign-device-section">Sự kiện nổi bật</h3>
                                    <div class="banner-frame"><article class="banner-card campaign-preview-banner" data-preview-card>
                                        <img data-preview-image data-original="{{ $bannerPreviewImage }}" src="{{ $bannerPreviewImage }}" alt="">
                                        <span class="banner-accent" aria-hidden="true"></span>
                                        <span class="banner-copy"><span class="banner-badge"><span aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18"/></svg></span><span class="banner-badge-label" data-preview-badge data-default="{{ $defaultBannerBadge }}">{{ $bannerBadge ?: $defaultBannerBadge }}</span></span><strong data-preview-title>{{ $val('title')?:'Tiêu đề banner' }}</strong><span class="banner-description" data-preview-body @unless($val('body'))hidden @endunless>{{ $val('body') }}</span><span class="banner-link" data-preview-action @unless($val('destination'))hidden @endunless>Xem chi tiết <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12h17m-7-6 7 6-7 6"/></svg></span></span>
                                    </article></div>
                                @endif
                            </div>
                        </div>
                        <p class="campaign-preview-note">Bản xem trước không gửi thông báo, không tính lượt xem và không thay đổi trạng thái chiến dịch.</p>
                        <a class="campaign-back-to-editor" href="#campaign-editor">Quay lại biểu mẫu</a>
                    </aside>
                </div>
            </div>
        </main>
    </div>
</div>
</body>
</html>
