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
        if (!signal.aborted) setSession(current => current.member ? current : { status: 'verified', ...profile });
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
        const { member, phoneNotice, forumError } = result;
        setSession(current => ({
          status: 'verified',
          forumProfileAvailable: mode === 'phone' ? current.forumProfileAvailable : true,
          forumError: mode === 'phone' ? current.forumError : forumError,
          member: { ...current.member, ...member },
        }));
        setProfileAction({ phoneNotice });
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
    } else if (session.member && !session.member.phone_verified && !phoneRequested.current) {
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
