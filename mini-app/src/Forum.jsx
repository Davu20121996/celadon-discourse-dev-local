import { useCallback, useEffect, useRef, useState } from 'react';

import { forumFeedUrl, forumTopicUrl, memberReadUrl } from './community';
import { fetchForum } from './miniapp-api';
import { MaintenanceCalendar, vietnamToday } from './MaintenanceCalendar';
import { ForumDiscussion } from './ForumDiscussion';
import { ForumHtml } from './ForumHtml';
import { Icon } from './icons';

const accessMessages = {
  forum_review_not_configured: 'Chuyên mục Dev chưa được cấu hình trên backend. Vui lòng báo quản trị viên kiểm tra đường dẫn chuyên mục.',
  forum_review_access_denied: 'Chưa đọc được bài trong Dev. Tài khoản diễn đàn liên kết với Zalo cần có quyền Xem đúng chuyên mục; quản trị viên cũng cần kiểm tra đường dẫn và quyền API.',
  forum_api_denied: 'Diễn đàn từ chối yêu cầu xác minh tài khoản. Vui lòng báo Ban Quản trị kiểm tra kết nối.',
  forum_actor_denied: 'Diễn đàn từ chối yêu cầu xem nội dung. Nếu bạn đã được cấp quyền, vui lòng báo Ban Quản trị kiểm tra kết nối.',
  forum_account_required: 'Tài khoản Zalo chưa liên kết với tài khoản diễn đàn đang hoạt động. Hãy kiểm tra mục Cá nhân.',
  forum_group_required: 'Tài khoản diễn đàn chưa thuộc nhóm được phép xem mục này. Vui lòng liên hệ Ban Quản trị.',
  forum_group_invalid: 'Cấu hình nhóm cư dân chưa hợp lệ. Vui lòng báo Ban Quản trị.',
  forum_group_not_found: 'Không tìm thấy nhóm cư dân đã cấu hình trên diễn đàn. Vui lòng báo Ban Quản trị.',
  forum_group_api_denied: 'Diễn đàn từ chối yêu cầu kiểm tra nhóm cư dân. Vui lòng báo Ban Quản trị.',
  forum_group_rate_limit: 'Diễn đàn đang giới hạn lượt truy cập. Vui lòng thử lại sau ít phút.',
  forum_group_unavailable: 'Chưa kiểm tra được quyền thành viên trên diễn đàn. Vui lòng thử lại.',
};

function useForum(url, timeoutMs = 7500, memberSession, memberFallback) {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState({});
  const retry = useCallback(() => setAttempt(value => value + 1), []);

  useEffect(() => {
    if (!url || (memberSession && memberSession !== 'verified')) return undefined;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), timeoutMs);
    let active = true;

    async function load() {
      try {
        let response = await fetchForum(url, controller.signal);
        let useFallback = memberFallback && [403, 404].includes(response.status);
        let data;
        if (memberFallback && response.ok && memberFallback.includes('/read/category?')) {
          data = await response.json();
          // Some restricted categories return an empty list to a guest.
          if (data.configured !== false && data.topics?.length === 0 && !data.subcategories?.length) {
            const authenticated = await fetchForum(memberFallback, controller.signal);
            if (authenticated.ok || [401, 404, 502].includes(authenticated.status)) {
              response = authenticated;
              useFallback = true;
            }
          }
        } else if (useFallback) response = await fetchForum(memberFallback, controller.signal);
        if ((memberSession || useFallback) && !response.ok) {
          const body = await response.json().catch(() => null);
          const reason = Object.hasOwn(accessMessages, body?.error) ? accessMessages[body.error] : ({
            401: 'Phiên đăng nhập Zalo đã hết hạn. Hãy mở lại Mini App.',
            403: 'Tài khoản diễn đàn chưa được phép xem nội dung này.',
            404: 'Nội dung không còn tồn tại hoặc tài khoản chưa có quyền xem trên diễn đàn.',
            409: 'Liên kết tài khoản diễn đàn đã thay đổi. Vui lòng kiểm tra mục Cá nhân.',
            429: accessMessages.forum_group_rate_limit,
          })[response.status] ?? 'Chưa kết nối được với diễn đàn. Vui lòng thử lại.';
          if (active) setResult({ url, attempt, reason });
          return;
        }
        if (response.status === 404 || response.status === 403) {
          if (active) setResult({ url, attempt, ...(url.includes('review_preview=1')
            ? { reason: 'Chưa đọc được bài mẫu. Vui lòng báo Ban Quản trị kiểm tra cấu hình API Review.' }
            : { unavailable: true }) });
          return;
        }
        if (!response.ok) throw new Error('Forum unavailable');
        if (!data || useFallback) data = await response.json();
        if (active) setResult({ url, attempt, data, memberOnly: Boolean(memberSession || useFallback) });
      } catch {
        if (active) setResult({ url, attempt, failed: true });
      } finally {
        clearTimeout(timeout);
      }
    }

    load();
    return () => {
      active = false;
      clearTimeout(timeout);
      controller.abort();
    };
  }, [url, attempt, timeoutMs, memberSession, memberFallback]);

  useEffect(() => {
    if (!(memberSession === 'verified' && url?.includes('/read/category?')) && !memberFallback?.includes('/read/category?')) return undefined;
    function verifyOnResume() {
      if (document.visibilityState === 'visible') retry();
    }
    document.addEventListener('visibilitychange', verifyOnResume);
    return () => document.removeEventListener('visibilitychange', verifyOnResume);
  }, [memberSession, memberFallback, url, retry]);

  if (memberSession && memberSession !== 'verified') return memberSession === 'loading' ? { loading: true } : { signedOut: true };
  return {
    ...(!url ? { failed: true } : result.url === url && result.attempt === attempt
      && (!result.memberOnly || memberSession === 'verified' || memberFallback) ? result : { loading: true }),
    retry,
  };
}

