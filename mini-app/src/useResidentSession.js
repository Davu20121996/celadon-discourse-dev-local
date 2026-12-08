import { useEffect, useState } from 'react';

import { isZaloWebView, readZaloProfile, verifyMiniAppSession } from './miniapp-api';

export function useResidentSession() {
  const inZalo = isZaloWebView();
  const [session, setSession] = useState(() => ({ status: inZalo ? 'loading' : 'preview' }));
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    if (!inZalo) return;

    const controller = new AbortController();
    const { signal } = controller;
    let verified = false;
    const timeout = setTimeout(() => {
      controller.abort();
      if (!verified) setSession({ status: 'failed' });
    }, 15000);

    async function loadSession() {
      try {
        await verifyMiniAppSession(signal);
        if (signal.aborted) return;

        verified = true;
        setSession({ status: 'verified' });

        const member = await readZaloProfile().catch(() => null);
        if (member && !signal.aborted) setSession({ status: 'verified', member });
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
    retry: () => {
      setSession({ status: 'loading' });
      setAttempt(value => value + 1);
    },
  };
}
