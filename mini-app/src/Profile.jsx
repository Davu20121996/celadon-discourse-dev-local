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
  const [sheetVisible, setSheetVisible] = useState(false);

  useEffect(() => cancelProfileSync, [cancelProfileSync]);

  const forumAvailable = session.status === 'verified' && session.forumProfileAvailable !== false;
  const profileSynced = Boolean(member?.forum_profile_synced);
  const phoneVerified = Boolean(member?.phone_verified);
  // Lần đầu: chưa sync profile → hiện nút "Chia sẻ thông tin" (gộp ảnh+tên+SĐT)
  // Đã sync:  hiện nút cập nhật riêng
  const isFirstTime = forumAvailable && !profileSynced;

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
          aria-busy={Boolean(saving)}
        >
          <h2 id="forum-profile-heading">Hồ sơ diễn đàn</h2>

          {profileSynced ? (
            <>
              <p>Hồ sơ đã đồng bộ với diễn đàn.</p>
              {phoneVerified
                ? <p>Số điện thoại {member.phone_masked} đã xác minh.</p>
                : <p>Chưa có số điện thoại. Bạn có thể chia sẻ để Ban Quản trị đối chiếu.</p>}
            </>
          ) : (
            <p role="status">
              {member?.display_name
                ? 'Hồ sơ Zalo đã lưu. Tài khoản diễn đàn chưa đồng bộ.'
                : 'Chia sẻ thông tin Zalo để tạo tài khoản diễn đàn.'}
            </p>
          )}

          {/* Nút hành động tuỳ trạng thái */}
          {isFirstTime ? (
            /* Lần đầu: 1 nút gộp — chia sẻ ảnh+tên+SĐT, tạo tài khoản Discourse */
            <button
              type="button"
              className="secondary-button"
              disabled={Boolean(saving)}
              onClick={() => setSheetVisible(true)}
            >
              {saving ? 'Đang tạo tài khoản diễn đàn…' : 'Chia sẻ thông tin'}
            </button>
          ) : profileSynced ? (
            /* Đã sync: 2 nút cập nhật riêng */
            <>
              <button
                type="button"
                className="secondary-button"
                disabled={Boolean(saving)}
                onClick={() => syncProfile('profile')}
              >
                {member?.avatar ? 'Cập nhật tên và ảnh Zalo' : 'Lấy ảnh đại diện từ Zalo'}
              </button>
              {!phoneVerified && (
                <button
                  type="button"
                  className="secondary-button"
                  disabled={Boolean(saving)}
                  onClick={() => syncProfile('phone')}
                >
                  Chia sẻ số điện thoại
                </button>
              )}
            </>
          ) : (
            /* Có tên nhưng chưa sync forum: thử đồng bộ lại */
            <button
              type="button"
              className="secondary-button"
              disabled={Boolean(saving)}
              onClick={() => setSheetVisible(true)}
            >
              Thử đồng bộ hồ sơ diễn đàn
            </button>
          )}

          {phoneNotice && <p role="status">{phoneNotice}</p>}

          {/* Nút mở diễn đàn — profileSynced=true thì không hỏi quyền Zalo nữa */}
          <ForumEntry profileSynced={profileSynced} />
        </section>
      )}

      {(session.status !== 'verified' || session.forumProfileAvailable === false) && (
        <ForumEntry profileSynced={false} />
      )}

      {/* Sheet xác nhận chia sẻ thông tin (lần đầu) */}
      <Sheet
        visible={sheetVisible}
        onClose={() => setSheetVisible(false)}
        title="Chia sẻ thông tin Zalo?"
      >
        <p>
          Tên, ảnh đại diện và số điện thoại Zalo sẽ được dùng để tạo tài khoản
          diễn đàn Diamond A6 và đối chiếu hồ sơ cư dân.
        </p>
        <p style={{ fontSize: '13px', color: '#7a6490' }}>
          Zalo sẽ hỏi quyền truy cập tên/ảnh và số điện thoại. Số điện thoại là tùy chọn.
        </p>
        <div className="sheet-actions">
          <button
            type="button"
            className="secondary-button"
            onClick={() => setSheetVisible(false)}
          >
            Để sau
          </button>
          <button
            type="button"
            className="primary-action"
            disabled={Boolean(saving)}
            onClick={() => {
              setSheetVisible(false);
              syncProfile('full');
            }}
          >
            Đồng ý chia sẻ
          </button>
        </div>
      </Sheet>

      {saving && (
        <p role="status">
          {saving === 'phone'
            ? 'Đang xác minh số điện thoại với Zalo.'
            : 'Đang đồng bộ hồ sơ diễn đàn…'}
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
