import { useLayoutEffect, useRef } from 'react';
import { embedDocuments } from '../../backend/resources/js/document-embeds.mjs';
import { miniAppContentUrl } from './community';
import { bindDocumentWebviews } from './document-webview.mjs';
import { isZaloWebView } from './miniapp-api';

const backend = miniAppContentUrl ? new URL(miniAppContentUrl).origin : null;

export function ForumHtml({ html, className }) {
  const ref = useRef(null);

  useLayoutEffect(() => {
    const content = document.createElement('template');
    content.innerHTML = html;

    if (isZaloWebView() && backend?.startsWith('https://')) {
      bindDocumentWebviews(content.content, backend);
    } else {
      embedDocuments(content.content, backend);
    }
    ref.current.replaceChildren(content.content);
  }, [html]);

  return <div className={className} ref={ref} />;
}
