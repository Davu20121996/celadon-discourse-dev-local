import { useCallback, useEffect, useRef, useState } from 'react';

import { isForumEnrollmentPending, isZaloWebView, shareZaloPhone, syncForumProfile, syncFullProfile, verifyMiniAppSession } from './miniapp-api';

export function useResidentSession(profileVisible) {
  const inZalo = isZaloWebView();
  const [session, setSession] = useState(() => ({ status: inZalo ? 'loading' : 'preview' }));
  const [attempt, setAttempt] = useState(0);
  const [profileAction, setProfileAction] = useState({});
  const profileRequest = useRef(null);
  const waitingForAccount = isForumEnrollmentPending(session.forumEnrollment);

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
          forumApiMode: profile.forumApiMode,
          forumEmailRequired: current.forumEmailRequired ?? profile.forumEmailRequired,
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
    if (!profileVisible || !waitingForAccount) return;
    let stopped = false;
    let controller;
    let timer;

    async function refresh() {
      controller = new AbortController();
      const timeout = setTimeout(() => controller.abort(), 12000);
      let done = false;
      try {
        const profile = await verifyMiniAppSession(controller.signal);
        if (stopped) return;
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
  }, [profileVisible, waitingForAccount]);

  async function syncProfile(mode) {
    if (!inZalo || session.status !== 'verified' || profileRequest.current) return;

    // mode: 'full' = chia sẻ tên+ảnh+số điện thoại cùng lúc (1 button)
    // mode: 'profile' = chỉ chia sẻ tên+ảnh
    // mode: 'phone'   = chỉ chia sẻ số điện thoại (đã sync profile rồi)
    const sharingPhone = mode === 'phone';
    const sharingFull = mode === 'full';

    const controller = new AbortController();
    const { signal } = controller;
    profileRequest.current = controller;
    setProfileAction({ saving: mode });

    const timeout = window.setTimeout(() => {
      if (profileRequest.current !== controller) return;
      profileRequest.current = null;
      controller.abort();
      setProfileAction(sharingPhone
        ? { phoneNotice: 'Xác minh số điện thoại mất nhiều thời gian. Vui lòng thử lại.' }
        : { error: 'Đồng bộ hồ sơ mất nhiều thời gian. Vui lòng thử lại.' });
    }, 60000);

    try {
      let result;
      if (sharingPhone) {
        result = await shareZaloPhone(signal);
      } else if (sharingFull) {
        result = await syncFullProfile(signal);
      } else {
        result = await syncForumProfile(signal);
      }

      if (result && !signal.aborted) {
        const { member, phoneNotice, profileNotice, forumError, forumEnrollment } = result;
        if (member) {
          setSession(current => ({
            ...current,
            forumError: sharingPhone ? current.forumError : forumError,
            forumEnrollment: sharingPhone ? current.forumEnrollment : forumEnrollment,
            member: { ...current.member, ...member },
          }));
        }
        setProfileAction({ phoneNotice, error: profileNotice });
      }
    } catch {
      if (!signal.aborted) setProfileAction(sharingPhone
        ? { phoneNotice: 'Chưa mở được yêu cầu chia sẻ số điện thoại.' }
        : { error: 'Chưa mở được yêu cầu chia sẻ hồ sơ Zalo.' });
    } finally {
      window.clearTimeout(timeout);
      if (profileRequest.current === controller) profileRequest.current = null;
    }
  }

  const updateForumEnrollment = useCallback((member, enrollment) => {
    setSession(current => ({
      ...current,
      forumEmailRequired: false,
      forumEnrollment: enrollment ?? current.forumEnrollment,
      member: member ? { ...current.member, ...member } : enrollment?.status === 'ready'
        ? { ...current.member, forum_profile_synced: true } : current.member,
      forumError: undefined,
    }));
  }, []);

  return {
    ...session,
    ...profileAction,
    syncProfile,
    updateForumEnrollment,
    cancelProfileSync,
    retry: () => {
      setSession({ status: 'loading' });
      setAttempt(value => value + 1);
    },
  };
}
