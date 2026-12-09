import { useEffect, useState } from 'react';

import { isZaloWebView, verifyMiniAppSession } from './miniapp-api';

export function useResidentSession() {
  const inZalo = isZaloWebView();
  const [session, setSession] = useState(() => ({ status: inZalo ? 'loading' : 'preview' }));
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    if (!inZalo) return;

    const controller = new AbortController();
    const { signal } = controller;
    const timeout = setTimeout(() => {
      controller.abort();
      setSession({ status: 'failed' });
    }, 15000);

    async function loadSession() {
      try {
        const profile = await verifyMiniAppSession(signal);
        if (!signal.aborted) setSession({ status: 'verified', ...profile });
      } catch {
        if (!signal.aborted) setSession({ status: 'failed' });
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

  return {
    ...session,
    updateMember: (member) => setSession(current => ({ ...current, member: { ...current.member, ...member } })),
    retry: () => {
      setSession({ status: 'loading' });
      setAttempt(value => value + 1);
    },
  };
}
