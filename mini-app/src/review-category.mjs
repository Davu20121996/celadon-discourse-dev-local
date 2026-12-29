// This only controls discoverability. Discourse enforces access to the topics.
export function shouldShowReviewCategory({ mode, flag, serverEnabled }) {
  return serverEnabled === true || flag === 'true'
    || (flag !== 'false' && ['testing', 'review'].includes(mode));
}
