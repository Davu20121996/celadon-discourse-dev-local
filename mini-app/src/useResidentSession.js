import { useCallback, useEffect, useRef, useState } from 'react';

import { isZaloWebView, syncForumProfile, verifyMiniAppSession } from './miniapp-api';

export function useResidentSession() {
  const inZalo = isZaloWebView();
  const [session, setSession] = useState(() => ({ status: inZalo ? 'loading' : 'preview' }));
  const [attempt, setAttempt] = useState(0);
  const [profileAction, setProfileAction] = useState({});
  const profileRequest = useRef(null);
  const phoneRequested = useRef(false);

  const cancelProfileSync = useCallback(() => {
    const pending = profileRequest.current;
    profileRequest.current = null;
    pending?.abort();
    if (pending) setProfileAction({});
  }, []);

  useEffect(() => {
    if (!inZalo) return;

    const controller = new AbortController();
    const { signal } = controller;
    const timeout = setTimeout(() => {
      controller.abort();
      setSession(current => current.status === 'loading' ? { status: 'failed' } : current);
    }, 15000);

    async function loadSession() {
      try {
        const profile = await verifyMiniAppSession(signal);
        if (!signal.aborted) setSession(current => ({
          ...current,
          status: 'verified',
          forumProfileAvailable: current.forumProfileAvailable ?? profile.forumProfileAvailable,
          member: current.member ? { ...profile.member, ...current.member } : profile.member,
        }));
      } catch {
        if (! signal.aborted) setSession(current => current.status === 'loading' ? { status: 'failed' } : current);
      } finally {
        clearTimeout(timeout);
      }
    }

    loadSession();
    return () => {
      clearTimeout(timeout);
      controller.abort();
    };
  }, [inZalo, attempt]);

  async function syncProfile(mode) {
    if (!inZalo || profileRequest.current) return;
    if (mode === 'phone' || mode === 'initial') phoneRequested.current = true;
    const controller = new AbortController();
    const { signal } = controller;
    profileRequest.current = controller;
    setProfileAction({ saving: true });
    const timeout = window.setTimeout(() => {
      if (profileRequest.current !== controller) return;
      profileRequest.current = null;
      controller.abort();
      setProfileAction({ error: 'Đồng bộ hồ sơ mất nhiều thời gian. Vui lòng thử lại.' });
    }, 60000);

    try {
      const result = await syncForumProfile(mode, signal);
      if (result && !signal.aborted) {
        const { member, phoneNotice, profileNotice, forumError } = result;
        if (member) {
          const savedForumProfile = typeof member.forum_profile_synced === 'boolean';
          setSession(current => ({
            status: 'verified',
            forumProfileAvailable: savedForumProfile ? true : current.forumProfileAvailable,
            forumError: savedForumProfile ? forumError : current.forumError,
            member: { ...current.member, ...member },
          }));
        }
        setProfileAction({ phoneNotice, error: profileNotice });
      }
    } catch (error) {
      if (!signal.aborted) setProfileAction({ error: error.message });
    } finally {
      window.clearTimeout(timeout);
      if (profileRequest.current === controller) profileRequest.current = null;
    }
  }

  function syncProfileOnOpen() {
    if (session.forumProfileAvailable !== false && (!session.member?.display_name || !session.member?.avatar)) {
      syncProfile(session.member?.phone_verified ? 'profile' : 'initial');
    } else if (!session.member?.phone_verified && !phoneRequested.current) {
      syncProfile('phone');
    }
  }

  return {
    ...session,
    ...profileAction,
    syncProfile,
    syncProfileOnOpen,
    cancelProfileSync,
    retry: () => {
      setSession({ status: 'loading' });
      setAttempt(value => value + 1);
    },
  };
}
