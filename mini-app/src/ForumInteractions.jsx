import { useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';

import { forumInteractionRequest, isForumEnrollmentPending, isZaloWebView, syncForumProfile } from './miniapp-api';
import { Icon } from './icons';
import { PermissionSheet } from './Sheet';
import { CommentTools } from './CommentTools';

const pending = (entry) => entry && ['queued', 'processing'].includes(entry.status);
const defaultMinCommentLength = 20;
const commentUnavailable = 'Tài khoản của bạn chưa có quyền bình luận trong chủ đề này.';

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
  if (entry.error === 'reply_target_unavailable') return 'Bình luận gốc đã thay đổi hoặc không còn hiển thị.';
  if (entry.error === 'topic_closed') return 'Chủ đề đã đóng bình luận.';
  if (entry.error === 'comment_reply_forbidden') return commentUnavailable;
  if (entry.error === 'comment_permission_unavailable') return 'Chưa xác minh được quyền bình luận với diễn đàn.';
  if (entry.error === 'image_upload_http_403') return 'Tài khoản chưa được phép tải ảnh lên diễn đàn.';
  if (entry.error?.startsWith('image_upload_')) return 'Chưa tải được ảnh lên diễn đàn. Hãy kiểm tra ảnh và thử lại.';
  if (entry.error === 'comment_duplicate') return 'Bình luận quá giống nội dung bạn vừa đăng.';
  if (entry.error === 'comment_too_short') return 'Nội dung quá ngắn. Bạn viết thêm rồi gửi lại nhé.';
  if (entry.error === 'comment_reply_limit') return 'Bạn đã đạt giới hạn trả lời. Vui lòng chờ người khác phản hồi rồi thử lại.';
  if (comment && ['comment_rejected_http_422', 'http_422'].includes(entry.error)) {
    return 'Diễn đàn từ chối bình luận. Hãy khôi phục bản nháp và chỉnh sửa trước khi gửi lại.';
  }
  if (entry.error === 'delivery_unconfirmed') return 'Chưa xác nhận bình luận đã đăng.';
  return comment ? 'Gửi bình luận thất bại.' : 'Thả tim thất bại.';
}

function ForumErrorPopup({ feedback, onClose }) {
  const titleId = useId();
  const messageId = useId();
  const button = useRef(null);

  useEffect(() => {
    document.activeElement?.blur();
    button.current?.focus({ preventScroll: true });
    const overflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => { document.body.style.overflow = overflow; };
  }, []);

  return createPortal(
    <div className="forum-error-overlay">
      <div className="forum-error-popup" role="alertdialog" aria-modal="true"
        aria-labelledby={titleId} aria-describedby={messageId}
        onKeyDown={event => {
          if (event.key === 'Escape') onClose();
          if (event.key === 'Tab') { event.preventDefault(); button.current?.focus(); }
        }}>
        <span className="forum-error-icon" aria-hidden="true">!</span>
        <h3 id={titleId}>{feedback.title}</h3>
        <p id={messageId}>{feedback.message}</p>
        <button ref={button} type="button" className="forum-error-close" onClick={onClose}>Đã hiểu</button>
      </div>
    </div>, document.body,
  );
}

