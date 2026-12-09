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
  const sheet = useRef(null);
  const request = useRef(null);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');

  useEffect(() => () => {
    const pending = request.current;
    request.current = null;
    pending?.abort();
  }, []);

  async function confirm(event) {
    event.preventDefault();
    if (request.current) return;
    const includePhone = new FormData(event.currentTarget).has('phone');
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
        setMessage(includePhone && !member.phone_verified
          ? 'Đã đồng bộ tên và ảnh. Số điện thoại chưa được chia sẻ.'
          : 'Đã đồng bộ hồ sơ diễn đàn.');
        sheet.current.close();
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
        <section className="surface flow-card" aria-labelledby="forum-profile-heading">
          <h2 id="forum-profile-heading">Hồ sơ diễn đàn</h2>
          <p>{session.member ? 'Hồ sơ đã liên kết với Zalo.' : 'Xác thực bằng Zalo để tạo tài khoản Visitor trên diễn đàn.'}</p>
          {session.member?.phone_verified && <p>Số điện thoại đã xác minh với Ban Quản trị.</p>}
          {message && <p role="status">{message}</p>}
          {message && !session.member?.phone_verified && <button type="button" className="text-button" onClick={() => {
            openZaloPermissionSettings().catch(() => setMessage('Chưa mở được Cài đặt quyền Zalo.'));
          }}>Cài đặt quyền Zalo</button>}
          <button type="button" className="secondary-button" aria-haspopup="dialog" onClick={() => {
            setError('');
            sheet.current.showModal();
          }}>{session.member ? 'Cập nhật thông tin Zalo' : 'Xác thực hồ sơ'}</button>
          <dialog ref={sheet} className="surface profile-sheet" aria-labelledby="profile-sheet-title"
            onClose={(event) => event.currentTarget.querySelector('form').reset()}
            onCancel={(event) => { if (request.current) event.preventDefault(); }}>
            <form onSubmit={confirm} aria-busy={saving}>
              <h2 id="profile-sheet-title">Xác thực hồ sơ diễn đàn</h2>
              <p>Tên và ảnh đại diện Zalo sẽ hiển thị trên hồ sơ diễn đàn Diamond A6.</p>
              <fieldset disabled={saving}>
                <label className="profile-sheet-phone">
                  <input type="checkbox" name="phone" />
                  <span>Chia sẻ số điện thoại Zalo để Ban Quản trị đối chiếu hồ sơ cư dân. Mục này không bắt buộc.</span>
                </label>
                {error && <p role="alert">{error}</p>}
                {error && <button className="text-button" type="button" onClick={() => {
                  openZaloPermissionSettings().catch(() => setError('Chưa mở được Cài đặt quyền Zalo.'));
                }}>Cài đặt quyền Zalo</button>}
                <div className="forum-dialog-actions">
                  <button className="secondary-button" type="button" onClick={() => sheet.current.close()}>Để sau</button>
                  <button className="secondary-button" type="submit">Tiếp tục với Zalo</button>
                </div>
              </fieldset>
              {saving && <p role="status">Đang đồng bộ hồ sơ…</p>}
            </form>
          </dialog>
        </section>
      )}
    </>
  );
}
