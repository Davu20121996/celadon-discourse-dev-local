import { useEffect, useState } from 'react';
import { ForumEntry } from './Forum';
import { AccountAvatar } from './icons';
import { openZaloPermissionSettings } from './miniapp-api';
import { PermissionSheet } from './Sheet';

const sessionMessages = {
  loading: 'Đang xác minh tài khoản cư dân.',
  verified: 'Đã xác minh danh tính Zalo.',
  failed: 'Chưa xác minh được tài khoản cư dân. Bạn vẫn có thể xem thông báo và bài viết công khai.',
  preview: 'Mở Diamond A6 trong Zalo để xem trạng thái hồ sơ cư dân.',
};

export function Profile({ session }) {
  const { saving, error, phoneNotice, member, cancelProfileSync, syncProfile } = session;
  const [settingsError, setSettingsError] = useState('');
  const [sheetVisible, setSheetVisible] = useState(false);
  // Preview info hiện trong sheet trước khi authorize
  const [preview, setPreview] = useState({ avatar: null, phone: null, loading: false });

  useEffect(() => cancelProfileSync, [cancelProfileSync]);

  const forumAvailable = session.status === 'verified' && session.forumProfileAvailable !== false;
  const profileSynced = Boolean(member?.forum_profile_synced);
  const isSaving = Boolean(saving);

  // Bấm nút → load preview avatar + SĐT → mở sheet
  async function handleShareInfo() {
    setPreview({ avatar: null, phone: null, loading: true });
    setSheetVisible(true);

    try {
      const { getUserInfo, getPhoneNumber } = await import('zmp-sdk');

      // Lấy avatar preview (không autoRequest — chỉ lấy nếu đã cấp quyền)
      let avatar = member?.avatar ?? null;
      try {
        const { userInfo } = await getUserInfo({ autoRequestPermission: false, avatarType: 'normal' });
        if (userInfo?.avatar) avatar = userInfo.avatar;
      } catch { /* chưa cấp quyền — dùng avatar cũ từ session */ }

      // Lấy SĐT preview — chỉ hiện số masked nếu đã cấp quyền
      let phone = member?.phone_masked ?? null;
      try {
        const { token } = await getPhoneNumber();
        // token là mã đổi, không phải số rõ — hiện placeholder nếu user đã có SĐT
        if (token) phone = phone ?? '•••••••••';
      } catch { /* chưa cấp quyền — không hiện số */ }

      setPreview({ avatar, phone, loading: false });
    } catch {
      setPreview({ avatar: member?.avatar ?? null, phone: member?.phone_masked ?? null, loading: false });
    }
  }

  function handleConfirm() {
    setSheetVisible(false);
    setPreview({ avatar: null, phone: null, loading: false });
    syncProfile('full');
  }

  function handleClose() {
    setSheetVisible(false);
    setPreview({ avatar: null, phone: null, loading: false });
  }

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

      {session.status === 'failed' && !isSaving && (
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
          aria-busy={isSaving}
        >
          <h2 id="forum-profile-heading">Hồ sơ diễn đàn</h2>

          {profileSynced ? (
            <>
              <p>Hồ sơ đã đồng bộ với diễn đàn.</p>
              {member?.phone_verified
                ? <p>Số điện thoại {member.phone_masked} đã xác minh.</p>
                : <p>Chưa có số điện thoại. Bạn có thể cập nhật để Ban Quản trị đối chiếu.</p>}
            </>
          ) : (
            <p role="status">
              {member?.display_name
                ? 'Hồ sơ Zalo đã lưu. Tài khoản diễn đàn chưa đồng bộ.'
                : 'Chia sẻ thông tin Zalo để tạo tài khoản diễn đàn.'}
            </p>
          )}

          <button
            type="button"
            className="secondary-button"
            disabled={isSaving}
            onClick={handleShareInfo}
          >
            {isSaving ? 'Đang xử lý…' : profileSynced ? 'Cập nhật thông tin' : 'Chia sẻ thông tin'}
          </button>

          {phoneNotice && <p role="status">{phoneNotice}</p>}

          <ForumEntry profileSynced={profileSynced} />
        </section>
      )}

      {(session.status !== 'verified' || session.forumProfileAvailable === false) && (
        <ForumEntry profileSynced={false} />
      )}

      <PermissionSheet
        visible={sheetVisible}
        onClose={handleClose}
        onConfirm={handleConfirm}
        loading={isSaving}
        previewLoading={preview.loading}
        userAvatar={preview.avatar}
        userPhone={preview.phone}
      />

      {isSaving && <p role="status">Đang đồng bộ hồ sơ diễn đàn…</p>}
      {error && <p role="alert">{error}</p>}

      {session.status !== 'preview' && (
        <button
          type="button"
          className="text-button"
          disabled={isSaving}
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
