import { useCallback, useEffect, useId, useRef, useState } from 'react';

import { forumCommentsUrl, memberReadUrl } from './community';
import { fetchForum } from './miniapp-api';
import { ForumHtml } from './ForumHtml';
import { ForumInteractions } from './ForumInteractions';
import { LocalCommentImage } from './CommentTools';
import { AccountAvatar, Icon } from './icons';

const commentDate = new Intl.DateTimeFormat('vi-VN', {
  day: 'numeric', month: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Ho_Chi_Minh',
});
// Sau khi gửi: refresh [0ms, 200ms, 600ms, 1200ms, 2500ms, 5000ms] — nhanh hơn để hiện comment sớm
const postedCommentRefreshDelays = [0, 200, 600, 1200, 2500, 5000];

function mergePage(current, data, before, reset) {
  if (before) {
    const shown = new Set(current.comments.map(post => post.id));
    return { ...current, before: data.before, comments: [...data.comments.filter(post => !shown.has(post.id)), ...current.comments], loadedEarlier: true };
  }
  if (!reset && current.loadedEarlier && data.before && data.comments.length > 0) {
    const firstNumber = data.comments[0].number;
    return { ...data, comments: [...current.comments.filter(post => post.number < firstNumber), ...data.comments],
      before: current.before, loadedEarlier: true };
  }
  return { ...data, loadedEarlier: false };
}

