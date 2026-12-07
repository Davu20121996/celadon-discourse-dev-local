import { AccountAvatar } from './icons';

const sessionMessages = {
  loading: 'Đang xác minh tài khoản cư dân…',
  verified: 'Đã xác minh danh tính Zalo.',
  failed: 'Chưa xác minh được tài khoản cư dân. Bạn vẫn có thể xem thông báo và bài viết công khai.',
  preview: 'Mở Diamond A6 trong Zalo để xem trạng thái hồ sơ cư dân.',
};

export function Profile({ session }) {
  return (
    <>
      <section className="surface profile-summary" aria-labelledby="profile-title" aria-busy={session.status === 'loading'}>
        <AccountAvatar />
        <div>
          <h2 id="profile-title">Hồ sơ cư dân</h2>
          <p role="status">{sessionMessages[session.status]}</p>
        </div>
      </section>
      {session.status === 'failed' && (
        <button className="secondary-button" onClick={session.retry}>Thử lại</button>
      )}
    </>
  );
}
