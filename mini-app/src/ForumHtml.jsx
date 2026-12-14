import { useLayoutEffect, useRef } from 'react';
import { embedDocuments, embedDocumentsInline } from '../../backend/resources/js/document-embeds.mjs';
import { documentInlineApiUrl, miniAppContentUrl } from './community';
import { isZaloWebView } from './miniapp-api';

const backend = miniAppContentUrl ? new URL(miniAppContentUrl).origin : null;

/**
 * Render nội dung HTML từ Discourse post.
 *
 * - Trên Zalo Mini App: tài liệu nhúng fetch qua API JSON → render inline
 *   (iframe bị Zalo WebView chặn).
 * - Trên web: dùng <iframe sandbox> như cũ.
 *
 * Nội dung thường (không có link tài liệu) hiển thị giống nhau trên cả hai.
 */
export function ForumHtml({ html, className }) {
  const ref = useRef(null);

  useLayoutEffect(() => {
    const content = document.createElement('template');
    content.innerHTML = html;

    if (isZaloWebView()) {
      // Đưa nội dung vào DOM trước (giữ nguyên mọi thứ, kể cả bài không có tài liệu),
      // rồi xử lý link tài liệu async — thay placeholder khi fetch xong.
      ref.current.replaceChildren(content.content);
      embedDocumentsInline(ref.current, backend, documentInlineApiUrl);
    } else {
      // Web: xử lý link tài liệu thành iframe trước, rồi đưa vào DOM.
      embedDocuments(content.content, backend);
      ref.current.replaceChildren(content.content);
    }
  }, [html]);

  return <div className={className} ref={ref} />;
}