function ForumStatus({ result, message }) {
  if (result.signedOut) return <p className="forum-status" role="status">Hãy mở Mini App trong Zalo và đăng nhập để xem mục này.</p>;
  if (result.reason) return (
    <div className="forum-status">
      <p role="status">{result.reason}</p>
      <button className="secondary-button" onClick={result.retry}>Kiểm tra lại</button>
    </div>
  );
  if (result.loading) return <p className="forum-status" role="status">Đang tải bài viết…</p>;

  return (
    <div className="forum-status">
      <p role="status">{result.failed ? 'Chưa tải được diễn đàn. Bạn có thể thử lại.' : message}</p>
      {result.failed && <button className="secondary-button" onClick={result.retry}>Thử lại</button>}
    </div>
  );
}

function MaintenanceSection({ calendar, onCalendarChange, onTopic, memberSession }) {
  const today = vietnamToday();
  const month = calendar.month || today.slice(0, 7);
  const result = useForum(memberReadUrl('events', { month }), 16000, memberSession);
  return <MaintenanceCalendar today={today} month={month} selected={calendar.day} onChange={onCalendarChange}
    onTopic={onTopic} result={result} />;
}

export function ForumFeed({ categoryKey, subcategory, page, onPage, onTopic, onSubcategory, headingLabel, top, onSort,
  memberSession, sessionStatus, calendar, onCalendarChange }) {
  const heading = useRef(null);
  const privateCategory = !memberSession && sessionStatus === 'verified' && categoryKey && !['notifications', 'review'].includes(categoryKey)
    && !subcategory ? memberReadUrl('category', { category: categoryKey, page }) : undefined;
  const result = useForum(memberSession ? memberReadUrl('category', { category: categoryKey, page })
    : forumFeedUrl(page, categoryKey, subcategory, top), memberSession || privateCategory ? 16000 : 7500, memberSession, privateCategory);
  const topics = result.data?.topics;
  const hasNext = result.data?.has_next === true;
  const configured = result.data?.configured !== false;
  const emptyMessage = !configured ? 'Ban Quản trị chưa cập nhật nội dung cho mục này.'
    : result.unavailable ? 'Danh sách chủ đề hiện chưa có sẵn.'
    : page > 1 ? 'Trang này không có chủ đề.' : 'Chưa có chủ đề mới.';

  function changePage(next) {
    heading.current.focus({ preventScroll: true });
    onPage(next);
  }

  return (
    <>
      {categoryKey === 'maintenance' && result.data && configured && (
        <MaintenanceSection calendar={calendar} onCalendarChange={onCalendarChange} onTopic={onTopic} memberSession={memberSession} />
      )}
      <section className="surface forum-feed" aria-labelledby="forum-feed-title">
        {onSubcategory && result.data?.subcategories?.length > 0 && (
          <nav className="category-grid forum-subcategories" aria-label="Chuyên mục con">
            {result.data.subcategories.map(({ id, name }) => (
              <button type="button" className="category-card tone-amethyst" key={id} onClick={() => onSubcategory(id)}>
                <span className="category-icon"><Icon name="message" /></span><span>{name}</span>
              </button>
            ))}
          </nav>
        )}
        <h2 id="forum-feed-title" ref={heading} tabIndex={-1}>
          {headingLabel ?? (result.data?.hot ? 'Chủ đề nổi bật' : categoryKey ? 'Tất cả chủ đề' : 'Chủ đề mới nhất')}
          {result.data?.category_name && <> · {result.data.category_name}</>}
        </h2>
        {result.data?.subcategories?.length > 0 && (
          <div className="forum-sort" role="group" aria-label="Sắp xếp chủ đề">
            <button type="button" aria-pressed={!top} onClick={() => onSort(false)}>Mới nhất</button>
            <button type="button" aria-pressed={top} onClick={() => onSort(true)}>Nổi bật tuần này</button>
          </div>
        )}
        {topics?.length ? (
          <ul className="forum-list">
            {topics.map((topic) => (
              <li key={topic.id}>
                <button onClick={() => onTopic(topic.id)}>
                  <span className="forum-list-icon"><Icon name="message" /></span>
                  <span className="forum-list-copy">
                    <strong>{topic.title}</strong>
                    <small>{topic.replies} phản hồi</small>
                  </span>
                  <Icon name="chevron" />
                </button>
              </li>
            ))}
          </ul>
        ) : (
          <ForumStatus result={result} message={emptyMessage} />
        )}
        {(page > 1 || hasNext) && (
          <nav className="forum-pagination" aria-label="Phân trang chủ đề">
            <button type="button" className="secondary-button" disabled={page <= 1} onClick={() => changePage(page - 1)}>
              Trang trước
            </button>
            <span role="status">Trang {page}</span>
            <button type="button" className="secondary-button" disabled={!hasNext} onClick={() => changePage(page + 1)}>
              Trang sau
            </button>
          </nav>
        )}
      </section>
    </>
  );
}

