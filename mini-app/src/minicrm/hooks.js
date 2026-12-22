import { useCallback, useEffect, useRef, useState } from 'react';
import { miniCrmRequest } from '../miniapp-api';

// Data is only held in memory. Refresh on returning to Zalo (the active account
// or membership may have changed while the Mini App was in the background).
export function useCrmResource(path, enabled = true) {
  const [version, setVersion] = useState(0);
  const [state, setState] = useState({ path: null, loading: true });
  const reload = useCallback(() => setVersion(v => v + 1), []);
  useEffect(() => {
    if (!enabled || !path) return;
    let controller;
    let timeout;
    const load = () => {
      clearTimeout(timeout);
      controller?.abort();
      if (document.visibilityState === 'hidden') {
        setState({ path, loading: true });
        return;
      }
      controller = new AbortController();
      const signal = controller.signal;
      setState({ path, loading: true });
      timeout = setTimeout(() => {
        controller.abort();
        setState({ path, error: 'Máy chủ phản hồi quá lâu. Vui lòng thử lại.' });
      }, 15000);
      miniCrmRequest(path, { signal }).then(payload => {
        if (!signal.aborted) setState({ path, payload });
      }).catch(error => {
        if (!signal.aborted) setState({ path, error: error.message });
      }).finally(() => { if (!signal.aborted) clearTimeout(timeout); });
    };
    load();
    document.addEventListener('visibilitychange', load);
    return () => {
      controller?.abort();
      clearTimeout(timeout);
      document.removeEventListener('visibilitychange', load);
    };
  }, [path, enabled, version]);
  return { ...(enabled && state.path === path ? state : { loading: true }), reload };
}

export function useCrmAction() {
  const pending = useRef(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  useEffect(() => () => {
    const controller = pending.current;
    pending.current = null;
    controller?.abort();
  }, []);
  const run = async (path, method, body, onSuccess) => {
    if (pending.current) return;
    const controller = new AbortController();
    pending.current = controller;
    setBusy(true); setError('');
    const timeout = setTimeout(() => controller.abort(), 20000);
    try {
      const result = await miniCrmRequest(path, { method, body, signal: controller.signal });
      if (!controller.signal.aborted) onSuccess?.(result.data);
    } catch (e) {
      if (!controller.signal.aborted) setError(e.message);
    } finally {
      clearTimeout(timeout);
      if (pending.current === controller) {
        pending.current = null;
        if (controller.signal.aborted) setError('Thao tác chưa rõ kết quả. Hãy làm mới trước khi thử lại.');
        setBusy(false);
      }
    }
  };
  return { run, busy, error };
}