export function ForumInteractions({ topicId, replyTo, comments, closed, onSelectReply, onClearReply, onCommentSent, onEnrollmentChanged, onDiscussionVisibilityChange, composerRef, topicAuthor, onOptimisticComment, onRemoveOptimistic, onUpdateOptimistic, children }) {
  const inZalo = isZaloWebView();
  const request = useRef(null);
  const retry = useRef(null);
  const editor = useRef(null);
  const refreshPermissions = useRef(null);
  const seenComments = useRef(new Set());
  const pendingComments = useRef(new Set());
  const statusPage = useRef(null);
  const firstCheck = useRef(true);
  const trackedActions = useRef(new Set());
  const shownFailures = useRef(new Set());
  const [account, setAccount] = useState('checking');
  const [canComment, setCanComment] = useState(null);
  const [checkingPermission, setCheckingPermission] = useState(false);
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);
  const [draft, setDraft] = useState('');
  const [images, setImages] = useState([]);
  const [picking, setPicking] = useState(false);
  const draftImages = useRef(new Map());
  const [minCommentLength, setMinCommentLength] = useState(defaultMinCommentLength);
  const [entries, setEntries] = useState([]);
  const [notice, setNotice] = useState('');
  const [feedback, setFeedback] = useState(null);
  const comment = entries.find(entry => entry.kind === 'comment');
  const heart = entries.find(entry => entry.kind === 'heart');
  const heartSent = heart?.status === 'sent';
  const watchKey = entries.filter(pending).map(entry => entry.id).slice(0, 20).sort().join(',');
  const keepEditor = inZalo && account === 'ready' && canComment === true && !closed;
  const showDiscussion = keepEditor && !checkingPermission;
  useEffect(() => onDiscussionVisibilityChange(showDiscussion), [showDiscussion, onDiscussionVisibilityChange]);
  const commentLength = [...draft.trim()].length;
  const charactersRemaining = minCommentLength - commentLength;

  useEffect(() => () => request.current?.abort(), []);

  useEffect(() => {
    for (const entry of entries) {
      if (!entry._requestId) continue;
      if (entry.status === 'moderation') {
        onRemoveOptimistic?.(entry._requestId);
      } else if (pending(entry)) {
        const limited = entry.status === 'queued' && entry.retry_after > 0;
        onUpdateOptimistic?.(entry._requestId, {
          optimisticStatus: limited ? 'rate_limited' : 'sending',
          retryAt: limited ? Date.now() + entry.retry_after * 1000 : null,
        });
      }
    }
  }, [entries, onRemoveOptimistic, onUpdateOptimistic]);

  useEffect(() => {
    entries.filter(pending).forEach(entry => trackedActions.current.add(entry.id));
    const failed = entries.filter(entry => entry.status === 'failed' && trackedActions.current.has(entry.id)
      && !shownFailures.current.has(entry.id));
    if (!failed.length) return;
    failed.forEach(entry => shownFailures.current.add(entry.id));
    if (failed.some(entry => entry.error === 'comment_reply_forbidden')) setCanComment(false);
    else if (failed.some(entry => entry.error === 'comment_permission_unavailable')) setCanComment(null);
    // Xóa optimistic comment tương ứng khi Discourse từ chối sau khi đã nhận
    failed.forEach(entry => { if (entry._requestId) onRemoveOptimistic?.(entry._requestId); });
    setFeedback({ title: failed[0].kind === 'comment' ? 'Chưa gửi được bình luận' : 'Chưa thả tim được',
      message: receiptMessage(failed[0]) });
  }, [entries, onRemoveOptimistic]);

  useEffect(() => {
    if (replyTo && account === 'ready') editor.current?.focus({ preventScroll: true });
  }, [replyTo, account]);

  useEffect(() => {
    entries.filter(entry => entry.kind === 'comment' && pending(entry))
      .forEach(entry => pendingComments.current.add(entry.id));
    const posted = entries.filter(entry => entry.kind === 'comment' && entry.status === 'sent'
      && pendingComments.current.has(entry.id) && !seenComments.current.has(entry.id));
    if (!posted.length) return;
    posted.forEach(entry => seenComments.current.add(entry.id));
    posted.forEach(entry => draftImages.current.delete(entry.id));
    onCommentSent(posted, statusPage.current);
    statusPage.current = null;
  }, [entries, onCommentSent]);

  useEffect(() => {
    if (!inZalo || !['checking', 'pending', 'ready'].includes(account)) return;
    let stopped = false;
    let controller;
    let timer;
    async function refresh() {
      if (stopped || controller) return;
      const current = new AbortController();
      controller = current;
      setCheckingPermission(true);
      const timeout = setTimeout(() => current.abort(), 15000);
      let keepPolling = false;
      try {
        const result = await forumInteractionRequest('account', current.signal, { topic_id: String(topicId) });
        if (stopped || controller !== current) return;
        setMinCommentLength(result.min_comment_length ?? defaultMinCommentLength);
        setCanComment(result.can_comment ?? null);
        const enrollment = result.forum_enrollment;
        if (isForumEnrollmentPending(enrollment)) {
          setAccount('pending');
          onEnrollmentChanged(undefined, enrollment);
          keepPolling = true;
          return;
        }

        setAccount(result.registered ? 'ready' : result.account_inactive ? 'inactive' : 'required');
        if (enrollment?.status === 'ready' && result.registered) onEnrollmentChanged(undefined, enrollment);
        if (enrollment?.status === 'failed' && !result.registered) {
          onEnrollmentChanged(undefined, enrollment);
          setNotice('Chưa cấp được tài khoản diễn đàn. Hãy thử lại hoặc liên hệ Ban Quản trị.');
        }
      } catch {
        if (stopped || controller !== current) return;
        if (account === 'pending') keepPolling = true;
        else if (account === 'ready') setCanComment(null);
        else setAccount('failed');
      } finally {
        clearTimeout(timeout);
        if (!stopped && controller === current) {
          controller = null;
          setCheckingPermission(false);
          if (keepPolling) timer = setTimeout(refresh, 8000);
        }
      }
    }

    function refreshOnReturn() {
      if (document.visibilityState === 'hidden') {
        controller?.abort();
        controller = null;
        // The native image picker can hide the WebView. Keep it mounted until permissions return.
        setCheckingPermission(true);
      } else if (document.visibilityState === 'visible') refresh();
    }
    if (account === 'ready') {
      refreshPermissions.current = refresh;
      document.addEventListener('visibilitychange', refreshOnReturn);
    } else if (account === 'pending') timer = setTimeout(refresh, 2500);
    else refresh();
    return () => {
      stopped = true;
      refreshPermissions.current = null;
      document.removeEventListener('visibilitychange', refreshOnReturn);
      clearTimeout(timer);
      controller?.abort();
    };
  }, [inZalo, account, topicId, onEnrollmentChanged]);

  useEffect(() => {
    if (account !== 'ready') return;
    const watch = watchKey ? watchKey.split(',') : [];
    const controller = new AbortController();
    let timer;
    let checks = 0;
    async function refresh() {
      const attempt = new AbortController();
      const abortAttempt = () => attempt.abort();
      controller.signal.addEventListener('abort', abortAttempt, { once: true });
      const timeout = setTimeout(abortAttempt, 12000);
      let retryDelay = 0;
      try {
        const result = await forumInteractionRequest(`${topicId}/status`, attempt.signal, {
          watch, on_open: firstCheck.current && showDiscussion,
        });
        if (!controller.signal.aborted) {
          if (showDiscussion && firstCheck.current && result.discussion) onCommentSent([], result.discussion);
          else statusPage.current = showDiscussion ? result.discussion : null;
          firstCheck.current = false;
          const remaining = result.data.filter(entry => watch.includes(entry.id) && pending(entry));
          if (remaining.length && remaining.every(entry => entry.retry_after > 0)) {
            retryDelay = Math.min(30, ...remaining.map(entry => entry.retry_after)) * 1000 + 150;
            checks = 0;
          }
          setEntries(current => {
            const returned = new Set(result.data.map(entry => entry.id));
            const combined = [...current.filter(entry => !returned.has(entry.id)), ...result.data];
            // Giữ _requestId từ entry cũ để onUpdateOptimistic hoạt động đúng
            combined.forEach(entry => {
              if (!entry._requestId) {
                const old = current.find(e => e.id === entry.id);
                if (old?._requestId) entry._requestId = old._requestId;
              }
            });
            return combined.sort((a, b) => b.id.localeCompare(a.id));
          });
        }
      } catch {
        // The next poll can recover the status of work already in the queue.
      } finally {
        clearTimeout(timeout);
        controller.signal.removeEventListener('abort', abortAttempt);
        if (!controller.signal.aborted && (watch.length || (firstCheck.current && checks < 2))) {
          timer = setTimeout(refresh, retryDelay || [300, 600, 1100, 2000][checks++] || 3000);
        }
      }
    }
    if (watch.length) timer = setTimeout(refresh, 150);
    else if (firstCheck.current) refresh();
    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, [account, topicId, watchKey, onCommentSent, showDiscussion]);

  async function run(action, kind, optimisticRequestId) {
    if (request.current) return;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 55000);
    request.current = controller;
    setBusy(true);
    if (kind === 'comment' || kind === 'heart') setFeedback(null);
    else setNotice('');
    try {
      await action(controller.signal);
    } catch (error) {
      // Xóa optimistic comment khi lỗi — dù lỗi đã được throw từ trong action
      if (optimisticRequestId) onRemoveOptimistic?.(optimisticRequestId);
      if (request.current === controller) {
        if (error.code === 'forum_account_required') setAccount('required');
        if (error.code === 'forum_reply_forbidden') setCanComment(false);
        if (error.code === 'forum_permission_unavailable') setCanComment(null);
        if (kind === 'comment' || kind === 'heart') {
          const known = ['forum_image_invalid', 'forum_account_required', 'forum_reply_target_unavailable', 'forum_topic_closed',
            'forum_reply_forbidden', 'forum_permission_unavailable', 'forum_comment_too_short'].includes(error.code);
          setFeedback({
            title: kind === 'comment' ? 'Chưa gửi được bình luận' : 'Chưa thả tim được',
            message: known ? error.message : 'Chưa nhận được phản hồi từ máy chủ. Vui lòng thử lại.',
          });
        } else if (error.code !== 'forum_account_required') setNotice('Chưa nhận được phản hồi từ máy chủ. Bạn có thể thử lại.');
      }
    } finally {
      clearTimeout(timeout);
      if (request.current === controller) {
        request.current = null;
        setBusy(false);
      }
    }
  }

  function signIn(sharePhone) {
    setConsent(false);
    return run(async (signal) => {
      const result = await syncForumProfile(signal, { sharePhone });
      if (signal.aborted) return;
      if (result?.phoneNotice) setNotice(result.phoneNotice);
      if (isForumEnrollmentPending(result?.forumEnrollment)) {
        onEnrollmentChanged(result.member, result.forumEnrollment);
        setAccount('pending');
        return;
      }
      const verified = await forumInteractionRequest('account', signal, { topic_id: String(topicId) });
      if (signal.aborted) return;
      setMinCommentLength(verified.min_comment_length ?? defaultMinCommentLength);
      setCanComment(verified.can_comment ?? null);
      if (isForumEnrollmentPending(verified.forum_enrollment)) {
        onEnrollmentChanged(result?.member, verified.forum_enrollment);
        setAccount('pending');
      } else if (verified.registered) {
        setAccount('ready');
        onEnrollmentChanged(result?.member?.forum_profile_synced ? result.member : undefined, verified.forum_enrollment);
      } else if (verified.account_inactive) setAccount('inactive');
      else setNotice(result?.profileNotice || 'Chưa xác nhận được tài khoản diễn đàn. Vui lòng thử lại.');
    });
  }

  function submit(kind) {
    if (request.current) return;
    const body = kind === 'comment' ? draft.trim() : null;
    const parentId = kind === 'comment' ? replyTo?.id : undefined;
    if (kind === 'comment') {
      if (!showDiscussion || picking || pending(comment)) return;
      if (!images.length && charactersRemaining > 0) {
        setFeedback({ title: 'Bình luận quá ngắn', message: `Vui lòng nhập ít nhất ${minCommentLength} ký tự.` });
        return;
      }
    }
    const attachments = kind === 'comment' ? images : null;
    if (retry.current?.kind !== kind || retry.current?.body !== body || retry.current?.parentId !== parentId || retry.current?.images !== attachments) {
      retry.current = { kind, body, parentId, images: attachments, requestId: newRequestId() };
    }
    const requestId = retry.current.requestId;

    // Hiện comment optimistic ngay lập tức — không chờ server
    const hasOptimistic = kind === 'comment';
    if (hasOptimistic) onOptimisticComment?.(requestId, body, replyTo, attachments);

    return run(async (signal) => {
      const { data: serverEntry } = await forumInteractionRequest(`${topicId}/actions`, signal, {
        kind, request_id: requestId, ...(body ? { body } : {}),
        ...(attachments?.length ? { images: attachments } : {}),
        ...(parentId ? { reply_to_post_id: parentId } : {}),
      });

      if (signal.aborted) return;
      trackedActions.current.add(serverEntry.id);
      const entryWithRequestId = kind === 'comment'
        ? { ...serverEntry, _requestId: requestId }
        : serverEntry;
      setEntries(current => [entryWithRequestId, ...current.filter(entry => entry.id !== serverEntry.id)]);
      retry.current = null;
      if (kind === 'comment') {
        pendingComments.current.add(serverEntry.id);
        draftImages.current.clear();
        if (attachments?.length) draftImages.current.set(serverEntry.id, attachments);
        setImages([]);
        setDraft('');
        onClearReply(parentId);
      }
    }, kind, hasOptimistic ? requestId : null);
  }

  const composer = (
    <section ref={composerRef} className="forum-composer forum-interactions" aria-label="Viết bình luận"
      style={keepEditor && checkingPermission ? { display: 'none' } : undefined}>
      {replyTo && showDiscussion && (
        <div className="forum-reply-target">
          <strong>Đang trả lời {replyTo.number ? `#${replyTo.number}` : 'bình luận đã chọn'}
            {replyTo.author && <> của {replyTo.author}</>}
          </strong>
          <button type="button" className="text-button" disabled={busy} onClick={() => onClearReply(replyTo.id)}>Bỏ chọn</button>
        </div>
      )}
      {account === 'pending' ? (
        <p role="status">Đã nhận yêu cầu. Đang chờ cấp tài khoản diễn đàn…</p>
      ) : ['failed', 'inactive'].includes(account) ? (
        <>
          <p role="status">{account === 'inactive'
            ? 'Tài khoản diễn đàn chưa hoạt động. Vui lòng liên hệ Ban Quản trị.'
            : 'Chưa kiểm tra được tài khoản diễn đàn.'}</p>
          <button className="secondary-button" type="button" onClick={() => { setNotice(''); setAccount('checking'); }}>Thử lại</button>
        </>
      ) : account === 'required' ? (
        <>
          <p>Đăng nhập diễn đàn bằng Zalo để bình luận và thả tim.</p>
          <button className="secondary-button" type="button" disabled={busy} onClick={() => setConsent(true)}>
            {busy ? 'Đang đăng nhập…' : 'Đăng nhập bằng Zalo'}
          </button>
          {consent && <PermissionSheet onClose={() => setConsent(false)} onConfirm={signIn} />}
        </>
      ) : (
        <>
          <CommentTools {...{ editor, draft, setDraft, images, setImages, busy, replyTo, comments, topicAuthor, setFeedback, picking, setPicking }}
            sending={pending(comment)} onSend={() => submit('comment')} />
          {comment?.status === 'failed' && (comment.draft || draftImages.current.has(comment.id)) && !draft && !images.length && (
            <button className="secondary-button" type="button" onClick={() => {
              setDraft(comment.draft ?? '');
              setImages(draftImages.current.get(comment.id) ?? []);
              onSelectReply(comment.reply_to_post_id);
            }}>Khôi phục bình luận</button>
          )}
        </>
      )}
      {notice && <p role="alert">{notice}</p>}
    </section>
  );

  return (
    <>
      {inZalo && account === 'ready' && <div className="forum-post-actions">
        {heart && !heartSent && heart.status !== 'failed' && (
          <span className="forum-heart-status" role="status">{receiptMessage(heart)}</span>
        )}
        <button className="forum-heart" type="button" aria-label="Thả tim bài viết" aria-pressed={heartSent}
          disabled={busy || pending(heart) || heartSent} onClick={() => submit('heart')}>
          <Icon name="heart" />
        </button>
      </div>}
      {inZalo && account === 'ready' && !checkingPermission && (canComment === false || closed) && (
        <p className="forum-comment-notice" role="status">Tài khoản chưa thể tương tác chuyên mục này.</p>
      )}
      {inZalo && account === 'ready' && canComment === null && !checkingPermission && !closed && (
        <div role="status">
          Chưa xác minh được quyền với diễn đàn.{' '}
          <button type="button" className="text-button" onClick={() => refreshPermissions.current?.()}>Thử lại</button>
        </div>
      )}
      {showDiscussion && children(() => refreshPermissions.current?.())}
      {(keepEditor || (inZalo && !['checking', 'ready'].includes(account))) && composer}
      {feedback && <ForumErrorPopup feedback={feedback} onClose={() => setFeedback(null)} />}
    </>
  );
}
