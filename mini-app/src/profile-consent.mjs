// Prompt only for a verified new profile. SDK calls that request permission
// remain behind the resident's explicit confirmation in PermissionSheet.
export function shouldPromptProfileConsent(session) {
  return session?.status === 'verified' && session.forumProfileAvailable === true &&
    !session.saving && !session.member?.forum_profile_synced && !session.member?.display_name &&
    !['queued','processing','pending','ready'].includes(session.forumEnrollment?.status);
}
