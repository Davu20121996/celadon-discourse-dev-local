import { useEffect, useRef, useState } from 'react';

import { AccountAvatar } from './icons';
import { readZaloProfile, syncAuthentikProfile } from './miniapp-api';

const sessionMessages = {
  loading: 'Đang xác minh tài khoản cư dân…',
  verified: 'Đã xác minh danh tính Zalo.',
  failed: 'Chưa xác minh được tài khoản cư dân. Bạn vẫn có thể xem thông báo và bài viết công khai.',
  preview: 'Mở Diamond A6 trong Zalo để xem trạng thái hồ sơ cư dân.',
};

export function Profile({ session, member, setMember }) {
  const [working, setWorking] = useState(false);
  const [message, setMessage] = useState('');
  const syncRequest = useRef(null);

  useEffect(() => {
    if (session.status !== 'verified') return;
    let active = true;

    function showExistingProfile(profile) {
      if (!active || syncRequest.current) return;
      setMember(previous => profile?.display_name === previous?.display_name && profile?.avatar === previous?.avatar
        ? previous : profile);
    }

    readZaloProfile().then(showExistingProfile).catch(() => showExistingProfile(null));
    return () => {
      active = false;
      syncRequest.current?.abort();
      syncRequest.current = null;
    };
  }, [session.status, setMember]);

  async function syncProfile() {
    const controller = new AbortController();
    syncRequest.current = controller;
    setWorking(true);
    setMessage('');

    let timeout;
    try {
      const profile = await readZaloProfile(true);
      if (controller.signal.aborted) return;
      if (!profile) {
        setMember(null);
        setMessage('Zalo chưa cấp quyền dùng tên và ảnh đại diện.');
        return;
      }

      setMember(profile);
      timeout = setTimeout(() => {
        controller.abort();
        setMessage('Đồng bộ Authentik quá thời gian. Bạn có thể thử lại.');
        setWorking(false);
      }, 25000);
      const synced = await syncAuthentikProfile(controller.signal);
      if (controller.signal.aborted) return;
      setMember({ ...profile, authentikSynced: synced });
      if (synced !== true) {
        setMessage(synced === null ? 'Máy chủ chưa bật đồng bộ Authentik.' : 'Chưa đồng bộ được với Authentik. Bạn có thể thử lại.');
      }
    } catch (error) {
      if (controller.signal.aborted) return;
      if (error?.code === -1401) {
        setMember(null);
        setMessage('Bạn chưa cho phép dùng tên và ảnh đại diện.');
      } else {
        setMessage('Chưa cập nhật được hồ sơ. Vui lòng thử lại.');
      }
    } finally {
      clearTimeout(timeout);
      if (!controller.signal.aborted) setWorking(false);
    }
  }

  return (
    <>
      <section className="surface profile-summary" aria-labelledby="profile-title" aria-busy={session.status === 'loading'}>
        <AccountAvatar member={member} />
        <div>
          <h2 id="profile-title">{member?.display_name ?? 'Hồ sơ cư dân'}</h2>
          <p role="status">{sessionMessages[session.status]}</p>
        </div>
      </section>
      {session.status === 'failed' && (
        <button className="secondary-button" onClick={session.retry}>Thử lại</button>
      )}
      {session.status === 'verified' && (
        <section className="surface flow-card" aria-busy={working}>
          <h2>Hồ sơ Zalo</h2>
          {member?.authentikSynced === true ? (
            <p role="status">Đã đồng bộ tài khoản Authentik.</p>
          ) : (
            <>
              <p>Cho phép hiển thị tên và ảnh đại diện Zalo. Khi bạn đồng bộ, hệ thống dùng tên Zalo để chuẩn bị tài khoản Authentik.</p>
              <button type="button" className="secondary-button" disabled={working} onClick={syncProfile}>
                {working ? 'Đang cập nhật hồ sơ…' : 'Đồng bộ hồ sơ'}
              </button>
              {message && <p role="status">{message}</p>}
            </>
          )}
        </section>
      )}
    </>
  );
}