export function ForumDiscussion({ topicId, topicAuthor, topicAuthorUsername, onEnrollmentChanged, onReplyCount, member, memberOnly, onAccessLost }) {
  const headingId = useId();
  const composer = useRef(null);
  const request = useRef(null);
  const [visible, setVisible] = useState(false);
  const [discussion, setDiscussion] = useState({ comments: [], before: null, loadedEarlier: false });
  const [loading, setLoading] = useState('latest');
  const [notice, setNotice] = useState('');
  const [replyTo, setReplyTo] = useState(null);
  const [postedIds, setPostedIds] = useState([]);
  // optimisticComments: Map<requestId, commentObject> — hiện ngay sau khi user gửi,
  // swap silent khi real comment về, xóa nếu fail.
  const [optimisticComments, setOptimisticComments] = useState(new Map());
  const openReplies = useRef(new Set());
  const version = useRef(null);
  useEffect(() => {
    onReplyCount(visible && !discussion.closed && Number.isInteger(discussion.replies) ? discussion.replies : null);
  }, [visible, discussion.closed, discussion.replies, onReplyCount]);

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
      const currentVersion = quiet && !expected ? version.current : undefined;
      const url = memberOnly ? memberReadUrl('comments', { topic_id: topicId, ...(before ? { before } : {}),
        ...(expected ? { expected } : {}), ...(currentVersion ? { version: currentVersion } : {}) })
        : forumCommentsUrl(topicId, before, expected, currentVersion);
      if (!url) throw new Error('Invalid discussion URL');
      const response = await fetchForum(url, controller.signal);
      if (controller.signal.aborted) return;
      if (memberOnly && [401, 403, 404].includes(response.status)) {
        onAccessLost();
        return;
      }
      if (response.status === 409 && before) {
        setDiscussion(current => ({ ...current, before: null, loadedEarlier: false }));
        setNotice('Danh sách bình luận đã thay đổi. Hãy bấm Làm mới.');
        return;
      }
      if (response.status === 403 || response.status === 404) {
        version.current = null;
        setDiscussion({ comments: [], before: null, closed: true, loadedEarlier: false });
        setNotice('Phần thảo luận của bài viết hiện không khả dụng.');
        return;
      }
      if (!response.ok) throw new Error('Discussion unavailable');
      const data = await response.json();
      if (controller.signal.aborted) return;
      if (data.unchanged) return;
      if (!Array.isArray(data.comments)) throw new Error('Invalid discussion response');

      if (!before) version.current = data.version;
      setDiscussion(current => mergePage(current, data, before, reset));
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
  }, [topicId, memberOnly, onAccessLost]);

  useEffect(() => {
    if (!visible) {
      version.current = null;
      setDiscussion({ comments: [], before: null, loadedEarlier: false });
      setReplyTo(null);
      setPostedIds([]);
      setOptimisticComments(new Map());
      return;
    }
    load();
    const refresh = setInterval(() => {
      if (document.visibilityState !== 'hidden') load(undefined, true);
    }, 6000);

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
  }, [load, visible]);

  // Khi server confirm thành công hoặc fail — xóa optimistic tương ứng.
  const removeOptimisticComment = useCallback((requestId) => {
    setOptimisticComments(prev => {
      if (!prev.has(requestId)) return prev;
      const next = new Map(prev);
      next.delete(requestId);
      return next;
    });
  }, []);

  // Thêm comment optimistic ngay khi user nhấn Gửi — trước khi server xác nhận.
  const addOptimisticComment = useCallback((requestId, body, replyToPost, images) => {
    const fake = {
      id: 'optimistic:' + requestId,
      _requestId: requestId,
      optimistic: true,
      optimisticStatus: images.length ? 'uploading' : 'sending',
      retryAt: null, // timestamp ms khi hết rate limit
      number: null,
      author: member?.display_name ?? '',
      username: null,
      avatar: member?.avatar ?? null,
      created_at: new Date().toISOString(),
      body,
      images,
      html: null,
      reply_to_number: replyToPost?.number ?? null,
      reply_to_username: replyToPost?.username ?? null,
    };
    setOptimisticComments(prev => new Map(prev).set(requestId, fake));
  }, [member]);

  // Cập nhật trạng thái optimistic comment — dùng khi rate-limited.
  const updateOptimisticComment = useCallback((requestId, patch) => {
    setOptimisticComments(prev => {
      const existing = prev.get(requestId);
      if (!existing) return prev;
      return new Map(prev).set(requestId, { ...existing, ...patch });
    });
  }, []);

  const refreshAfterComment = useCallback((posted, page) => {
    const ids = posted.map(entry => entry.post_id).filter(Boolean);
    for (const entry of posted) {
      if (!entry._requestId) continue;
      if (entry.post_id && !page?.comments?.some(post => post.id === entry.post_id)) {
        updateOptimisticComment(entry._requestId, { postId: entry.post_id, optimisticStatus: 'sent' });
      } else {
        removeOptimisticComment(entry._requestId);
      }
    }
    ids.forEach(id => openReplies.current.add(id));
    if (Array.isArray(page?.comments)) {
      request.current?.abort();
      request.current = null;
      setLoading(null);
      setNotice('');
      version.current = page.version;
      setDiscussion(current => mergePage(current, page));
    }
    setPostedIds(current => [...new Set([...current, ...ids])].filter(id => !page?.comments?.some(post => post.id === id)));
  }, [removeOptimisticComment, updateOptimisticComment]);

  useEffect(() => {
    if (!visible || !postedIds.length) return;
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
  }, [visible, load, postedIds]);

  // Keep the local preview until the public read catches up or the bounded refresh ends.
  useEffect(() => {
    for (const comment of optimisticComments.values()) {
      if (comment.postId && (!postedIds.includes(comment.postId)
        || discussion.comments.some(post => post.id === comment.postId))) {
        removeOptimisticComment(comment._requestId);
      }
    }
  }, [discussion.comments, optimisticComments, postedIds, removeOptimisticComment]);

  const realIds = new Set(discussion.comments.map(c => c.id));
  const pendingOptimistic = [...optimisticComments.values()].filter(c => !realIds.has(c.postId));
  const displayComments = [...discussion.comments, ...pendingOptimistic];

  // Tick 1s để cập nhật countdown rate-limit trên optimistic comments.
  const [, setTick] = useState(0);
  const hasRateLimited = pendingOptimistic.some(c => c.optimisticStatus === 'rate_limited');
  useEffect(() => {
    if (!hasRateLimited) return;
    const id = setInterval(() => setTick(t => t + 1), 1000);
    return () => clearInterval(id);
  }, [hasRateLimited]);

  const commentsByNumber = new Map(displayComments.filter(c => c.number).map(comment => [comment.number, comment]));
  const repliesByNumber = new Map();
  const threadRoots = new Map();
  const rootComments = displayComments.filter(comment => {
    if (comment.optimistic) return true; // optimistic luôn hiện ở cuối, không nest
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

  function renderComment(comment, nested = false) {
    const replies = nested ? [] : (repliesByNumber.get(comment.number) ?? []);
    const parent = commentsByNumber.get(comment.reply_to_number);
    const replyingToTopic = comment.reply_to_number === 1;
    const parentAuthor = (replyingToTopic ? topicAuthor : parent?.author)
      || (comment.reply_to_username ? `@${comment.reply_to_username}` : '');
    const date = comment.created_at && !Number.isNaN(Date.parse(comment.created_at)) ? new Date(comment.created_at) : null;

    let optimisticLabel = null;
    if (comment.optimistic) {
      if (comment.optimisticStatus === 'sent') {
        optimisticLabel = <span role="status">Đã gửi</span>;
      } else if (comment.optimisticStatus === 'rate_limited' && comment.retryAt) {
        const secsLeft = Math.max(0, Math.ceil((comment.retryAt - Date.now()) / 1000));
        optimisticLabel = (
          <span className="forum-comment-waiting" aria-label="Đang chờ gửi" aria-live="polite">
            {secsLeft ? `Tự gửi lại sau ${secsLeft} giây` : 'Đang gửi lại…'}
          </span>
        );
      } else {
        optimisticLabel = (
          <span className="forum-comment-sending" role="status">
            {comment.optimisticStatus === 'uploading' ? 'Đang tải ảnh lên…' : 'Đang gửi…'}
          </span>
        );
      }
    }

    return (
      <li className={`forum-comment${comment.optimistic ? ' forum-comment--optimistic' : ''}`} key={comment.id}>
        <AccountAvatar member={{ display_name: comment.author, avatar: comment.avatar }} />
        <div className="forum-comment-content">
          <header className="forum-comment-header">
            <strong>{comment.author || 'Thành viên'}</strong>
            {comment.number && <span className="forum-comment-number">#{comment.number}</span>}
            {comment.optimistic
              ? optimisticLabel
              : date && <time dateTime={comment.created_at}>{commentDate.format(date)}</time>}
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
            ? <ForumHtml className="forum-comment-html" html={comment.html} />
            : comment.body
              ? <p className="forum-comment-body">{comment.body}</p>
              : null}
          {comment.optimistic && comment.images.length > 0 && (
            <div className="forum-pending-images">
              {comment.images.map((image, index) => <LocalCommentImage key={index} image={image} />)}
            </div>
          )}
          {!nested && !(comment.reply_to_number > 1) && !comment.optimistic && (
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
              {replies.map(reply => renderComment(reply, true))}
            </ol>
          </details>
        )}
      </li>
    );
  }

  const comments = (refreshPermissions) => (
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
          {rootComments.map(comment => renderComment(comment))}
        </ol>
      )}
    </section>
  );

  return (
    <ForumInteractions topicId={topicId} replyTo={replyTo} onSelectReply={selectReply} onClearReply={clearReply}
      composerRef={composer} onEnrollmentChanged={onEnrollmentChanged} onDiscussionVisibilityChange={setVisible}
      topicAuthor={topicAuthorUsername ? { username: topicAuthorUsername, name: topicAuthor } : null}
      comments={displayComments} closed={discussion.closed} onCommentSent={refreshAfterComment}
      onOptimisticComment={addOptimisticComment} onRemoveOptimistic={removeOptimisticComment}
      onUpdateOptimistic={updateOptimisticComment}>
      {comments}
    </ForumInteractions>
  );
}