export function ForumTopic({ selector, fallbackId, onEnrollmentChanged, member, memberSession, sessionStatus, reviewPreview }) {
  const directId = /^[1-9]\d{0,18}$/.test(selector) ? selector : fallbackId;
  const residentUrl = directId && memberReadUrl('topic', { topic_id: directId });
  const result = useForum(memberSession ? residentUrl : forumTopicUrl(selector, fallbackId, reviewPreview), 16000, memberSession,
    !reviewPreview && !memberSession && sessionStatus === 'verified' ? residentUrl : undefined);
  const topic = result.data?.topic;
  const [replies, setReplies] = useState(null);
  useEffect(() => setReplies(null), [topic]);

  return (
    <article className="surface forum-topic">
      {topic ? (
        <>
          <h2>{topic.title}</h2>
          {(topic.author || replies !== null) && (
            <p className="forum-meta">{[topic.author, replies !== null && replies + ' phản hồi'].filter(Boolean).join(' · ')}</p>
          )}
          {topic.html
            ? <ForumHtml className="forum-html" html={topic.html} />
            : topic.body
              ? <p className="forum-copy">{topic.body}</p>
              : <p>Bài viết này chưa có nội dung văn bản.</p>}
          {!reviewPreview && <ForumDiscussion key={topic.id} topicId={topic.id} topicAuthor={topic.author} topicAuthorUsername={topic.author_username}
            onEnrollmentChanged={onEnrollmentChanged} onReplyCount={setReplies}
            member={member} memberOnly={result.memberOnly} onAccessLost={result.retry} />}
        </>
      ) : (
        <ForumStatus result={result} message="Bài viết này chưa có bản đọc trong Mini App." />
      )}
    </article>
  );
}
