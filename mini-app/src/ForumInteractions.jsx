import { useEffect, useId, useRef, useState } from 'react';

import { forumInteractionRequest, isZaloWebView, syncForumProfile } from './miniapp-api';
import { Sheet } from './Sheet';

const pending = (entry) => entry && ['queued', 'processing'].includes(entry.status);

function newRequestId() {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function receiptMessage(entry) {
  if (!entry) return '';
  const comment = entry.kind === 'comment';
  if (pending(entry)) return comment ? 'Đã nhận bình luận. Đang chờ gửi lên diễn đàn.' : 'Đang gửi lượt thả tim…';
  if (entry.status === 'sent') return comment ? 'Bình luận đã đăng lên diễn đàn.' : 'Đã thả tim.';
  if (entry.status === 'moderation') return 'Bình luận đang chờ Ban Quản trị diễn đàn duyệt.';
  if (entry.error === 'delivery_unconfirmed') return `Chưa xác nhận bình luận đã đăng. Mã tra cứu ${entry.id}.`;
  return comment ? `Gửi bình luận thất bại. Mã tra cứu ${entry.id}.` : `Thả tim thất bại. Mã tra cứu ${entry.id}.`;
}

export function ForumInteractions({ topicId }) {
  const inZalo = isZaloWebView();
  const commentId = useId();
  const visibilityId = useId();
  const request = useRef(null);
  const retry = useRef(null);
  const [check, setCheck] = useState(0);
  const [account, setAccount] = useState('checking');
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [draft, setDraft] = useState('');
  const [entries, setEntries] = useState([]);
  const [notice, setNotice] = useState('');
  const comment = entries.find(entry => entry.kind === 'comment');
  const heart = entries.find(entry => entry.kind === 'heart');
  const waiting = entries.some(pending);

  useEffect(() => () => request.current?.abort(), []);

  useEffect(() => {
    if (!inZalo) return;
    const controller = new AbortController();
    const { signal } = controller;
    const timeout = setTimeout(() => controller.abort(), 15000);
    forumInteractionRequest('account', signal).then(result => {
      if (!signal.aborted) setAccount(result.registered ? 'ready' : 'required');
    }).catch(() => {
      if (!signal.aborted || signal.reason?.name === 'AbortError') setAccount('failed');
    }).finally(() => clearTimeout(timeout));
    return () => {
      clearTimeout(timeout);
      controller.abort('unmounted');
    };
  }, [inZalo, check]);

  useEffect(() => {
    if (account !== 'ready') return;
    const controller = new AbortController();
    let timer;
    async function refresh() {
      try {
        const result = await forumInteractionRequest(`${topicId}/status`, controller.signal);
        if (!controller.signal.aborted) {
          setEntries(current => {
            const returned = new Set(result.data.map(entry => entry.id));
            return [...current.filter(entry => !returned.has(entry.id)), ...result.data];
          });
        }
      } catch {
        // The next poll can recover the status of work already in the queue.
      } finally {
        if (!controller.signal.aborted && waiting) timer = setTimeout(refresh, 10000);
      }
    }
    if (waiting) timer = setTimeout(refresh, 2500);
    else refresh();
    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, [account, topicId, waiting]);

  async function run(action) {
    if (request.current) return;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 55000);
    request.current = controller;
    setBusy(true);
    setNotice('');
    try {
      await action(controller.signal);
    } catch (error) {
      if (request.current === controller) {
        if (error.code === 'forum_account_required') setAccount('required');
        else setNotice('Chưa nhận được phản hồi từ máy chủ. Bạn có thể thử lại.');
      }
    } finally {
      clearTimeout(timeout);
      if (request.current === controller) {
        request.current = null;
        setBusy(false);
      }
    }
  }

  function signIn() {
    setConsent(false);
    return run(async (signal) => {
      const result = await syncForumProfile(signal);
      if (signal.aborted) return;
      const verified = await forumInteractionRequest('account', signal);
      if (signal.aborted) return;
      if (verified.registered) setAccount('ready');
      else setNotice(result?.profileNotice || result?.forumError || 'Chưa xác nhận được tài khoản diễn đàn. Vui lòng thử lại.');
    });
  }

  function submit(kind) {
    const body = kind === 'comment' ? draft.trim() : null;
    if (kind === 'comment' && !body) return;
    return run(async (signal) => {
      if (retry.current?.kind !== kind || retry.current?.body !== body) {
        retry.current = { kind, body, requestId: newRequestId() };
      }
      const { data } = await forumInteractionRequest(`${topicId}/actions`, signal, {
        kind, request_id: retry.current.requestId, ...(body ? { body } : {}),
      });
      if (signal.aborted) return;
      setEntries(current => [data, ...current.filter(entry => entry.id !== data.id)]);
      retry.current = null;
      if (kind === 'comment') setDraft('');
    });
  }

  return (
    <section className="forum-interactions" aria-label="Tương tác bài viết">
      {!inZalo ? <p>Mở Mini App trong Zalo để bình luận và thả tim.</p> : account === 'checking' ? (
        <p role="status">Đang kiểm tra tài khoản diễn đàn…</p>
      ) : account === 'failed' ? (
        <>
          <p role="status">Chưa kiểm tra được tài khoản diễn đàn.</p>
          <button className="secondary-button" type="button" onClick={() => { setAccount('checking'); setCheck(value => value + 1); }}>Thử lại</button>
        </>
      ) : account === 'required' ? (
        <>
          <p>Đăng nhập diễn đàn bằng Zalo để bình luận và thả tim.</p>
          <button className="secondary-button" type="button" disabled={busy} onClick={() => setConsent(true)}>
            {busy ? 'Đang đăng nhập…' : 'Đăng nhập bằng Zalo'}
          </button>
          {consent && <Sheet visible title="Đăng nhập diễn đàn" onClose={() => setConsent(false)}>
            <p>Chia sẻ tên và ảnh đại diện Zalo để tạo tài khoản diễn đàn.</p>
            <div className="forum-dialog-actions">
              <button className="secondary-button" type="button" onClick={() => setConsent(false)}>Để sau</button>
              <button className="secondary-button" type="button" onClick={signIn}>Đồng ý</button>
            </div>
          </Sheet>}
        </>
      ) : (
        <>
          <button className="secondary-button forum-heart" type="button" onClick={() => submit('heart')}
            disabled={busy || pending(heart) || heart?.status === 'sent'} aria-pressed={heart?.status === 'sent'}>
            <span aria-hidden="true">{heart?.status === 'sent' ? '♥' : '♡'}</span>
            {heart?.status === 'sent' ? 'Đã thả tim' : 'Thả tim bài viết'}
          </button>
          {heart && heart.status !== 'sent' && <p role="status">{receiptMessage(heart)}</p>}
          <form className="forum-comment-form" onSubmit={event => { event.preventDefault(); submit('comment'); }}>
            <label htmlFor={commentId}>Bình luận</label>
            <p className="forum-meta" id={visibilityId}>Bình luận hiển thị trên diễn đàn dưới tên tài khoản của bạn.</p>
            <textarea id={commentId} aria-describedby={visibilityId} rows={4} maxLength={5000} required value={draft}
              onChange={event => setDraft(event.target.value)} disabled={busy} />
            <button className="secondary-button" type="submit" disabled={busy || !draft.trim()}>Gửi bình luận</button>
          </form>
          {comment && <p role="status">{receiptMessage(comment)}</p>}
          {comment?.draft && !draft && (
            <button className="secondary-button" type="button" onClick={() => setDraft(comment.draft)}>Khôi phục bình luận</button>
          )}
        </>
      )}
      {notice && <p role="alert">{notice}</p>}
    </section>
  );
}
