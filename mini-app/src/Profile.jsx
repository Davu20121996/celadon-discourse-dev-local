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

  useEffect(() => cancelProfileSync, [cancelProfileSync]);

  const forumAvailable = session.status === 'verified' && session.forumProfileAvailable !== false;
  const profileSynced = Boolean(member?.forum_profile_synced);
  const phoneVerified = Boolean(member?.phone_verified);
  const isSaving = Boolean(saving);

  // Bấm nút bất kỳ → mở PermissionSheet trước
  // Người dùng bấm "Đồng ý" trong sheet → Zalo native authorize → đồng bộ
  function handleShareInfo() {
    setSheetVisible(true);
  }

  function handleConfirm() {
    setSheetVisible(false);
    // Luôn dùng 'full': xin quyền avatar+tên+SĐT gộp 1 lần qua authorize()
    syncProfile('full');
  }

  return (
    <>
      {/* Thông tin tài khoản */}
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

      {/* Section hồ sơ diễn đàn */}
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
              {phoneVerified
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

          {/* 1 nút duy nhất — luôn mở PermissionSheet trước */}
          <button
            type="button"
            className="secondary-button"
            disabled={isSaving}
            onClick={handleShareInfo}
          >
            {isSaving
              ? 'Đang xử lý…'
              : profileSynced ? 'Cập nhật thông tin' : 'Chia sẻ thông tin'}
          </button>

          {phoneNotice && <p role="status">{phoneNotice}</p>}

          <ForumEntry profileSynced={profileSynced} />
        </section>
      )}

      {(session.status !== 'verified' || session.forumProfileAvailable === false) && (
        <ForumEntry profileSynced={false} />
      )}

      {/*
        PermissionSheet — hiện trước khi xin quyền Zalo.
        Người dùng đọc giải thích → bấm "Đồng ý" → Zalo native authorize() chạy.
        Tuân thủ chính sách Zalo: không xin quyền ngay khi mở app,
        chỉ xin khi người dùng bấm nút hành động và đã thấy giải thích.
      */}
      <PermissionSheet
        visible={sheetVisible}
        onClose={() => setSheetVisible(false)}
        onConfirm={handleConfirm}
        loading={isSaving}
      />

      {isSaving && (
        <p role="status">Đang đồng bộ hồ sơ diễn đàn…</p>
      )}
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
