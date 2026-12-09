import { discourseLaunchUrl, miniAppDiscourseUrl, miniAppProfileUrl, miniAppSessionUrl } from './community';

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
  const response = await postZaloAccessToken(miniAppSessionUrl, signal, { include_forum_profile: true });
  if (response?.verified !== true) {
    throw new Error('Mini App session verification failed.');
  }
  return {
    member: response.forum_profile ?? null,
    forumProfileAvailable: response.forum_profile_available === true,
  };
}

export async function syncForumProfile(mode, signal) {
  const { authorize, getPhoneNumber, getSetting, getUserInfo } = await import('zmp-sdk');
  const { authSetting } = await getSetting().catch(() => {
    throw new Error('Chưa đọc được quyền hiện tại của Zalo. Vui lòng thử lại.');
  });
  if (signal.aborted) return null;
  const phoneOnly = mode === 'phone';
  const scope = phoneOnly ? 'scope.userPhonenumber' : 'scope.userInfo';
  const permissionName = phoneOnly ? 'số điện thoại' : 'tên và ảnh đại diện';
  const granted = authSetting?.[scope];
  const permissionError = granted === false
    ? `Hãy bật quyền ${permissionName} trong Cài đặt quyền Zalo.`
    : `Chưa được cấp quyền ${permissionName} từ Zalo.`;

  try {
    if (!phoneOnly) {
      if (granted !== true) {
        const permissions = await authorize({ scopes: [scope] });
        if (permissions?.[scope] !== true) throw new Error('Profile permission was not granted');
      }
      if (signal.aborted) return null;
      const { userInfo } = await getUserInfo({ autoRequestPermission: false, avatarType: 'normal' });
      if (typeof userInfo?.name !== 'string' || !userInfo.name.trim()) throw new Error('Missing approved Zalo profile');
    }
  } catch {
    throw new Error(permissionError);
  }

  if (signal.aborted) return null;
  let phoneToken;
  if (phoneOnly || mode === 'initial') {
    // getPhoneNumber opens Zalo's own phone-sharing sheet when permission is needed.
    const phone = await getPhoneNumber().catch(() => null);
    const token = phone?.token;
    phoneToken = typeof token === 'string' && token.trim() ? token : undefined;
    if (phoneOnly && !phoneToken) throw new Error(permissionError);
  }

  if (signal.aborted) return null;
  try {
    const { data } = await postZaloAccessToken(miniAppProfileUrl, signal, phoneOnly
      ? { phone_only: true, phone_token: phoneToken }
      : { forum_profile: true, phone_token: phoneToken });
    if (phoneOnly) {
      if (data?.phone_verified !== true) throw new Error('Phone verification is incomplete');
      return { phone_verified: true };
    }

    if (data?.forum_profile_synced !== true) throw new Error('Forum profile verification is incomplete');
    const { display_name, avatar, phone_verified } = data;
    return { display_name, avatar, phone_verified };
  } catch {
    throw new Error(phoneOnly ? 'Chưa đồng bộ được số điện thoại. Vui lòng thử lại.'
      : 'Chưa đồng bộ được hồ sơ diễn đàn. Vui lòng thử lại.');
  }
}

export async function openZaloPermissionSettings() {
  const { openPermissionSetting } = await import('zmp-sdk');
  await openPermissionSetting();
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
