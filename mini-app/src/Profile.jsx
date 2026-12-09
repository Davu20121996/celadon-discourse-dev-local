import { useEffect, useState } from 'react';
import { AccountAvatar } from './icons';
import { openZaloPermissionSettings } from './miniapp-api';

const sessionMessages = {
  loading: 'Đang xác minh tài khoản cư dân.',
  verified: 'Đã xác minh danh tính Zalo.',
  failed: 'Chưa xác minh được tài khoản cư dân. Bạn vẫn có thể xem thông báo và bài viết công khai.',
  preview: 'Mở Diamond A6 trong Zalo để xem trạng thái hồ sơ cư dân.',
};

export function Profile({ session }) {
  const { saving, error, phoneNotice, forumError, member, cancelProfileSync, syncProfile } = session;
  const [settingsError, setSettingsError] = useState('');

  useEffect(() => cancelProfileSync, [cancelProfileSync]);

  return (
    <>
      <section className="surface profile-summary" aria-labelledby="profile-title" aria-busy={session.status === 'loading'}>
        <AccountAvatar member={session.member} />
        <div>
          <h2 id="profile-title">{session.member?.display_name ?? 'Hồ sơ cư dân'}</h2>
          <p role="status">{sessionMessages[session.status]}</p>
        </div>
      </section>
      {session.status === 'failed' && !saving && (
        <button type="button" className="secondary-button" onClick={session.retry}>Thử lại</button>
      )}
      {session.status === 'verified' && session.forumProfileAvailable === false && (
        <p role="status">Tính năng đồng bộ hồ sơ diễn đàn hiện chưa sẵn sàng.</p>
      )}
      {session.status === 'verified' && session.forumProfileAvailable !== false && (
        <section className="surface flow-card" aria-labelledby="forum-profile-heading" aria-busy={saving}>
          <h2 id="forum-profile-heading">Hồ sơ diễn đàn</h2>
          {member?.forum_profile_synced ? <p>Hồ sơ đã đồng bộ với diễn đàn.</p> : (
            <p role="status">{forumError || (member?.display_name ? 'Hồ sơ Zalo đã lưu. Tài khoản diễn đàn chưa đồng bộ.'
              : 'Chia sẻ tên và ảnh Zalo để tạo hồ sơ diễn đàn. Số điện thoại dùng để Ban Quản trị đối chiếu và là tùy chọn.')}</p>
          )}
          {member?.display_name && !member.avatar && <p>Zalo chưa trả ảnh đại diện. Bạn có thể thử cập nhật lại.</p>}
          <button type="button" className="secondary-button" disabled={saving}
            onClick={() => syncProfile(member?.display_name || member?.phone_verified ? 'profile' : 'initial')}>
            {member?.forum_profile_synced ? (member.avatar ? 'Cập nhật tên và ảnh Zalo' : 'Lấy ảnh đại diện từ Zalo')
              : member?.display_name ? 'Thử đồng bộ hồ sơ diễn đàn' : 'Xác thực hồ sơ với Zalo'}
          </button>
        </section>
      )}
      {session.status !== 'preview' && (
        <section className="surface flow-card" aria-labelledby="zalo-phone-heading" aria-busy={saving}>
          <h2 id="zalo-phone-heading">Số điện thoại Zalo</h2>
          {member?.phone_verified ? (
            <p>Số điện thoại {member.phone_masked} đã xác minh với Ban Quản trị.</p>
          ) : (
            <>
              <p>Chưa xác minh. Bạn có thể chia sẻ số điện thoại để Ban Quản trị đối chiếu hồ sơ cư dân.</p>
              <button type="button" className="secondary-button" disabled={saving} onClick={() => syncProfile('phone')}>
                  Cho phép chia sẻ số điện thoại
              </button>
            </>
          )}
          {phoneNotice && <p role="status">{phoneNotice}</p>}
        </section>
      )}
      {saving && <p role="status">Đang xác thực hồ sơ với Zalo…</p>}
      {error && <p role="alert">{error}</p>}
      {session.status !== 'preview' && <button type="button" className="text-button" disabled={saving} onClick={() => {
        setSettingsError('');
        openZaloPermissionSettings().catch(() => setSettingsError('Chưa mở được Cài đặt quyền Zalo.'));
      }}>Cài đặt quyền Zalo</button>}
      {settingsError && <p role="alert">{settingsError}</p>}
    </>
  );
}
