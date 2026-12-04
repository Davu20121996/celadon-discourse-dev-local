import { useEffect, useRef, useState } from 'react';

import { forumFeedUrl, forumTopicUrl } from './community';
import { Icon } from './icons';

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

function ForumStatus({ result, message, onOpen, openLabel }) {
  if (result.loading) return <p className="forum-status" role="status">Đang tải bài viết…</p>;

  return (
    <div className="forum-status">
      <p role="status">{result.failed ? 'Chưa tải được diễn đàn. Bạn có thể thử lại.' : message}</p>
      <div className="forum-actions">
        {result.failed && <button className="secondary-button" onClick={result.retry}>Thử lại</button>}
        <button className="secondary-button" onClick={onOpen}>{openLabel}</button>
      </div>
    </div>
  );
}

export function ForumFeed({ categoryKey, page, onPage, onTopic, onCompose, onOpen }) {
  const heading = useRef(null);
  const result = useForum(forumFeedUrl(page, categoryKey));
  const topics = result.data?.topics;
  const hasNext = result.data?.has_next === true;
  const configured = result.data?.configured !== false;
  const openLabel = categoryKey && configured ? 'Mở chuyên mục' : 'Mở diễn đàn';
  const emptyMessage = !configured ? 'Chuyên mục này chưa được gắn link Discourse.'
    : result.unavailable ? 'Danh sách chủ đề có thể xem trên diễn đàn.'
    : page > 1 ? 'Trang này không có chủ đề.' : 'Chưa có chủ đề mới.';

  function changePage(next) {
    heading.current.focus({ preventScroll: true });
    onPage(next);
  }

  return (
    <section className="surface forum-feed" aria-labelledby="forum-feed-title">
      <div className="forum-feed-header">
        <h2 id="forum-feed-title" ref={heading} tabIndex={-1}>{categoryKey ? 'Tất cả chủ đề' : 'Chủ đề mới nhất'}</h2>
        {onCompose ? <button className="secondary-button" onClick={onCompose}><Icon name="edit" />Đăng bài</button>
          : topics?.length > 0 && <button className="secondary-button" onClick={onOpen}>{openLabel}</button>}
      </div>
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
        <ForumStatus result={result} onOpen={onOpen} openLabel={openLabel} message={emptyMessage} />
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

export function ForumTopic({ selector, fallbackId, onOpen }) {
  const result = useForum(forumTopicUrl(selector, fallbackId));
  const topic = result.data?.topic;

  return (
    <article className="surface forum-topic">
      {topic ? (
        <>
          <h2>{topic.title}</h2>
          <p className="forum-meta">{[topic.author, topic.replies + ' phản hồi'].filter(Boolean).join(' · ')}</p>
          {topic.body ? <p className="forum-copy">{topic.body}</p> : <p>Mở diễn đàn để xem nội dung và tệp đính kèm.</p>}
          <button className="primary-button" onClick={onOpen}>
            <Icon name="chat" />Thảo luận trên diễn đàn
          </button>
        </>
      ) : (
        <ForumStatus result={result} onOpen={onOpen} openLabel="Mở trên diễn đàn"
          message="Bài viết này chưa có bản đọc trong Mini App." />
      )}
    </article>
  );
}
