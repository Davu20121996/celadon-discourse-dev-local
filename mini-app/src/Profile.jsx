import { useEffect, useRef, useState } from 'react';
import { AccountAvatar } from './icons';
import { openZaloPermissionSettings, syncForumProfile } from './miniapp-api';

const sessionMessages = {
  loading: 'Đang xác minh tài khoản cư dân.',
  verified: 'Đã xác minh danh tính Zalo.',
  failed: 'Chưa xác minh được tài khoản cư dân. Bạn vẫn có thể xem thông báo và bài viết công khai.',
  preview: 'Mở Diamond A6 trong Zalo để xem trạng thái hồ sơ cư dân.',
};

export function Profile({ session }) {
  const request = useRef(null);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');

  useEffect(() => () => {
    const pending = request.current;
    request.current = null;
    pending?.abort();
  }, []);

  async function syncProfile(includePhone) {
    if (request.current) return;
    const controller = new AbortController();
    request.current = controller;
    setSaving(true);
    setError('');
    setMessage('');
    const timeout = window.setTimeout(() => {
      if (request.current !== controller) return;
      controller.abort();
      request.current = null;
      setSaving(false);
      setError('Đồng bộ hồ sơ mất nhiều thời gian. Vui lòng thử lại.');
    }, 60000);

    try {
      const member = await syncForumProfile(includePhone, controller.signal);
      if (member && !controller.signal.aborted) {
        session.updateMember(member);
        if (!includePhone) setMessage('Đã đồng bộ hồ sơ diễn đàn.');
      }
    } catch (failure) {
      if (!controller.signal.aborted) setError(failure.message);
    } finally {
      window.clearTimeout(timeout);
      if (request.current === controller) {
        request.current = null;
        setSaving(false);
      }
    }
  }

  return (
    <>
      <section className="surface profile-summary" aria-labelledby="profile-title" aria-busy={session.status === 'loading'}>
        <AccountAvatar member={session.member} />
        <div>
          <h2 id="profile-title">{session.member?.display_name ?? 'Hồ sơ cư dân'}</h2>
          <p role="status">{sessionMessages[session.status]}</p>
        </div>
      </section>
      {session.status === 'failed' && (
        <button type="button" className="secondary-button" onClick={session.retry}>Thử lại</button>
      )}
      {session.status === 'verified' && !session.forumProfileAvailable && (
        <p role="status">Tính năng đồng bộ hồ sơ diễn đàn hiện chưa sẵn sàng.</p>
      )}
      {session.status === 'verified' && session.forumProfileAvailable && (
        <section className="surface flow-card" aria-labelledby="forum-profile-heading" aria-busy={saving}>
          <h2 id="forum-profile-heading">Hồ sơ diễn đàn</h2>
          <p>{session.member ? 'Hồ sơ đã liên kết với Zalo.' : 'Xác thực hồ sơ bằng Zalo. Tài khoản Visitor được tạo khi bạn mở diễn đàn lần đầu.'}</p>
          <p>Tên và ảnh đại diện Zalo sẽ hiển thị trên hồ sơ diễn đàn Diamond A6.</p>
          <button type="button" className="secondary-button" disabled={saving} onClick={() => syncProfile(false)}>
            {session.member ? 'Cập nhật tên và ảnh Zalo' : 'Xác thực hồ sơ với Zalo'}
          </button>
          {session.member && (
            session.member.phone_verified ? <p>Số điện thoại đã xác minh với Ban Quản trị.</p> : (
              <>
                <p>Bạn có thể chia sẻ số điện thoại để Ban Quản trị đối chiếu hồ sơ cư dân.</p>
                <button type="button" className="secondary-button" disabled={saving} onClick={() => syncProfile(true)}>
                  Chia sẻ số điện thoại qua Zalo
                </button>
              </>
            )
          )}
          {message && <p role="status">{message}</p>}
          {saving && <p role="status">Đang đồng bộ hồ sơ…</p>}
          {error && <p role="alert">{error}</p>}
          {error && <button type="button" className="text-button" onClick={() => {
            openZaloPermissionSettings().catch(() => setError('Chưa mở được Cài đặt quyền Zalo.'));
          }}>Cài đặt quyền Zalo</button>}
        </section>
      )}
    </>
  );
}
