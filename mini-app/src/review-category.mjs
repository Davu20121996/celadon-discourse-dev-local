// This only controls discoverability. Discourse enforces access to the topics.
export function shouldShowReviewCategory({ serverEnabled }) {
  return serverEnabled === true;
}
