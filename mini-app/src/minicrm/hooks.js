import { useCallback, useEffect, useRef, useState } from 'react';
import { miniCrmRequest } from '../miniapp-api';

// Data is only held in memory. Refresh on returning to Zalo (the active account
// or membership may have changed while the Mini App was in the background).
export function useCrmResource(path, enabled = true, request = miniCrmRequest) {
  const [version, setVersion] = useState(0);
  const [state, setState] = useState({ path: null, loading: true });
  const reload = useCallback(() => setVersion(v => v + 1), []);
  useEffect(() => {
    if (!enabled || !path) return;
    let controller;
    let timeout;
    let lastVisibility = document.visibilityState;
    const load = () => {
      clearTimeout(timeout);
      controller?.abort();
      if (document.visibilityState === 'hidden') {
        setState({ path, loading: true });
        return;
      }
      const current = new AbortController();
      controller = current;
      const signal = current.signal;
      setState({ path, loading: true });
      timeout = setTimeout(() => {
        current.abort();
        setState({ path, error: 'Máy chủ phản hồi quá lâu. Vui lòng thử lại.' });
      }, 15000);
      request(path, { signal }).then(payload => {
        if (!signal.aborted) setState({ path, payload });
      }).catch(error => {
        if (!signal.aborted) setState({ path, error: error?.message || 'Không tải được dữ liệu Mini CRM. Vui lòng thử lại.', errorStatus: error?.status });
      }).finally(() => { if (!signal.aborted) clearTimeout(timeout); });
    };
    const onVisibilityChange = () => {
      // Native WebViews can dispatch duplicate visibility events.
      if (lastVisibility === document.visibilityState) return;
      lastVisibility = document.visibilityState;
      load();
    };
    load();
    document.addEventListener('visibilitychange', onVisibilityChange);
    return () => {
      controller?.abort();
      clearTimeout(timeout);
      document.removeEventListener('visibilitychange', onVisibilityChange);
    };
  }, [path, enabled, version, request]);
  return { ...(enabled && state.path === path ? state : { loading: true }), reload };
}

export function useCrmAction(request = miniCrmRequest, timeoutMs = 20000) {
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
    const timeout = setTimeout(() => controller.abort(), timeoutMs);
    try {
      const result = await request(path, { method, body, signal: controller.signal });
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
  return { run, busy, error, clearError: () => setError('') };
}
