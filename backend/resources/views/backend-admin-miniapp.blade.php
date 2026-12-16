<section class="card settings-card panel" id="discourse-miniapp" aria-labelledby="discourse-miniapp-title">
    <div class="panel-head">
        <span class="panel-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M21 11.5a8.4 8.4 0 0 1-9 8.4 8.8 8.8 0 0 1-3.9-.9L3 20l1-4.1A8.4 8.4 0 1 1 21 11.5Z"/><path d="M8 10h8M8 14h5"/></svg>
        </span>
        <div>
            <h2 id="discourse-miniapp-title">Discourse cho Mini App</h2>
            <p class="optional">Chọn chuyên mục và bài viết sẽ mở từ Mini App.</p>
        </div>
    </div>

    <div class="panel-body">
        @if (config('bridge.discourse.provision_via_api'))
            <p class="optional">Mini App cấp tài khoản bằng API Key và API Username trong mục kết nối Discourse ở trên.</p>
        @elseif (config('bridge.discourse.use_native_oidc'))
            <p class="optional">Mini App dùng luồng OpenID Connect hiện có trên diễn đàn và quay lại bài viết sau khi đăng nhập.</p>
        @else
            @if (config('bridge.discourse.use_miniapp_zalo_session'))
                <p class="optional">Mini App dùng danh tính Zalo đã xác minh để đăng nhập DiscourseConnect.</p>
            @endif
            <p class="optional">URL đăng nhập DiscourseConnect <code>{{ route('auth.discourse') }}</code></p>
        @endif

        <div class="callout" id="discourse-category-directory">
            <p><a href="{{ route('admin.discourse-categories', absolute: false) }}#discourse-category-directory">Lấy link chuyên mục từ Discourse</a></p>
            @if ($discourseCategoryDirectory !== null)
                @if (isset($discourseCategoryDirectory['error']))
                    <p class="feedback error" role="alert">{{ $discourseCategoryDirectory['error'] }}</p>
                @elseif ($discourseCategoryDirectory['links'] === [])
                    <p class="feedback" role="status">API Discourse chưa trả về chuyên mục nào có link.</p>
                @else
                    <p class="optional">Sao chép link rồi dán vào <a href="#discourse-category-fields">ô chuyên mục tương ứng</a> và lưu cấu hình.</p>
                    <div class="settings-grid">
                        @foreach ($discourseCategoryDirectory['links'] as $categoryLink)
                            <div class="field">
                                <label for="discourse-category-link-{{ $categoryLink['id'] }}">
                                    {{ $categoryLink['name'] }}
                                    @if ($categoryLink['restricted'])
                                        <span class="optional">(Giới hạn quyền xem)</span>
                                    @endif
                                </label>
                                <input id="discourse-category-link-{{ $categoryLink['id'] }}" type="url" readonly value="{{ $categoryLink['url'] }}">
                            </div>
                        @endforeach
                    </div>
                @endif
            @endif
        </div>

        <form class="form-stack" method="post" action="{{ route('admin.discourse-miniapp', absolute: false) }}">
            @csrf
            <div class="settings-grid">
                <div class="field">
                    <label for="discourse-public-url">URL HTTPS của diễn đàn</label>
                    <input id="discourse-public-url" type="url" name="discourse_url"
                        value="{{ $textValue('discourse_url', $discourse['base_url']) }}" placeholder="https://forum.example.com">
                </div>
                @unless (config('bridge.discourse.provision_via_api') || config('bridge.discourse.use_native_oidc'))
                    <div class="field">
                        <label for="discourse-connect-secret">Khóa DiscourseConnect</label>
                        <span class="secret-control">
                            <input id="discourse-connect-secret" type="password" name="discourse_secret" autocomplete="new-password"
                                placeholder="{{ $discourse['has_secret'] ? 'Đã có khóa · để trống để giữ lại' : '' }}">
                            @include('backend-admin-secret-toggle', ['secretToggleFor' => 'discourse-connect-secret'])
                        </span>
                        @if ($discourse['has_secret'])
                            @include('backend-admin-copy-credential', ['credentialService' => 'discourse_miniapp', 'credentialField' => 'secret', 'credentialLabel' => 'Khóa DiscourseConnect'])
                        @endif
                    </div>
                @endunless
            </div>

            @foreach (['categories' => 'Chuyên mục', 'banners' => 'Banner trang chủ'] as $group => $groupLabel)
                @php($isCategory = $group === 'categories')
                @php($fieldGroup = $isCategory ? 'categories' : 'topics')
                <details class="admin-fold" @if ($isCategory) id="discourse-category-fields" @endif>
                    <summary>{{ $groupLabel }} · {{ count($topicCatalog[$group]) }}</summary>
                    <fieldset class="field-group">
                    <legend class="account-search-label">{{ $groupLabel }}</legend>
                    <p class="optional">{{ $isCategory
                        ? 'Dán link chuyên mục, ví dụ https://forum.example.com/c/ban-quan-tri/12, để mở toàn bộ chủ đề trong mục đó.'
                        : 'Link hoặc ID mặc định của từng banner. Link trong Sự kiện nổi bật được ưu tiên.' }}</p>
                    <div class="settings-grid">
                        @foreach ($topicCatalog[$group] as $topic)
                            @php($key = $topic['key'])
                            @php($value = $discourse[$fieldGroup][$key] ?? '')
                            <div class="field">
                                <label for="discourse-{{ $key }}">{{ $topic['label'] }}</label>
                                <input id="discourse-{{ $key }}" name="{{ $fieldGroup }}[{{ $key }}]"
                                    value="{{ $textValue($fieldGroup.'.'.$key, $isCategory && $value !== '' ? $discourse['base_url'].$value : $value) }}"
                                    placeholder="{{ $isCategory ? 'Link chuyên mục' : 'Link topic hoặc ID' }}">
                                @error($fieldGroup.'.'.$key, 'discourse_miniapp')
                                    <p class="feedback error" role="alert">{{ $message }}</p>
                                @enderror
                            </div>
                        @endforeach
                    </div>
                </fieldset>
                </details>
            @endforeach

            @foreach ($errors->getBag('discourse_miniapp')->messages() as $field => $messages)
                @if (! str_starts_with($field, 'topics.') && ! str_starts_with($field, 'categories.'))
                    @foreach ($messages as $message)
                        <p class="feedback error" role="alert">{{ $message }}</p>
                    @endforeach
                @endif
            @endforeach
            @if (session('discourse_saved'))
                <p class="feedback success" role="status">{{ session('discourse_saved') }}</p>
            @endif
            <div class="actions"><button type="submit">Lưu cấu hình Discourse</button></div>
        </form>
    </div>
