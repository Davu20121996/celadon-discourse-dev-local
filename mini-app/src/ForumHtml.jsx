import { useLayoutEffect, useRef } from 'react';
import { embedDocuments, embedDocumentsInline } from '../../backend/resources/js/document-embeds.mjs';
import { documentInlineApiUrl, miniAppContentUrl } from './community';
import { isZaloWebView } from './miniapp-api';

const backend = miniAppContentUrl ? new URL(miniAppContentUrl).origin : null;

/**
 * Render nội dung HTML từ Discourse post.
 *
 * - Trên Zalo Mini App: tài liệu nhúng được fetch qua API JSON và render inline,
 *   vì <iframe> bị Zalo WebView chặn hoàn toàn.
 * - Trên web / trình duyệt khác: dùng <iframe sandbox> như cũ.
 */
export function ForumHtml({ html, className }) {
  const ref = useRef(null);
  useLayoutEffect(() => {
    // Only use HTML sanitized by PublicForumContent. The post cannot supply iframe attributes.
    const content = document.createElement('template');
    content.innerHTML = html;

    if (isZaloWebView()) {
      // Render inline — không dùng iframe
      ref.current.replaceChildren(content.content);
      embedDocumentsInline(ref.current, backend, documentInlineApiUrl);
    } else {
      embedDocuments(content.content, backend);
      ref.current.replaceChildren(content.content);
    }
  }, [html]);

  return <div className={className} ref={ref} />;
}
