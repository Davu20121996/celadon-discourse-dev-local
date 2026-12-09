import { useEffect, useState } from 'react';
import { ForumEntry } from './Forum';
import { AccountAvatar } from './icons';
import { openZaloPermissionSettings } from './miniapp-api';
import { Sheet } from './Sheet';

const sessionMessages = {
  loading: 'Đang xác minh tài khoản cư dân.',
  verified: 'Đã xác minh danh tính Zalo.',
  failed: 'Chưa xác minh được tài khoản cư dân. Bạn vẫn có thể xem thông báo và bài viết công khai.',
  preview: 'Mở Diamond A6 trong Zalo để xem trạng thái hồ sơ cư dân.',
};

export function Profile({ session }) {
  const { saving, error, phoneNotice, member, cancelProfileSync, syncProfile } = session;
  const [settingsError, setSettingsError] = useState('');
  const [consent, setConsent] = useState(null);
  const isPhoneConsent = consent === 'phone';

  useEffect(() => cancelProfileSync, [cancelProfileSync]);

  function closeConsent() { setConsent(null); }

  function confirmConsent() {
    const mode = consent;
    closeConsent();
    syncProfile(mode);
  }

  const forumAvailable = session.status === 'verified' && session.forumProfileAvailable !== false;
  // profileSynced=true → openDiscourse gọi shareProfile=false
  //   → Zalo KHÔNG hỏi quyền ảnh/tên, mở thẳng webview vào Discourse.
  // profileSynced=false → shareProfile=true
  //   → Zalo hỏi quyền ảnh/tên (bắt buộc lần đầu), backend tạo tài khoản Discourse.
  const profileSynced = Boolean(member?.forum_profile_synced);

  return (
    <>
      <section
        className="surface profile-summary"
        aria-labelledby="profile-title"
        aria-busy={session.status === 'loading'}
      >
        <AccountAvatar member={session.member} />
        <div>
          <h2 id="profile-title">{session.member?.display_name ?? 'Hồ sơ cư dân'}</h2>
          <p role="status">{sessionMessages[session.status]}</p>
        </div>
      </section>

      {session.status === 'failed' && !saving && (
        <button type="button" className="secondary-button" onClick={session.retry}>
          Thử lại
        </button>
      )}

      {session.status === 'verified' && session.forumProfileAvailable === false && (
        <p role="status">Tính năng đồng bộ hồ sơ diễn đàn hiện chưa sẵn sàng.</p>
      )}

      {forumAvailable && (
        <section
          className="surface flow-card"
          aria-labelledby="forum-profile-heading"
          aria-busy={saving === 'profile'}
        >
          <h2 id="forum-profile-heading">Hồ sơ diễn đàn</h2>

          {profileSynced ? (
            <p>Hồ sơ đã đồng bộ với diễn đàn.</p>
          ) : (
            <p role="status">
              {member?.display_name
                ? 'Hồ sơ Zalo đã lưu. Tài khoản diễn đàn chưa đồng bộ.'
                : 'Chia sẻ tên và ảnh Zalo để tạo hồ sơ diễn đàn.'}
            </p>
          )}

          {member?.display_name && !member.avatar && (
            <p>Zalo chưa trả ảnh đại diện. Bạn có thể thử cập nhật lại.</p>
          )}

          <button
            type="button"
            className="secondary-button"
            disabled={Boolean(saving)}
            onClick={() => setConsent('profile')}
          >
            {profileSynced
              ? (member?.avatar ? 'Cập nhật tên và ảnh Zalo' : 'Lấy ảnh đại diện từ Zalo')
              : member?.display_name
                ? 'Thử đồng bộ hồ sơ diễn đàn'
                : 'Xác thực hồ sơ với Zalo'}
          </button>

          {/*
            profileSynced=true  → "Mở diễn đàn" gọi shareProfile=false
                                   Zalo không hỏi quyền, mở thẳng Discourse
            profileSynced=false → "Mở diễn đàn" gọi shareProfile=true
                                   Zalo hỏi quyền ảnh/tên (lần đầu, bắt buộc),
                                   backend tạo tài khoản Discourse, rồi mở
          */}
          <ForumEntry profileSynced={profileSynced} />
        </section>
      )}

      {(session.status !== 'verified' || session.forumProfileAvailable === false) && (
        <ForumEntry profileSynced={false} />
      )}

      {session.status === 'verified' && (
        <section
          className="surface flow-card"
          aria-labelledby="zalo-phone-heading"
          aria-busy={saving === 'phone'}
        >
          <h2 id="zalo-phone-heading">Số điện thoại Zalo</h2>
          {member?.phone_verified ? (
            <p>Số điện thoại {member.phone_masked} đã xác minh với Ban Quản trị.</p>
          ) : (
            <>
              <p>Bạn có thể chia sẻ số điện thoại để Ban Quản trị đối chiếu hồ sơ cư dân.</p>
              <button
                type="button"
                className="secondary-button"
                disabled={Boolean(saving)}
                onClick={() => setConsent('phone')}
              >
                Chia sẻ số điện thoại
              </button>
            </>
          )}
          {phoneNotice && <p role="status">{phoneNotice}</p>}
        </section>
      )}

      {/* Sheet xác nhận chia sẻ thông tin Zalo */}
      <Sheet
        visible={Boolean(consent)}
        onClose={closeConsent}
        title={isPhoneConsent ? 'Chia sẻ số điện thoại Zalo?' : 'Chia sẻ tên và ảnh Zalo?'}
      >
        <p>
          {isPhoneConsent
            ? 'Số điện thoại được chia sẻ với Ban Quản trị để đối chiếu hồ sơ cư dân. Bạn có thể bỏ qua bước này.'
            : 'Tên và ảnh đại diện Zalo sẽ được dùng để đồng bộ hồ sơ của bạn với diễn đàn Diamond A6.'}
        </p>
        <div className="sheet-actions">
          <button type="button" className="secondary-button" onClick={closeConsent}>
            Để sau
          </button>
          <button type="button" className="primary-action" onClick={confirmConsent}>
            Đồng ý chia sẻ
          </button>
        </div>
      </Sheet>

      {saving && (
        <p role="status">
          {saving === 'phone'
            ? 'Đang xác minh số điện thoại với Zalo.'
            : 'Đang đồng bộ hồ sơ diễn đàn.'}
        </p>
      )}
      {error && <p role="alert">{error}</p>}

      {session.status !== 'preview' && (
        <button
          type="button"
          className="text-button"
          disabled={Boolean(saving)}
          onClick={() => {
            setSettingsError('');
            openZaloPermissionSettings().catch(
              () => setSettingsError('Chưa mở được Cài đặt quyền Zalo.')
            );
          }}
        >
          Cài đặt quyền Zalo
        </button>
      )}
      {settingsError && <p role="alert">{settingsError}</p>}
    </>
  );
}
