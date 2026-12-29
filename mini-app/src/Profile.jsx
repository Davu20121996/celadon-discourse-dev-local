import { useEffect, useState } from 'react';
import { AccountAvatar } from './icons';
import { isForumEnrollmentPending, openZaloPermissionSettings } from './miniapp-api';
import { PermissionSheet } from './Sheet';
import { MiniCrmProfileEntry } from './minicrm/MiniCrm';

const sessionMessages = {
  loading: 'Đang xác minh tài khoản cư dân.',
  verified: 'Đã xác minh danh tính Zalo.',
  failed: 'Chưa xác minh được tài khoản cư dân. Bạn vẫn có thể xem thông báo và bài viết công khai.',
  preview: 'Mở Diamond A6 trong Zalo để xem trạng thái hồ sơ cư dân.',
};

export function Profile({ session, navigate }) {
  const { saving, error, phoneNotice, member, cancelProfileSync, syncProfile } = session;
  const [settingsError, setSettingsError] = useState('');
  const [sheetMode, setSheetMode] = useState(null);

  useEffect(() => cancelProfileSync, [cancelProfileSync]);

  const forumAvailable = session.status === 'verified' && session.forumProfileAvailable !== false;
  const profileSynced = Boolean(member?.forum_profile_synced);
  const isSaving = Boolean(saving);
  const enrollmentPending = isForumEnrollmentPending(session.forumEnrollment);
  const enrollmentError = session.forumEnrollment?.status === 'failed' ? session.forumEnrollment.message : null;

  function handleConfirm(sharePhone) {
    setSheetMode(null);
    syncProfile({ sharePhone });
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

      <MiniCrmProfileEntry session={session} navigate={navigate} />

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
            <p role="status">Đã nhận yêu cầu. Đang đồng bộ hồ sơ với diễn đàn…</p>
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

          {!profileSynced && !enrollmentPending && (
            <button type="button" className="secondary-button" disabled={isSaving} onClick={() => setSheetMode('profile')}>
              {isSaving ? 'Đang xử lý…' : enrollmentError ? 'Thử lại' : 'Thiết lập hồ sơ diễn đàn'}
            </button>
          )}

          {profileSynced && !enrollmentPending && (
            <button type="button" className="secondary-button" disabled={isSaving} onClick={() => setSheetMode('name-avatar')}>
              Đồng bộ thông tin với diễn đàn
            </button>
          )}
          {phoneNotice && <p role="status">{phoneNotice}</p>}
        </section>
      )}

      {sheetMode && <PermissionSheet
        onClose={() => setSheetMode(null)}
        onConfirm={handleConfirm}
        allowPhoneSharing={sheetMode === 'profile' || (sheetMode === 'name-avatar' && !member?.phone_verified)}
        userAvatar={member?.avatar}
        userName={member?.display_name}
        userPhone={member?.phone_masked}
      />}

      {isSaving && <p role="status">Đang đồng bộ hồ sơ diễn đàn…</p>}
      {!isSaving && !enrollmentPending && (error || session.forumError || enrollmentError) && (
        <p role="alert">
          {error || 'Chưa đồng bộ được tài khoản diễn đàn. Hãy thử lại hoặc liên hệ Ban Quản trị.'}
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
