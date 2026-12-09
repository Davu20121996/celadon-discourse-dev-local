import { useCallback, useEffect, useRef, useState } from 'react';

import { isZaloWebView, shareZaloPhone, syncForumProfile, verifyMiniAppSession } from './miniapp-api';

export function useResidentSession() {
  const inZalo = isZaloWebView();
  const [session, setSession] = useState(() => ({ status: inZalo ? 'loading' : 'preview' }));
  const [attempt, setAttempt] = useState(0);
  const [profileAction, setProfileAction] = useState({});
  const profileRequest = useRef(null);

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

  async function syncProfile(mode) {
    if (!inZalo || session.status !== 'verified' || profileRequest.current) return;
    const sharingPhone = mode === 'phone';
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
      const result = await (sharingPhone ? shareZaloPhone(signal) : syncForumProfile(signal));
      if (result && !signal.aborted) {
        const { member, phoneNotice, profileNotice, forumError } = result;
        if (member) {
          setSession(current => ({
            ...current,
            forumError: sharingPhone ? current.forumError : forumError,
            member: { ...current.member, ...member },
          }));
        }

        // Sau khi đồng bộ profile thành công (forum_profile_synced = true),
        // bật cờ autoOpenForum để ForumEntry tự mở diễn đàn ngay.
        const justSynced = !sharingPhone && member?.forum_profile_synced === true;
        setProfileAction({
          phoneNotice,
          error: profileNotice,
          autoOpenForum: justSynced,
        });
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

  return {
    ...session,
    ...profileAction,
    syncProfile,
    cancelProfileSync,
    retry: () => {
      setSession({ status: 'loading' });
      setAttempt(value => value + 1);
    },
  };
}
