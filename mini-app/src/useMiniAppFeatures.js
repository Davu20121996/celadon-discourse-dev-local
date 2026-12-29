import { useEffect, useState } from 'react';
import { miniAppFeaturesUrl } from './community';

export function useMiniAppFeatures() {
  const [reviewCategoryEnabled, setReviewCategoryEnabled] = useState(false);
  useEffect(() => {
    if (!miniAppFeaturesUrl) return;
    let pending, stopped = false;
    async function refresh() {
      pending?.abort();
      const controller = new AbortController();
      pending = controller;
      const timeout = setTimeout(() => controller.abort(), 8000);
      try {
        const response = await fetch(miniAppFeaturesUrl, {
          signal: controller.signal, cache: 'no-store', credentials: 'omit',
          headers: { Accept: 'application/json' }, redirect: 'error',
        });
        const data = response.ok ? await response.json() : null;
        if (!stopped && pending === controller) setReviewCategoryEnabled(data?.review_category_enabled === true);
      } catch {
        if (!stopped && pending === controller) setReviewCategoryEnabled(false);
      } finally {
        clearTimeout(timeout);
      }
    }
    function onResume() {
      if (document.visibilityState === 'visible') refresh();
    }
    refresh();
    document.addEventListener('visibilitychange', onResume);
    window.addEventListener('focus', onResume);
    const timer = setInterval(onResume, 60000);
    return () => {
      stopped = true;
      pending?.abort();
      clearInterval(timer);
      document.removeEventListener('visibilitychange', onResume);
      window.removeEventListener('focus', onResume);
    };
  }, []);
  return { reviewCategoryEnabled };
}
