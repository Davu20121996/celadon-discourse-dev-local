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

async function getMiniAppAccessToken(signal) {
  const { getAccessToken } = await import('zmp-sdk');
  const accessToken = await getAccessToken();
  if (signal.aborted || typeof accessToken !== 'string' || !accessToken) {
    throw new Error('Zalo access token is unavailable.');
  }
  return accessToken;
}

async function postZaloAccessToken(url, signal, data = {}, accessToken) {
  if (!url) throw new Error('Mini App identity API is unavailable.');
  const token = accessToken ?? await getMiniAppAccessToken(signal);

  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ ...data, access_token: token }),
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
  const phoneOnly = mode === 'phone';
  if (signal.aborted) return null;
  if (!phoneOnly) {
    const scope = 'scope.userInfo';
    const { authSetting } = await getSetting().catch(() => {
      throw new Error('Chưa đọc được quyền hiện tại của Zalo. Vui lòng thử lại.');
    });
    if (signal.aborted) return null;
    const granted = authSetting?.[scope];
    try {
      if (granted !== true) {
        const permissions = await authorize({ scopes: [scope] });
        if (permissions?.[scope] !== true) throw new Error('Profile permission was not granted');
      }
      if (signal.aborted) return null;
      const { userInfo } = await getUserInfo({ autoRequestPermission: false, avatarType: 'normal' });
      if (typeof userInfo?.name !== 'string' || !userInfo.name.trim()) throw new Error('Missing approved Zalo profile');
    } catch {
      throw new Error(granted === false ? 'Hãy bật quyền tên và ảnh đại diện trong Cài đặt quyền Zalo.'
        : 'Chưa được cấp quyền tên và ảnh đại diện từ Zalo.');
    }
  }

  if (signal.aborted) return null;
  let accessToken;
  let phoneToken;
  let phoneNotice;
  if (phoneOnly || mode === 'initial') {
    try {
      accessToken = await getMiniAppAccessToken(signal);
      // Zalo opens its own phone-sharing sheet when permission is needed.
      const { token } = await getPhoneNumber();
      if (typeof token !== 'string' || !token.trim()) throw new Error('Missing Zalo phone token');
      phoneToken = token;
    } catch (error) {
      if (signal.aborted) return null;
      phoneNotice = zaloPhoneNotice(error?.code);
      if (phoneOnly) throw new Error(phoneNotice);
    }
  }

  if (signal.aborted) return null;
  try {
    const { data } = await postZaloAccessToken(miniAppProfileUrl, signal, phoneOnly
      ? { phone_only: true, phone_token: phoneToken }
      : { forum_profile: true, phone_token: phoneToken }, accessToken);
    if (phoneOnly) {
      if (data?.phone_verified !== true) throw new Error('Phone verification is incomplete');
      return { member: { phone_verified: true, phone_masked: data.phone_masked } };
    }

    if (data?.forum_profile_synced !== true) throw new Error('Forum profile verification is incomplete');
    const { display_name, avatar, phone_verified, phone_masked } = data;
    if (phoneToken && !phone_verified) phoneNotice = 'Zalo chưa xác minh được số điện thoại. Bạn có thể thử chia sẻ lại.';
    return { member: { display_name, avatar, phone_verified, phone_masked }, phoneNotice: phone_verified ? null : phoneNotice };
  } catch {
    throw new Error(phoneOnly ? 'Chưa đồng bộ được số điện thoại. Vui lòng thử lại.'
      : 'Chưa đồng bộ được hồ sơ diễn đàn. Vui lòng thử lại.');
  }
}

function zaloPhoneNotice(code) {
  switch (Number(code)) {
    case -1403:
      return 'Zalo chưa cấp quyền lấy số điện thoại cho Mini App này. Vui lòng báo Ban Quản trị.';
    case -1404:
      return 'Hãy cập nhật ứng dụng Zalo để chia sẻ số điện thoại.';
    case -202:
    case -2002:
      return 'Hãy bật quyền số điện thoại trong Cài đặt quyền Zalo rồi chia sẻ lại.';
    case -201:
      return 'Bạn chưa chia sẻ số điện thoại với Ban Quản trị.';
    default:
      return 'Chưa lấy được số điện thoại từ Zalo. Bạn có thể thử chia sẻ lại.';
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
