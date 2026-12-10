import { useEffect, useId, useRef, useState } from 'react';
import { Sheet } from './Sheet';
import { requestForumEmailCode, verifyForumEmailCode } from './miniapp-api';

export function ForumEmailSheet({ onClose, onVerified }) {
  const fieldId = useId();
  const request = useRef(null);
  const [email, setEmail] = useState('');
  const [code, setCode] = useState('');
  const [sent, setSent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => () => request.current?.abort(), []);

  async function submit(event) {
    event.preventDefault();
    if (request.current) return;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 25000);
    request.current = controller;
    setBusy(true);
    setError('');
    try {
      if (sent) {
        await verifyForumEmailCode(code.trim(), controller.signal);
        onVerified();
      } else {
        await requestForumEmailCode(email.trim(), controller.signal);
        setSent(true);
      }
    } catch (problem) {
      setError(controller.signal.aborted ? 'Máy chủ phản hồi chậm. Vui lòng thử lại.' : problem.message);
    } finally {
      clearTimeout(timeout);
      request.current = null;
      setBusy(false);
    }
  }

  return (
    <Sheet visible title="Xác minh email diễn đàn" onClose={() => { if (!busy) onClose(); }}>
      <form className="forum-comment-form forum-email-form" onSubmit={submit} aria-busy={busy}>
        {sent ? (
          <>
            <p role="status">Mã đã gửi đến {email.trim()} và có hiệu lực trong 15 phút.</p>
            <label htmlFor={fieldId}>Mã xác minh</label>
            <input id={fieldId} value={code} onChange={event => setCode(event.target.value)} required
              autoComplete="one-time-code" autoCapitalize="none" spellCheck={false} disabled={busy} />
          </>
        ) : (
          <>
            <label htmlFor={fieldId}>Email dùng cho tài khoản diễn đàn</label>
            <input id={fieldId} type="email" autoComplete="email" value={email} maxLength={254} required
              onChange={event => setEmail(event.target.value)} disabled={busy} />
          </>
        )}
        {error && <p role="alert">{error}</p>}
        <div className="forum-dialog-actions">
          <button type="button" className="secondary-button" disabled={busy} onClick={() => {
            if (sent) { setSent(false); setCode(''); setError(''); } else onClose();
          }}>{sent ? 'Gửi lại hoặc đổi email' : 'Để sau'}</button>
          <button type="submit" className="secondary-button" disabled={busy || (sent && !code.trim())}>
            {busy ? 'Đang xử lý…' : sent ? 'Xác nhận mã' : 'Gửi mã xác minh'}
          </button>
        </div>
      </form>
    </Sheet>
  );
}
