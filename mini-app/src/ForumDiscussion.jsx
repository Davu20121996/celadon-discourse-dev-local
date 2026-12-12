import { useCallback, useEffect, useId, useRef, useState } from 'react';

import { forumCommentsUrl } from './community';
import { ForumInteractions } from './ForumInteractions';
import { AccountAvatar, Icon } from './icons';

const commentDate = new Intl.DateTimeFormat('vi-VN', {
  day: 'numeric', month: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Ho_Chi_Minh',
});
// Sau khi gửi: refresh nhanh hơn [0ms, 500ms, 1.5s, 3s, 6s, 12s]
const postedCommentRefreshDelays = [0, 500, 1500, 3000, 6000, 12000];

export function ForumDiscussion({ topicId, topicAuthor, onEnrollmentChanged }) {
  const headingId = useId();
  const composer = useRef(null);
  const request = useRef(null);
  const [discussion, setDiscussion] = useState({ comments: [], before: null, loadedEarlier: false });
  const [loading, setLoading] = useState('latest');
  const [notice, setNotice] = useState('');
  const [replyTo, setReplyTo] = useState(null);
  const [postedIds, setPostedIds] = useState([]);
  const [confirmedPreviews, setConfirmedPreviews] = useState([]);
  const openReplies = useRef(new Set());

  const load = useCallback(async (before, quiet = false, reset = false, expected) => {
    if (request.current) {
      if (quiet || before) return;
      request.current.abort();
    }
    const controller = new AbortController();
    request.current = controller;
    const timeout = setTimeout(() => controller.abort(), 12000);
    if (!quiet) {
      setLoading(before ? 'earlier' : 'latest');
      setNotice('');
    }

    try {
      const url = forumCommentsUrl(topicId, before, expected);
      if (!url) throw new Error('Invalid discussion URL');
      const response = await fetch(url, {
        headers: { Accept: 'application/json' }, credentials: 'omit', cache: 'no-store', signal: controller.signal,
      });
      if (controller.signal.aborted) return;
      if (response.status === 409 && before) {
        setDiscussion(current => ({ ...current, before: null, loadedEarlier: false }));
        setNotice('Danh sách bình luận đã thay đổi. Hãy bấm Làm mới.');
        return;
      }
      if (response.status === 403 || response.status === 404) {
        setDiscussion({ comments: [], before: null, closed: true, loadedEarlier: false });
        setConfirmedPreviews([]);
        setNotice('Phần thảo luận của bài viết hiện không khả dụng.');
        return;
      }
      if (!response.ok) throw new Error('Discussion unavailable');
      const data = await response.json();
      if (controller.signal.aborted) return;
      if (!Array.isArray(data.comments)) throw new Error('Invalid discussion response');
      const received = new Set(data.comments.map(comment => comment.id));
      setConfirmedPreviews(current => current.filter(comment => !received.has(comment.id)));

      setDiscussion(current => {
        if (before) {
          const shown = new Set(current.comments.map(post => post.id));
          return { ...data, comments: [...data.comments.filter(post => !shown.has(post.id)), ...current.comments], loadedEarlier: true };
        }
        if (!reset && current.loadedEarlier && data.before && data.comments.length > 0) {
          const firstNumber = data.comments[0].number;
          return { ...data, comments: [...current.comments.filter(post => post.number < firstNumber), ...data.comments],
            before: current.before, loadedEarlier: true };
        }
        return { ...data, loadedEarlier: false };
      });
      setNotice('');
      return data.comments;
    } catch {
      if (request.current === controller && !quiet) setNotice('Chưa tải được bình luận. Vui lòng thử lại.');
    } finally {
      clearTimeout(timeout);
      if (request.current === controller) {
        request.current = null;
        setLoading(null);
      }
    }
  }, [topicId]);

  useEffect(() => {
    load();
    // Poll 15s khi visible, dừng khi tab ẩn, refresh ngay khi quay lại
    const refresh = setInterval(() => {
      if (document.visibilityState !== 'hidden') load(undefined, true);
    }, 15000);

    function onVisible() {
      if (document.visibilityState === 'visible') load(undefined, true);
    }
    document.addEventListener('visibilitychange', onVisible);

    return () => {
      clearInterval(refresh);
      document.removeEventListener('visibilitychange', onVisible);
      const pending = request.current;
      request.current = null;
      pending?.abort();
    };
  }, [load]);

  const refreshAfterComment = useCallback((ids, confirmedComments = []) => {
    ids.forEach(id => openReplies.current.add(id));
    setConfirmedPreviews(current => {
      const next = new Map(current.map(comment => [comment.id, comment]));
      confirmedComments.forEach(comment => next.set(comment.id, { ...comment, expiresAt: Date.now() + 60000 }));
      return [...next.values()];
    });
    setPostedIds(current => [...new Set([...current, ...ids])]);
  }, []);

  useEffect(() => {
    if (!confirmedPreviews.length) return;
    const next = Math.min(...confirmedPreviews.map(comment => comment.expiresAt));
    const timer = setTimeout(() => setConfirmedPreviews(current => current.filter(comment => comment.expiresAt > Date.now())),
      Math.max(0, next - Date.now()));
    return () => clearTimeout(timer);
  }, [confirmedPreviews]);

  useEffect(() => {
    if (!postedIds.length) return;
    let stopped = false;
    let timer;
    const missing = new Set(postedIds);

    async function refresh(attempt) {
      const comments = await load(undefined, true, false, missing.values().next().value);
      if (stopped) return;
      comments?.forEach(comment => missing.delete(comment.id));
      if (missing.size && attempt + 1 < postedCommentRefreshDelays.length) {
        timer = setTimeout(() => refresh(attempt + 1), postedCommentRefreshDelays[attempt + 1]);
      } else {
        setPostedIds([]);
      }
    }

    timer = setTimeout(() => refresh(0), postedCommentRefreshDelays[0]);
    return () => {
      stopped = true;
      clearTimeout(timer);
    };
  }, [load, postedIds]);
  const publicIds = new Set(discussion.comments.map(comment => comment.id));
  const displayComments = [...discussion.comments, ...confirmedPreviews.filter(comment => !publicIds.has(comment.id))]
    .sort((a, b) => a.number - b.number);
  const commentsByNumber = new Map(displayComments.map(comment => [comment.number, comment]));
  const repliesByNumber = new Map();
  const threadRoots = new Map();
  const rootComments = displayComments.filter(comment => {
    const parent = commentsByNumber.get(comment.reply_to_number);
    if (!parent || parent.number >= comment.number) return true;
    const rootNumber = threadRoots.get(parent.number) ?? parent.number;
    threadRoots.set(comment.number, rootNumber);
    const replies = repliesByNumber.get(rootNumber) ?? [];
    replies.push(comment);
    repliesByNumber.set(rootNumber, replies);
    return false;
  });

  function selectReply(postId) {
    const post = discussion.comments.find(comment => comment.id === postId);
    setReplyTo(postId ? { ...post, id: postId } : null);
    if (postId) composer.current?.scrollIntoView({ block: 'nearest' });
  }

  function clearReply(postId) {
    setReplyTo(current => current?.id === postId ? null : current);
  }

  function renderComment(comment, canComment, nested = false) {
    const replies = nested ? [] : (repliesByNumber.get(comment.number) ?? []);
    const parent = commentsByNumber.get(comment.reply_to_number);
    const replyingToTopic = comment.reply_to_number === 1;
    const parentAuthor = (replyingToTopic ? topicAuthor : parent?.author)
      || (comment.reply_to_username ? `@${comment.reply_to_username}` : '');
    const date = comment.created_at && !Number.isNaN(Date.parse(comment.created_at)) ? new Date(comment.created_at) : null;

    return (
      <li className="forum-comment" key={comment.id}>
        <AccountAvatar member={{ display_name: comment.author, avatar: comment.avatar }} />
        <div className="forum-comment-content">
          <header className="forum-comment-header">
            <strong>{comment.author || 'Thành viên'}</strong>
            <span className="forum-comment-number">#{comment.number}</span>
            {date && <time dateTime={comment.created_at}>{commentDate.format(date)}</time>}
          </header>
          {comment.reply_to_number > 0 && (
            <p className="forum-comment-context">
              <Icon name="reply" />
              <span>Trả lời {replyingToTopic ? 'bài viết' : `#${comment.reply_to_number}`}
                {parentAuthor && <> của <strong>{parentAuthor}</strong></>}
              </span>
            </p>
          )}
          {comment.html
            ? <div className="forum-comment-html" dangerouslySetInnerHTML={{ __html: comment.html }} />
            : comment.body
              ? <p className="forum-comment-body">{comment.body}</p>
              : null}
          {!nested && !(comment.reply_to_number > 1) && publicIds.has(comment.id) && !discussion.closed && canComment && (
            <button className="text-button forum-comment-reply" type="button" onClick={() => selectReply(comment.id)}
              aria-label={`Trả lời ${comment.author || 'thành viên'} ở bình luận ${comment.number}`}>
              <Icon name="reply" /> Trả lời
            </button>
          )}
        </div>
        {replies.length > 0 && (
          <details className="forum-comment-thread" ref={element => {
            if (element && replies.some(reply => openReplies.current.has(reply.id))) {
              element.open = true;
              replies.forEach(reply => openReplies.current.delete(reply.id));
            }
          }}>
            <summary>{replies.length} phản hồi <Icon name="chevron" /></summary>
            <ol className="forum-comment-list">
              {replies.map(reply => renderComment(reply, canComment, true))}
            </ol>
          </details>
        )}
      </li>
    );
  }

  const comments = (canComment, refreshPermissions) => (
    <section className="forum-discussion" aria-labelledby={headingId}>
      <div className="forum-discussion-heading">
        <h3 id={headingId}>Thảo luận</h3>
        <button type="button" className="text-button" disabled={Boolean(loading)} onClick={() => {
          load(undefined, false, true);
          refreshPermissions();
        }}>
          Làm mới
        </button>
      </div>
      {notice && <p role="status">{notice}</p>}
      {discussion.before && (
        <button type="button" className="text-button forum-load-earlier" disabled={Boolean(loading)} onClick={() => load(discussion.before)}>
          {loading === 'earlier' ? 'Đang tải…' : 'Xem bình luận trước'}
        </button>
      )}
      {loading === 'latest' && displayComments.length === 0 && <p role="status">Đang tải bình luận…</p>}
      {!loading && !notice && !displayComments.length && !discussion.before && <p>Chưa có bình luận.</p>}
      {displayComments.length > 0 && (
        <ol className="forum-comment-list">
          {rootComments.map(comment => renderComment(comment, canComment))}
        </ol>
      )}
    </section>
  );

  return (
    <ForumInteractions topicId={topicId} replyTo={replyTo} onSelectReply={selectReply} onClearReply={clearReply}
      composerRef={composer} onEnrollmentChanged={onEnrollmentChanged}
      closed={discussion.closed} onCommentSubmitted={() => load(undefined, true)} onCommentSent={refreshAfterComment}>
      {comments}
    </ForumInteractions>
  );
}
