import { useLayoutEffect, useRef } from 'react';
import { embedDocuments } from '../../backend/resources/js/document-embeds.mjs';
import { miniAppContentUrl } from './community';

const backend = miniAppContentUrl ? new URL(miniAppContentUrl).origin : null;

export function ForumHtml({ html, className }) {
  const ref = useRef(null);
  useLayoutEffect(() => {
    // Only use HTML sanitized by PublicForumContent. The post cannot supply iframe attributes.
    const content = document.createElement('template');
    content.innerHTML = html;
    embedDocuments(content.content, backend);
    ref.current.replaceChildren(content.content);
  }, [html]);

  return <div className={className} ref={ref} />;
}
