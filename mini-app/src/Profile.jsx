import { useEffect, useState } from 'react';
import { AccountAvatar } from './icons';
import { ForumEmailSheet } from './ForumEmailSheet';
import { isForumEnrollmentPending, openZaloPermissionSettings, previewZaloInfo } from './miniapp-api';
import { PermissionSheet, Sheet } from './Sheet';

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
  const [verifyEmail, setVerifyEmail] = useState(false);
  const [preview, setPreview] = useState({ avatar: null, phone: null, loading: false });

  useEffect(() => cancelProfileSync, [cancelProfileSync]);

  const forumAvailable = session.status === 'verified' && session.forumProfileAvailable !== false;
  const profileSynced = Boolean(member?.forum_profile_synced);
  const isSaving = Boolean(saving);
  const enrollmentPending = isForumEnrollmentPending(session.forumEnrollment);
  const enrollmentError = session.forumEnrollment?.status === 'failed' ? session.forumEnrollment.message : null;

  async function handleOpenSheet() {
    if (session.forumEmailRequired) {
      setVerifyEmail(true);
      return;
    }
    if (session.forumApiMode) {
      setSheetVisible(true);
      return;
    }
    setPreview({ avatar: null, phone: null, name: null, loading: true });
    setSheetVisible(true);
    const info = await previewZaloInfo().catch(() => ({ avatar: null, name: null }));
    setPreview({
      avatar: info.avatar ?? member?.avatar ?? null,
      name: info.name ?? member?.display_name ?? null,
      // Số điện thoại chỉ lấy từ session đã xác minh — getPhoneNumber luôn trigger sheet Zalo
      phone: member?.phone_masked ?? null,
      loading: false,
    });
  }

  function handleConfirm() {
    setSheetVisible(false);
    setPreview({ avatar: null, phone: null, loading: false });
    syncProfile(session.forumApiMode ? 'profile' : 'full');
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
          aria-busy={isSaving || enrollmentPending}
        >
          <h2 id="forum-profile-heading">Hồ sơ diễn đàn</h2>

          {enrollmentPending ? (
            <p role="status">Đã nhận yêu cầu. Đang chờ cấp tài khoản diễn đàn…</p>
          ) : profileSynced ? (
            <>
              <p>Hồ sơ đã đồng bộ với diễn đàn.</p>
            </>
          ) : (
            <p role="status">
              {member?.display_name
                ? 'Hồ sơ Zalo đã lưu. Tài khoản diễn đàn chưa đồng bộ.'
                : 'Chia sẻ thông tin Zalo để tạo tài khoản diễn đàn.'}
            </p>
          )}

          {!enrollmentPending && (
            <button type="button" className="secondary-button" disabled={isSaving} onClick={handleOpenSheet}>
              {isSaving ? 'Đang xử lý…' : enrollmentError ? 'Thử lại' : profileSynced ? 'Cập nhật thông tin' : 'Thông tin cá nhân'}
            </button>
          )}

          {phoneNotice && <p role="status">{phoneNotice}</p>}
        </section>
      )}

      {verifyEmail && <ForumEmailSheet onClose={() => setVerifyEmail(false)} onVerified={() => {
        setVerifyEmail(false);
        session.updateForumEnrollment();
        setSheetVisible(true);
      }} />}

      {session.forumApiMode ? <Sheet visible={sheetVisible} title="Hồ sơ diễn đàn" onClose={handleClose}>
        <p>Chia sẻ tên và ảnh đại diện Zalo để đồng bộ hồ sơ.</p>
        <div className="forum-dialog-actions">
          <button type="button" className="secondary-button" onClick={handleClose}>Để sau</button>
          <button type="button" className="secondary-button" onClick={handleConfirm}>Đồng ý</button>
        </div>
      </Sheet> : <PermissionSheet
        visible={sheetVisible}
        onClose={handleClose}
        onConfirm={handleConfirm}
        loading={isSaving}
        previewLoading={preview.loading}
        userAvatar={preview.avatar}
        userName={preview.name}
        userPhone={preview.phone}
      />}

      {isSaving && <p role="status">Đang đồng bộ hồ sơ diễn đàn…</p>}
      {!isSaving && !enrollmentPending && (error || session.forumError || enrollmentError) && (
        <p role="alert">
          {error || session.forumError || enrollmentError}
          {enrollmentError && <> Mã tra cứu {session.forumEnrollment.id}.</>}
        </p>
      )}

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
