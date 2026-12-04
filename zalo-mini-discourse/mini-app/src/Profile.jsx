import { useState } from 'react';

import { canOpenDestination, destinations, webProfile } from './community';
import { AccountAvatar, Icon } from './icons';
import { openService, refreshMiniAppMember, requestIdentity } from './miniapp-api';

export function Profile({ member, setMember, destination, onAccess }) {
  const [working, setWorking] = useState(false);
  const [error, setError] = useState('');
  const [status, setStatus] = useState('');
  const [linkCode, setLinkCode] = useState('');
  const [showLegacyLink, setShowLegacyLink] = useState(false);
  const [email, setEmail] = useState('');
  const [verificationCode, setVerificationCode] = useState('');
  const [codeSent, setCodeSent] = useState(false);
  const forumUsesApi = member?.discourse_provision_via_api === true;
  const needsForumEmail = forumUsesApi && member.forum_email_verified !== true;
  const canOpenForum = canOpenDestination(member, destinations.forum);
  const canOpenSupport = canOpenDestination(member, destinations.feedback);
  const showSyncPrompt = (!needsForumEmail && !canOpenForum) || (destination === destinations.feedback && !canOpenSupport);

  async function perform(action) {
    setWorking(true);
    setError('');
    setStatus('');
    try {
      await action();
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'Vui lòng thử lại.');
    } finally {
      setWorking(false);
    }
  }

  function refresh(requestProfile = false) {
    return refreshMiniAppMember(setMember, requestProfile);
  }

  function signIn(continueToService = true) {
    perform(async () => {
      const data = await refresh(true);
      if (continueToService && destination) await onAccess(destination, data);
      if (!continueToService) setShowLegacyLink(true);
    });
  }

  function sendForumVerification(event) {
    event.preventDefault();
    perform(async () => {
      await requestIdentity('/register', { email: email.trim() });
      setCodeSent(true);
      setStatus('Đã gửi mã xác minh đến email của bạn.');
    });
  }

  function verifyForumEmail(event) {
    event.preventDefault();
    perform(async () => {
      await requestIdentity('/verify-email', { verification_code: verificationCode.trim() });
      setVerificationCode('');
      setCodeSent(false);
      const data = await refresh();
      setStatus('Đã xác minh email.');
      if (destination?.discoursePath && canOpenDestination(data, destination)) await onAccess(destination, data);
    });
  }

  async function issueLink() {
    const response = await requestIdentity('/link-code');
    if (!/^[A-Za-z0-9_-]{43}$/.test(response.link_code ?? '')) {
      throw new Error('Máy chủ chưa cấp mã liên kết hợp lệ.');
    }
    setLinkCode(response.link_code);
  }

  return (
    <>
      <section className="surface profile-summary" aria-labelledby="profile-title">
        <AccountAvatar member={member} />
        <div>
          <h2 id="profile-title">{member?.display_name || 'Tài khoản cư dân'}</h2>
          <p>{member ? 'Đã xác minh danh tính Zalo' : 'Dùng tài khoản Zalo để tham gia cộng đồng Diamond A6.'}</p>
        </div>
      </section>

      {!member ? (
        <section className="surface flow-card" aria-busy={working}>
          <h2>Tiếp tục với Zalo</h2>
          <p>Đồng ý chia sẻ thông tin tài khoản Zalo để đăng nhập.</p>
          <button className="primary-button" disabled={working} onClick={() => signIn()}>
            <Icon name="shield" />{working ? 'Đang xác minh…' : 'Tiếp tục với Zalo'}
          </button>
          <button className="text-button" disabled={working} onClick={() => signIn(false)}>
            Đã có tài khoản diễn đàn?
          </button>
        </section>
      ) : (
        <>
          <section className="surface flow-card" aria-busy={working}>
            <h2>Truy cập dịch vụ</h2>
            {needsForumEmail && (
              <>
                <p>Xác minh email để tạo tài khoản diễn đàn.</p>
                <form onSubmit={sendForumVerification}>
                  <label htmlFor="forum-email">Email</label>
                  <input id="forum-email" type="email" value={email} autoComplete="email" required maxLength={254}
                    onChange={event => setEmail(event.target.value)} />
                  <button className="secondary-button" disabled={working}>{codeSent ? 'Gửi lại mã' : 'Gửi mã xác minh'}</button>
                </form>
                {codeSent && (
                  <form onSubmit={verifyForumEmail}>
                    <label htmlFor="forum-email-code">Mã xác minh</label>
                    <input id="forum-email-code" value={verificationCode} required autoComplete="one-time-code"
                      onChange={event => setVerificationCode(event.target.value)} />
                    <button className="primary-button" disabled={working}>Xác minh email</button>
                  </form>
                )}
              </>
            )}
            {forumUsesApi && !needsForumEmail && (
              <p>Đăng nhập trên Discourse bằng email đã xác minh. Nếu cần đặt mật khẩu lần đầu, dùng “Quên mật khẩu”.</p>
            )}
            {canOpenForum && destination?.discoursePath && destination !== destinations.forum && (
              <button className="primary-button" disabled={working} onClick={() => onAccess(destination)}>
                <Icon name={destination.icon} />{destination.label}
              </button>
            )}
            <div className="service-links">
              {canOpenForum && (
                <button className="secondary-button" disabled={working} onClick={() => onAccess(destinations.forum)}>
                  <Icon name="chat" />Mở diễn đàn<Icon name="chevron" />
                </button>
              )}
              {showSyncPrompt && (
                <>
                  <p>{member.authentik_synced === null
                    ? 'Máy chủ chưa bật đồng bộ tài khoản Authentik.'
                    : 'Chưa tạo hoặc tìm được tài khoản của bạn trong Authentik.'}</p>
                  <button className="secondary-button" disabled={working} onClick={() => perform(async () => {
                    const data = await refresh();
                    if (destination && canOpenDestination(data, destination)) await onAccess(destination, data);
                  })}>Thử đồng bộ lại</button>
                </>
              )}
              {canOpenSupport && (
                <button className="secondary-button" disabled={working} onClick={() => onAccess(destinations.feedback)}>
                  <Icon name="support" />Mở cổng hỗ trợ<Icon name="chevron" />
                </button>
              )}
            </div>
          </section>

          <details className="surface legacy-link" open={showLegacyLink}
            onToggle={(event) => setShowLegacyLink(event.currentTarget.open)}>
            <summary>Đã có tài khoản diễn đàn?</summary>
            <div className="flow-card">
              <p>Nếu trước đây bạn đăng nhập diễn đàn qua Zalo Web, hãy liên kết tài khoản đó trước lần đầu mở diễn đàn từ Mini App.</p>
              <button className="secondary-button" disabled={working} onClick={() => perform(issueLink)}>
                <Icon name="link" />Tạo mã liên kết
              </button>
              {linkCode && (
                <>
                  <div className="link-box">
                    <label htmlFor="link-code">Mã liên kết dùng một lần, có hiệu lực 5 phút</label>
                    <input id="link-code" value={linkCode} readOnly onFocus={(event) => event.target.select()} />
                    <button className="secondary-button" disabled={working} onClick={() => perform(async () => {
                      try {
                        await navigator.clipboard.writeText(linkCode);
                        setStatus('Đã sao chép mã liên kết.');
                      } catch {
                        document.getElementById('link-code')?.select();
                        setStatus('Hãy nhấn giữ mã để sao chép.');
                      }
                    })}>Sao chép mã</button>
                  </div>
                  <p>Đăng nhập và dán mã ở hồ sơ Zalo Web. Sau đó quay lại và bấm Mở diễn đàn.</p>
                  <button className="secondary-button" disabled={working} onClick={() => perform(() => openService(webProfile))}>
                    Mở hồ sơ Zalo Web
                  </button>
                </>
              )}
              {canOpenSupport && (
                <button className="secondary-button" disabled={working} onClick={() => onAccess(destinations.feedback)}>
                  <Icon name="support" />Mở cổng hỗ trợ<Icon name="chevron" />
                </button>
              )}
            </div>
          </details>
        </>
      )}
      {error && <p className="feedback-error" role="alert">{error}</p>}
      {status && <p className="feedback-status" role="status">{status}</p>}
    </>
  );
}