</section>

<section class="card settings-card panel" id="glpi-miniapp" aria-labelledby="glpi-miniapp-title">
    <div class="panel-head">
        <span class="panel-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7V5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v2"/><rect x="3" y="7" width="18" height="13" rx="2"/><path d="M8 12h8M8 16h5"/></svg>
        </span>
        <div>
            <h2 id="glpi-miniapp-title">GLPI cho Mini App</h2>
            <p class="optional">Kết nối luồng đăng nhập hỗ trợ kỹ thuật.</p>
        </div>
    </div>

    <div class="panel-body">
        @if (config('services.glpi.zalo_login_url'))
            <p class="optional">Mini App đang dùng URL đăng nhập trực tiếp qua Zalo từ cấu hình máy chủ.</p>
        @else
            <p class="optional">Dán URL của nút đăng nhập SAML vào GLPI. Tài khoản được nhận diện bằng mã người dùng cố định trong Authentik.</p>
            <form class="form-stack" method="post" action="{{ route('admin.glpi-miniapp', absolute: false) }}">
                @csrf
                <div class="field">
                    <label for="glpi-sso-url">URL đăng nhập SAML của GLPI</label>
                    <input id="glpi-sso-url" type="url" name="glpi_sso_url" required value="{{ $textValue('glpi_sso_url', $glpiSsoUrl) }}">
                    @error('glpi_sso_url', 'glpi_miniapp')
                        <p class="feedback error" role="alert">{{ $message }}</p>
                    @enderror
                </div>
                @if (session('glpi_sso_saved'))
                    <p class="feedback success" role="status">{{ session('glpi_sso_saved') }}</p>
                @endif
                <div class="actions"><button type="submit">Lưu đăng nhập GLPI</button></div>
            </form>
        @endif
    </div>
