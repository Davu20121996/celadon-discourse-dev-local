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
  const { saving, message, error, phoneNotice, cancelProfileSync, syncProfile } = session;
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
      {session.status === 'verified' && !session.forumProfileAvailable && (
        <p role="status">Tính năng đồng bộ hồ sơ diễn đàn hiện chưa sẵn sàng.</p>
      )}
      {session.status === 'verified' && session.forumProfileAvailable && (
        <section className="surface flow-card" aria-labelledby="forum-profile-heading" aria-busy={saving}>
          <h2 id="forum-profile-heading">Hồ sơ diễn đàn</h2>
          <p>{session.member ? 'Hồ sơ đã liên kết với Zalo.' : 'Xác thực hồ sơ bằng Zalo để tạo tài khoản Visitor trên diễn đàn.'}</p>
          <p>Tên và ảnh đại diện Zalo sẽ hiển thị trên hồ sơ diễn đàn Diamond A6.</p>
          <button type="button" className="secondary-button" disabled={saving}
            onClick={() => syncProfile(session.member ? 'profile' : 'initial')}>
            {session.member ? 'Cập nhật tên và ảnh Zalo' : 'Xác thực hồ sơ với Zalo'}
          </button>
        </section>
      )}
      {session.member && (
        <section className="surface flow-card" aria-labelledby="zalo-phone-heading" aria-busy={saving}>
          <h2 id="zalo-phone-heading">Số điện thoại Zalo</h2>
          {session.member.phone_verified ? (
            <p>Số điện thoại {session.member.phone_masked} đã xác minh với Ban Quản trị.</p>
          ) : (
            <>
              <p>Chưa xác minh. Bạn có thể chia sẻ số điện thoại để Ban Quản trị đối chiếu hồ sơ cư dân.</p>
              <button type="button" className="secondary-button" disabled={saving} onClick={() => syncProfile('phone')}>
                Chia sẻ số điện thoại qua Zalo
              </button>
            </>
          )}
          {phoneNotice && <p role="status">{phoneNotice}</p>}
        </section>
      )}
      {message && <p role="status">{message}</p>}
      {saving && <p role="status">Đang xác thực hồ sơ với Zalo…</p>}
      {error && <p role="alert">{error}</p>}
      {(error || phoneNotice) && <button type="button" className="text-button" onClick={() => {
        setSettingsError('');
        openZaloPermissionSettings().catch(() => setSettingsError('Chưa mở được Cài đặt quyền Zalo.'));
      }}>Cài đặt quyền Zalo</button>}
      {(error || phoneNotice) && settingsError && <p role="alert">{settingsError}</p>}
    </>
  );
}
