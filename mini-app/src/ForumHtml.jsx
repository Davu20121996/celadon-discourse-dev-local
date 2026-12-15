import { useLayoutEffect, useRef } from 'react';
import { miniAppContentUrl } from './community';
import { bindDocumentWebviews } from './document-webview.mjs';
import reportObserver from '../../backend/resources/js/document-size.js?raw';

const backend = miniAppContentUrl ? new URL(miniAppContentUrl).origin : null;

export function ForumHtml({ html, className }) {
  const ref = useRef(null);

  useLayoutEffect(() => {
    const content = document.createElement('template');
    content.innerHTML = html;

    const cleanup = bindDocumentWebviews(content.content, backend, reportObserver);
    ref.current.replaceChildren(content.content);
    return cleanup;
  }, [html]);

  return <div className={className} ref={ref} />;
}
