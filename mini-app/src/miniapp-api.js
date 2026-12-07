import { forumLinkUrl, miniAppProfileUrl, miniAppSessionUrl } from './community';

export function isZaloWebView() {
  return /zalo/i.test(navigator.userAgent) && /android|iphone|ipad|ipod/i.test(navigator.userAgent);
}

export async function openDiscourse(signal) {
  if (!forumLinkUrl) throw new Error('Địa chỉ API diễn đàn chưa được cấu hình.');

  let payload;
  try {
    const response = await fetch(forumLinkUrl, {
      headers: { Accept: 'application/json' },
      credentials: 'omit',
      signal,
    });
    if (!response.ok) throw new Error('Forum link unavailable');
    payload = await response.json();
  } catch {
    throw new Error('Chưa tải được liên kết diễn đàn. Vui lòng thử lại.');
  }

  const link = payload?.url;
  if (link === null) throw new Error('Ban Quản trị chưa cấu hình liên kết diễn đàn.');
  const url = typeof link === 'string' ? parseForumUrl(link) : null;
  if (url?.protocol !== 'https:' || url.username || url.password) {
    throw new Error('Liên kết diễn đàn không hợp lệ.');
  }

  try {
    if (isZaloWebView()) {
      const { openWebview } = await import('zmp-sdk');
      if (!signal.aborted) {
        await openWebview({ url: url.href, config: { style: 'bottomSheet', leftButton: 'back' } });
      }
    } else if (!signal.aborted) {
      window.location.assign(url.href);
    }
  } catch {
    throw new Error('Chưa mở được diễn đàn. Vui lòng thử lại.');
  }
}

function parseForumUrl(link) {
  try {
    return new URL(link);
  } catch {
    return null;
  }
}

async function postZaloAccessToken(url, signal) {
  if (!url) throw new Error('Mini App identity API is unavailable.');

  const { getAccessToken } = await import('zmp-sdk');
  const accessToken = await getAccessToken();
  if (signal.aborted || typeof accessToken !== 'string' || !accessToken) {
    throw new Error('Zalo access token is unavailable.');
  }

  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ access_token: accessToken }),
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

export async function readZaloProfile(requestPermission = false) {
  const { getUserInfo } = await import('zmp-sdk');
  const { userInfo } = await getUserInfo({ autoRequestPermission: requestPermission, avatarType: 'normal' });
  const displayName = typeof userInfo?.name === 'string' ? userInfo.name.trim() : '';
  if (!displayName) return null;

  const avatar = typeof userInfo.avatar === 'string' && userInfo.avatar.startsWith('https://') ? userInfo.avatar : '';
  return { display_name: displayName, avatar };
}

export async function syncAuthentikProfile(signal) {
  const response = await postZaloAccessToken(miniAppProfileUrl, signal);
  const status = response?.data?.authentik_synced;
  if (status !== true && status !== false && status !== null) {
    throw new Error('Authentik sync status is unavailable.');
  }
  return status;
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
