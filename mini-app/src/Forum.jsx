import { useEffect, useRef, useState } from 'react';

import { defaultForumUrl, forumFeedUrl, forumLinkUrl, forumTopicUrl } from './community';
import { Icon } from './icons';
import { discourseUrl, isZaloWebView, openDiscourse } from './miniapp-api';
import { Sheet } from './Sheet';

const forumWebViewEnabled = import.meta.env.VITE_ENABLE_FORUM_WEBVIEW !== 'false';

/**
 * Hook lấy URL diễn đàn hiện tại (homepage hoặc topic cụ thể).
 * Dùng để Profile có thể tự mở diễn đàn sau khi đồng bộ xong.
 */
export function useForumUrl(topicId) {
  const result = useForum(forumWebViewEnabled ? forumLinkUrl : null);
  const homepage = discourseUrl(result.data?.url) ?? discourseUrl(defaultForumUrl);
  return homepage && (topicId ? new URL(`/t/${topicId}`, homepage).href : homepage.href) || null;
}

/**
 * Nút "Mở diễn đàn".
 *
 * Trong Zalo: gọi thẳng openDiscourse(shareProfile=true) — không hiện sheet, không hỏi xác nhận.
 * Ngoài Zalo: hiện Sheet xác nhận trước khi mở URL bên ngoài.
 */
function OpenForumButton({ url, autoOpen = false }) {
  const request = useRef(null);
  const inZalo = isZaloWebView();
  const [opening, setOpening] = useState(false);
  const [error, setError] = useState('');
  const [sheetVisible, setSheetVisible] = useState(false);

  // autoOpen: sau khi đồng bộ profile xong, tự mở diễn đàn ngay
  useEffect(() => {
    if (autoOpen && inZalo && !opening) {
      openForum();
    }
    // Chỉ chạy khi autoOpen chuyển thành true
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [autoOpen]);

  useEffect(() => () => {
    const pending = request.current;
    request.current = null;
    pending?.abort();
  }, []);

  async function openForum() {
    if (request.current) return;
    setSheetVisible(false);
    const controller = new AbortController();
    request.current = controller;
    setOpening(true);
    setError('');

    const timeout = setTimeout(() => {
      if (request.current !== controller) return;
      request.current = null;
      controller.abort();
      setOpening(false);
      setError('Chưa mở được diễn đàn. Vui lòng thử lại.');
    }, 30000);

    try {
      // Luôn truyền shareProfile=true khi trong Zalo:
      // - Backend không hỏi consent nữa
      // - Tài khoản Discourse được tạo tự động nếu chưa có
      // - Webview mở thẳng vào đúng URL đích
      await openDiscourse(url, controller.signal, true);
    } catch (err) {
      if (request.current === controller) {
        setError(err.message);
      }
    } finally {
      clearTimeout(timeout);
      if (request.current === controller) {
        request.current = null;
        setOpening(false);
      }
    }
  }

  function handleClick() {
    setError('');
    if (inZalo) {
      // Trong Zalo: tự đăng nhập, không hiện sheet hỏi xác nhận
      openForum();
    } else {
      // Ngoài Zalo (trình duyệt): hiện sheet xác nhận mở URL ngoài
      setSheetVisible(true);
    }
  }

  return (
    <>
      <button
        type="button"
        className="secondary-button"
        disabled={opening}
        onClick={handleClick}
      >
        <Icon name="link" />
        {opening ? 'Đang mở diễn đàn…' : 'Mở diễn đàn'}
      </button>

      {/* Sheet chỉ hiện ngoài Zalo để xác nhận mở URL ngoài */}
      <Sheet
        visible={sheetVisible}
        onClose={() => setSheetVisible(false)}
        title="Mở diễn đàn?"
      >
        <p>Bạn sắp mở trang <strong>{url}</strong>.</p>
        <div className="sheet-actions">
          <button
            type="button"
            className="secondary-button"
            onClick={() => setSheetVisible(false)}
          >
            Ở lại
          </button>
          <button
            type="button"
            className="primary-action"
            onClick={openForum}
          >
            Mở diễn đàn
          </button>
        </div>
      </Sheet>

      {error && <p role="alert">{error}</p>}
    </>
  );
}

export function ForumEntry({ topicId, autoOpen = false }) {
  const result = useForum(forumWebViewEnabled ? forumLinkUrl : null);
  if (!forumWebViewEnabled) return null;
  const homepage = discourseUrl(result.data?.url) ?? discourseUrl(defaultForumUrl);
  const url = homepage && (topicId ? new URL(`/t/${topicId}`, homepage).href : homepage.href);
  return url
    ? <OpenForumButton key={url} url={url} autoOpen={autoOpen} />
    : <p role="status">Ban Quản trị chưa cấu hình liên kết diễn đàn.</p>;
}

function useForum(url) {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState({});

  useEffect(() => {
    if (!url) return undefined;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 7500);
    let active = true;

    async function load() {
      try {
        const response = await fetch(url, {
          headers: { Accept: 'application/json' },
          credentials: 'omit',
          signal: controller.signal,
        });
        if (response.status === 404 || response.status === 403) {
          if (active) setResult({ url, attempt, unavailable: true });
          return;
        }
        if (!response.ok) throw new Error('Forum unavailable');
        const data = await response.json();
        if (active) setResult({ url, attempt, data });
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
  }, [url, attempt]);

  return {
    ...(!url ? { failed: true } : result.url === url && result.attempt === attempt ? result : { loading: true }),
    retry: () => setAttempt((value) => value + 1),
  };
}

function ForumStatus({ result, message }) {
  if (result.loading) return <p className="forum-status" role="status">Đang tải bài viết…</p>;

  return (
    <div className="forum-status">
      <p role="status">{result.failed ? 'Chưa tải được diễn đàn. Bạn có thể thử lại.' : message}</p>
      {result.failed && <button className="secondary-button" onClick={result.retry}>Thử lại</button>}
    </div>
  );
}

export function ForumFeed({ categoryKey, page, onPage, onTopic, headingLabel }) {
  const heading = useRef(null);
  const result = useForum(forumFeedUrl(page, categoryKey));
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
    <section className="surface forum-feed" aria-labelledby="forum-feed-title">
      <h2 id="forum-feed-title" ref={heading} tabIndex={-1}>
        {headingLabel ?? (categoryKey ? 'Tất cả chủ đề' : 'Chủ đề mới nhất')}
      </h2>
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
  );
}

export function ForumTopic({ selector, fallbackId }) {
  const result = useForum(forumTopicUrl(selector, fallbackId));
  const topic = result.data?.topic;
  const topicUrl = discourseUrl(topic?.url);
  const topicId = /^[1-9]\d{0,18}$/.test(selector) ? selector : undefined;

  return (
    <article className="surface forum-topic">
      {topic ? (
        <>
          <h2>{topic.title}</h2>
          <p className="forum-meta">{[topic.author, topic.replies + ' phản hồi'].filter(Boolean).join(' · ')}</p>
          {topic.body ? <p className="forum-copy">{topic.body}</p> : <p>Bài viết này chưa có nội dung văn bản.</p>}
        </>
      ) : (
        <ForumStatus result={result} message="Bài viết này chưa có bản đọc trong Mini App." />
      )}
      {forumWebViewEnabled && (topicUrl
        ? <OpenForumButton key={topicUrl.href} url={topicUrl.href} />
        : <ForumEntry topicId={topicId} />)}
    </article>
  );
}