</section>

<section class="card settings-card panel" id="authentik-provider" aria-labelledby="authentik-provider-title">
    <div class="panel-head">
        <span class="panel-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-3.7 8-10V5l-8-3-8 3v7c0 6.3 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/></svg>
        </span>
        <div>
            <h2 id="authentik-provider-title">Provider Authentik OAuth2/OIDC</h2>
            <p class="optional">Redirect URI (Strict) <code>{{ route('auth.authentik.callback') }}</code></p>
        </div>
    </div>

    <div class="panel-body">
        <form class="form-stack" method="post" action="{{ route('admin.authentik-provider', absolute: false) }}">
            @csrf
            <div class="settings-grid">
                <div class="field">
                    <label for="oidc-url">URL HTTPS của Authentik</label>
                    <input id="oidc-url" type="url" name="oidc_url" required value="{{ $textValue('oidc_url', $provider['base_url']) }}"
                        placeholder="https://authentik.example.com">
                </div>
                <div class="field">
                    <label for="oidc-slug">Slug ứng dụng</label>
                    <input id="oidc-slug" name="oidc_slug" required value="{{ $textValue('oidc_slug', $provider['slug']) }}">
                </div>
                <div class="field">
                    <label for="oidc-client-id">Client ID</label>
                    <input id="oidc-client-id" name="oidc_client_id" required value="{{ $textValue('oidc_client_id', $provider['client_id']) }}">
                </div>
                <div class="field">
                    <label for="oidc-client-secret">Client Secret</label>
                    <span class="secret-control">
                        <input id="oidc-client-secret" type="password" name="oidc_client_secret" autocomplete="new-password"
                            placeholder="{{ $provider['has_secret'] ? 'Đã lưu · để trống để giữ lại' : '' }}">
                        @include('backend-admin-secret-toggle', ['secretToggleFor' => 'oidc-client-secret'])
                    </span>
                    @if ($provider['has_secret'])
                        @include('backend-admin-copy-credential', ['credentialService' => 'authentik_provider', 'credentialField' => 'client_secret', 'credentialLabel' => 'Client Secret'])
                    @endif
                </div>
            </div>
            <div class="field">
                <label for="oidc-signing-key">Chứng chỉ PEM hoặc khóa công khai RSA</label>
                <textarea id="oidc-signing-key" name="oidc_signing_key" rows="4" spellcheck="false"
                    placeholder="{{ $provider['has_signing_key'] ? 'Đã lưu · để trống để giữ lại' : '-----BEGIN CERTIFICATE-----' }}"></textarea>
                @if ($provider['has_signing_key'])
                    @include('backend-admin-copy-credential', ['credentialService' => 'authentik_provider', 'credentialField' => 'signing_key', 'credentialLabel' => 'Chứng chỉ / khóa công khai'])
                @endif
            </div>
            <input type="hidden" name="oidc_enabled" value="0">
            <label class="switch">
                <input type="checkbox" name="oidc_enabled" value="1" @checked(old('oidc_enabled', $provider['enabled']))>
                <span>Bật đăng nhập Authentik</span>
            </label>
            @foreach ($errors->getBag('authentik_provider')->all() as $message)
                <p class="feedback error" role="alert">{{ $message }}</p>
            @endforeach
            @if (session('authentik_saved'))
                <p class="feedback success" role="status">{{ session('authentik_saved') }}</p>
            @endif
            <div class="actions"><button type="submit">Lưu Provider Authentik</button></div>
        </form>
    </div>
</section>
