<!doctype html>
<html lang="vi">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Banner &amp; Popup</title>
<link rel="stylesheet" href="/backend-admin.css">
<style>
.campaign-layout{display:grid;grid-template-columns:minmax(0,1.2fr) minmax(0,.8fr);gap:20px;align-items:start}.campaign-card{background:#fff;border:1px solid #d8e1dd;border-radius:14px;padding:20px;min-width:0}.campaign-fields{display:grid;gap:12px}.campaign-fields label{display:grid;gap:5px;font-weight:600}.campaign-fields input,.campaign-fields select,.campaign-fields textarea{border:1px solid #cbd7d3;border-radius:8px;min-height:42px;padding:10px;width:100%;box-sizing:border-box;font:inherit}.campaign-row{display:flex;gap:14px;align-items:flex-start;border-bottom:1px solid #e4eae7;padding:14px 0}.campaign-row img{width:100px;height:80px;object-fit:cover;border-radius:8px}.campaign-row>div{flex:1;min-width:0;overflow-wrap:anywhere}.campaign-row p{margin:5px 0}.campaign-actions{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:20px}.campaign-button{display:inline-flex;align-items:center;justify-content:center;border:1px solid #b7cbc4;border-radius:9px;padding:10px 14px;background:white;color:#0a655b;text-decoration:none;cursor:pointer;font-weight:600}.campaign-button.primary{background:#08786c;color:white;border-color:#08786c}.campaign-card h2{margin-top:0}.campaign-dates{display:grid;grid-template-columns:1fr 1fr;gap:12px}.campaign-badge{font-size:12px;background:#e4f3ed;color:#0a655b;border-radius:14px;padding:4px 8px;display:inline-block}@media(max-width:900px){.campaign-layout{grid-template-columns:1fr}}@media(max-width:450px){.campaign-dates{grid-template-columns:1fr}.campaign-row img{width:72px;height:64px}}
</style></head>
<body class="admin-body"><div class="admin-shell">@include('backend-admin-nav')
<div class="admin-main"><header class="topbar"><div class="topbar-heading"><h1>Banner &amp; Popup</h1><p class="topbar-subtitle">Quản lý sự kiện nổi bật và chiến dịch hiển thị trong Mini App.</p></div></header>
<main class="admin-content">
@if(session('saved'))<p class="feedback success" role="status">{{session('saved')}}</p>@endif
@if($errors->any())<div class="feedback error" role="alert">@foreach($errors->all() as $error)<p>{{$error}}</p>@endforeach</div>@endif
<div class="campaign-actions"><a class="campaign-button {{$kind==='banner'?'primary':''}}" href="{{route('admin.campaigns.index',['kind'=>'banner'])}}">Sự kiện nổi bật</a><a class="campaign-button {{$kind==='popup'?'primary':''}}" href="{{route('admin.campaigns.index',['kind'=>'popup'])}}">Popup</a></div>
@php
$states=['draft'=>'Bản nháp','active'=>'Hoạt động','paused'=>'Tạm ngừng','ended'=>'Kết thúc'];
$targets=['all'=>'Tất cả tài khoản Zalo','residents'=>'Cư dân có căn hộ','guest'=>'Khách vãng lai','role'=>'Vai trò','building'=>'Tòa nhà','apartment'=>'Căn hộ (ID)','group'=>'Nhóm (ID)','user'=>'Tài khoản (ID)'];
$frequencies=['once'=>'Một lần/tài khoản/chiến dịch','daily'=>'Một lần/ngày','session'=>'Mỗi phiên mới','limited'=>'Tối đa N phiên'];
$val=fn($key,$fallback=null)=>old($key,$edit->{$key}??$fallback);
$dateVal=fn($key)=>old($key,isset($edit->{$key})?\Illuminate\Support\Carbon::parse($edit->{$key},'UTC')->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i'):'');
@endphp
<div class="campaign-layout"><section class="campaign-card"><div class="campaign-actions"><h2 style="margin:0;flex:1">{{$kind==='banner'?'Danh sách banner':'Danh sách popup'}}</h2><a class="campaign-button" href="{{route('admin.campaigns.index',['kind'=>$kind])}}">+ Tạo mới</a></div>
@forelse($rows as $row)
@php
$state=$row->status==='active'&&$row->ends_at&&now()->gte($row->ends_at)?'Hết hạn':($row->status==='active'&&$row->starts_at&&now()->lt($row->starts_at)?'Đã lên lịch':($states[$row->status]??$row->status));
$stat=$stats->get($row->id);
@endphp
<div class="campaign-row">
@if($row->image_mime)<img loading="lazy" src="{{route('admin.campaigns.image',$row->id)}}" alt="">@endif
<div><strong>{{$row->title}}</strong><p><span class="campaign-badge">{{$state}}</span> · {{$targets[$row->target_type]??$row->target_type}} {{$row->target_value}} · Thứ tự {{$row->sort_order}}</p>
@if($kind==='popup')<p>{{$frequencies[$row->frequency]}} · {{$stat->people??0}} người · {{$stat->views??0}} lượt · {{$stat->clicks??0}} bấm · {{$stat->dismissals??0}} đóng</p>@endif
@if($row->status!=='ended')<a class="campaign-button" href="{{route('admin.campaigns.index',['kind'=>$kind,'edit'=>$row->id])}}">Chỉnh sửa</a>@endif
</div></div>
@empty<p>Chưa có chiến dịch.</p>@endforelse
{{$rows->links()}}
</section>
<section class="campaign-card"><h2>{{$edit?'Chỉnh sửa':'Tạo'}} {{$kind==='banner'?'banner':'popup'}}</h2>
<form class="campaign-fields" method="post" enctype="multipart/form-data" action="{{$edit?route('admin.campaigns.update',$edit->id):route('admin.campaigns.create')}}">
@csrf<input type="hidden" name="kind" value="{{$kind}}">
<label>Tiêu đề<input required maxlength="100" name="title" value="{{$val('title')}}"></label>
<label>Nội dung<textarea name="body" rows="4" maxlength="2000">{{$val('body')}}</textarea></label>
<label>Hình ảnh (JPG/PNG/WebP, tối đa 1 MB)<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
@if($edit?->image_mime)<small>Giữ ảnh hiện tại nếu không chọn ảnh mới.</small>@endif
<label>Đối tượng<select name="target_type">@foreach($targets as $key=>$label)<option value="{{$key}}" @selected($val('target_type','all')===$key)>{{$label}}</option>@endforeach</select></label>
<label>Giá trị đối tượng<input name="target_value" maxlength="100" value="{{$val('target_value')}}" placeholder="owner, A6, ID căn hộ/nhóm/user"></label>
<small>Vai trò: owner, co_owner, tenant_representative, resident; tòa nhập đúng mã; căn hộ, nhóm, user nhập ID trong Admin. Bỏ trống với tất cả/cư dân/khách.</small>
<label>Nút dẫn tới<select name="destination">@foreach([''=>'Không có','topic'=>'Bài viết Discourse','minicrm'=>'Căn hộ','service-requests'=>'Yêu cầu dịch vụ','requests'=>'Yêu cầu của tôi','forum'=>'Diễn đàn','notifications'=>'Thông báo'] as $key=>$label)<option value="{{$key}}" @selected(($val('destination','')??'')===$key)>{{$label}}</option>@endforeach</select></label>
<label>ID bài viết (khi chọn Discourse)<input type="number" min="1" name="topic_id" value="{{$val('topic_id')}}"></label>
@if($kind==='popup')
<label>Tần suất<select name="frequency">@foreach($frequencies as $key=>$label)<option value="{{$key}}" @selected($val('frequency','once')===$key)>{{$label}}</option>@endforeach</select></label>
<label>Số lần tối đa (chế độ N phiên)<input type="number" min="1" max="100" required name="max_views" value="{{$val('max_views',1)}}"></label>
@else<input type="hidden" name="frequency" value="once"><input type="hidden" name="max_views" value="1">@endif
<div class="campaign-dates"><label>Bắt đầu (VN)<input type="datetime-local" name="starts_at" value="{{$dateVal('starts_at')}}"></label><label>Kết thúc (VN)<input type="datetime-local" name="ends_at" value="{{$dateVal('ends_at')}}"></label></div>
<label>Thứ tự<input required type="number" min="0" max="10000" name="sort_order" value="{{$val('sort_order',0)}}"></label>
<label>Trạng thái<select name="status">@foreach($states as $key=>$label)<option value="{{$key}}" @selected($val('status','draft')===$key)>{{$label}}</option>@endforeach</select></label>
<button class="campaign-button primary" type="submit">Lưu chiến dịch</button>
</form></section></div></main></div></div></body></html>
