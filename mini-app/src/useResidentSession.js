import { useCallback, useEffect, useRef, useState } from 'react';

import { isForumEnrollmentPending, isZaloWebView, syncForumProfile, verifyMiniAppSession } from './miniapp-api';

export function useResidentSession() {
  const inZalo = isZaloWebView();
  const [session, setSession] = useState(() => ({ status: inZalo ? 'loading' : 'preview' }));
  const [attempt, setAttempt] = useState(0);
  const [profileAction, setProfileAction] = useState({});
  const [showSyncNotice, setShowSyncNotice] = useState(false);
  const profileRequest = useRef(null);
  const waitingForAccount = isForumEnrollmentPending(session.forumEnrollment);
  const accountReady = session.forumEnrollment?.status === 'ready';

  useEffect(() => {
    if (!showSyncNotice) return;
    const timer = setTimeout(() => setShowSyncNotice(false), 5000);
    return () => clearTimeout(timer);
  }, [showSyncNotice]);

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
        const profile = await verifyMiniAppSession(signal, { reconcileAuthentik: true });
        if (!signal.aborted && profile.showForumSyncNotice) setShowSyncNotice(true);
        if (!signal.aborted) setSession(current => ({
          ...current,
          status: 'verified',
          forumProfileAvailable: current.forumProfileAvailable ?? profile.forumProfileAvailable,
          reviewCategoryEnabled: profile.reviewCategoryEnabled,
          forumEnrollment: current.forumEnrollment ?? profile.forumEnrollment,
          member: current.member ? { ...profile.member, ...current.member } : profile.member,
        }));
      } catch {
        if (!signal.aborted) setSession(current => current.status === 'loading' ? { status: 'failed' } : current);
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

  useEffect(() => {
    if (!inZalo || (!waitingForAccount && !accountReady)) return;
    let stopped = false;
    let controller;
    let timer;

    async function refresh() {
      controller = new AbortController();
      const timeout = setTimeout(() => controller.abort(), 12000);
      let done = !waitingForAccount;
      try {
        const profile = await verifyMiniAppSession(controller.signal);
        if (stopped) return;
        if (profile.showForumSyncNotice) setShowSyncNotice(true);
        done = !isForumEnrollmentPending(profile.forumEnrollment);
        setSession(current => ({
          ...current,
          ...profile,
          forumError: profile.forumEnrollment?.status === 'failed' ? profile.forumEnrollment.message : undefined,
        }));
      } catch {
        // The job stays queued on the server while the Mini App reconnects.
      } finally {
        clearTimeout(timeout);
        if (!stopped && !done) timer = setTimeout(refresh, 8000);
      }
    }

    timer = setTimeout(refresh, 2500);
    return () => {
      stopped = true;
      clearTimeout(timer);
      controller?.abort();
    };
  }, [inZalo, waitingForAccount, accountReady]);

  async function syncProfile({ sharePhone }) {
    if (!inZalo || session.status !== 'verified' || profileRequest.current) return;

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
      const result = await syncForumProfile(signal, { sharePhone });

      if (result && !signal.aborted) {
        const { member, phoneNotice, profileNotice, forumError, forumEnrollment } = result;
        if (member) {
          setSession(current => ({
            ...current,
            forumError,
            forumEnrollment: forumEnrollment ?? current.forumEnrollment,
            member: { ...current.member, ...member },
          }));
        }
        setProfileAction({ phoneNotice, error: profileNotice });
      }
    } catch {
      if (!signal.aborted) setProfileAction({ error: 'Chưa mở được yêu cầu chia sẻ hồ sơ Zalo.' });
    } finally {
      window.clearTimeout(timeout);
      if (profileRequest.current === controller) profileRequest.current = null;
    }
  }

  const updateForumEnrollment = useCallback((member, enrollment) => {
    setSession(current => ({
      ...current,
      forumEnrollment: enrollment ?? current.forumEnrollment,
      member: member ? { ...current.member, ...member } : enrollment?.status === 'ready'
        ? { ...current.member, forum_profile_synced: true } : current.member,
      forumError: undefined,
    }));
  }, []);

  return {
    ...session,
    ...profileAction,
    showSyncNotice,
    syncProfile,
    updateForumEnrollment,
    cancelProfileSync,
    retry: () => {
      setSession({ status: 'loading' });
      setAttempt(value => value + 1);
    },
  };
}
