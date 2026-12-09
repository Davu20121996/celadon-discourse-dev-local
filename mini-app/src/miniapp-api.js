import { discourseLaunchUrl, miniAppDiscourseUrl, miniAppSessionUrl } from './community';

export function isZaloWebView() {
  return /zalo/i.test(navigator.userAgent) && /android|iphone|ipad|ipod/i.test(navigator.userAgent);
}

export async function openDiscourseTopic(link, signal) {
  let url;
  try {
    url = new URL(link);
  } catch {
    throw new Error('Liên kết bài viết không hợp lệ.');
  }
  if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash
    || !/^\/t\/[1-9]\d{0,18}$/.test(url.pathname)) {
    throw new Error('Liên kết bài viết không hợp lệ.');
  }

  try {
    if (isZaloWebView()) {
      const { openWebview } = await import('zmp-sdk');
      const handoff = await postZaloAccessToken(miniAppDiscourseUrl, signal, { return_path: url.pathname });
      const launch = new URL(handoff?.launch_url);
      const expected = new URL(discourseLaunchUrl);
      if (launch.origin !== expected.origin || launch.pathname !== expected.pathname || launch.username
        || launch.password || launch.search || !/^#[A-Za-z0-9_-]{43}$/.test(launch.hash)) {
        throw new Error('Invalid Discourse handoff');
      }
      if (!signal.aborted) {
        await openWebview({ url: launch.href, config: { style: 'bottomSheet', leftButton: 'back' } });
      }
    } else if (!signal.aborted) {
      window.location.assign(url.href);
    }
  } catch {
    throw new Error('Chưa mở được bài viết trên diễn đàn. Vui lòng thử lại.');
  }
}

async function postZaloAccessToken(url, signal, data = {}) {
  if (!url) throw new Error('Mini App identity API is unavailable.');

  const { getAccessToken } = await import('zmp-sdk');
  const accessToken = await getAccessToken();
  if (signal.aborted || typeof accessToken !== 'string' || !accessToken) {
    throw new Error('Zalo access token is unavailable.');
  }

  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ ...data, access_token: accessToken }),
    signal,
    credentials: 'omit',
    cache: 'no-store',
    redirect: 'error',
  });
  if (!response.ok) throw new Error('Zalo identity verification failed.');
  return response.json();
}

export async function verifyMiniAppSession(signal) {
  const response = await postZaloAccessToken(miniAppSessionUrl, signal);
  if (response?.verified !== true) {
    throw new Error('Mini App session verification failed.');
  }
}

export async function readZaloProfile() {
  const { getUserInfo } = await import('zmp-sdk');
  const { userInfo } = await getUserInfo({ autoRequestPermission: false, avatarType: 'normal' });
  const displayName = typeof userInfo?.name === 'string' ? userInfo.name.trim() : '';
  if (!displayName) return null;

  const avatar = typeof userInfo.avatar === 'string' && userInfo.avatar.startsWith('https://') ? userInfo.avatar : '';
  return { display_name: displayName, avatar };
}

export async function scanMiniAppQr(signal) {
  if (!isZaloWebView()) {
    throw new Error('Mở Mini App bằng Zalo trên điện thoại để quét mã QR.');
  }

  try {
    const { scanQRCode, events, EventName } = await import('zmp-sdk');
    if (signal.aborted) return '';

    let cancelScan;
    let resumeTimer;
    let paused = false;
    const cancelled = new Promise((resolve) => {
      cancelScan = () => resolve(null);
    });

    function onPause() {
      paused = true;
      window.clearTimeout(resumeTimer);
    }

    function onResume() {
      if (!paused) return;
      paused = false;
      // Give the native bridge time to deliver a successful scan after resuming.
      resumeTimer = window.setTimeout(cancelScan, 650);
    }

    signal.addEventListener('abort', cancelScan, { once: true });
    events.on(EventName.AppPaused, onPause);
    events.on(EventName.AppResumed, onResume);
    try {
      const result = await Promise.race([scanQRCode(), cancelled]);
      return typeof result?.content === 'string' ? result.content.trim() : '';
    } finally {
      events.off(EventName.AppPaused, onPause);
      events.off(EventName.AppResumed, onResume);
      signal.removeEventListener('abort', cancelScan);
      window.clearTimeout(resumeTimer);
    }
  } catch (error) {
    if (signal.aborted || /cancel|hủy|huỷ/i.test(error?.message ?? '')) return '';
    throw new Error('Chưa mở được máy quét QR. Hãy kiểm tra quyền camera của Zalo rồi thử lại.');
  }
}
