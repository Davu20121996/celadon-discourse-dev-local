import { discourseLaunchUrl, miniAppDiscourseUrl, miniAppProfileUrl, miniAppSessionUrl } from './community';

class MiniAppApiError extends Error {
  constructor(message, code) {
    super(message);
    this.code = code;
  }
}

export function isZaloWebView() {
  return /zalo/i.test(navigator.userAgent) && /android|iphone|ipad|ipod/i.test(navigator.userAgent);
}

export function discourseUrl(link) {
  try {
    const url = new URL(link);
    if (url.protocol === 'https:' && !url.username && !url.password && !url.search && !url.hash
      && /^\/(?:latest|t\/[1-9]\d{0,18})$/.test(url.pathname)) return url;
  } catch {
    return null;
  }
  return null;
}

export async function openDiscourse(link, signal, shareProfile = false) {
  const url = discourseUrl(link);
  if (!url) throw new Error('Liên kết diễn đàn không hợp lệ.');

  try {
    if (isZaloWebView()) {
      if (shareProfile && ! await getApprovedZaloProfile(signal)) return;
      const handoff = await postZaloAccessToken(miniAppDiscourseUrl, signal, {
        return_path: url.pathname, ...(shareProfile ? { share_forum_profile: true } : {}),
      });
      const launch = new URL(handoff?.launch_url);
      const expected = new URL(discourseLaunchUrl);
      if (launch.origin !== expected.origin || launch.pathname !== expected.pathname || launch.username
        || launch.password || launch.search || !/^#[A-Za-z0-9_-]{43}$/.test(launch.hash)) {
        throw new Error('Invalid Discourse handoff');
      }
      const { openWebview } = await import('zmp-sdk');
      if (!signal.aborted) {
        await openWebview({ url: launch.href, config: { style: 'normal' } });
      }
    } else if (!signal.aborted) {
      window.location.assign(url.href);
    }
  } catch (error) {
    if (error instanceof MiniAppApiError) throw error;
    const code = Number(error?.code);
    throw new Error(Number.isInteger(code)
      ? `Zalo chưa mở được diễn đàn (mã ${code}). Vui lòng báo Ban Quản trị.`
      : 'Chưa mở được diễn đàn. Vui lòng thử lại.');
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

async function postZaloAccessToken(url, signal, data = {}, { accessToken, acceptPendingProfile = false } = {}) {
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
  const body = await response.json().catch(() => null);
  if (!response.ok && !(acceptPendingProfile && body?.data?.forum_profile_synced === false)) {
    if (body?.error === 'forum_profile_consent_required') {
      throw new MiniAppApiError('Hãy đồng ý chia sẻ hồ sơ Zalo để đăng nhập diễn đàn.', body.error);
    }
    if (['invalid_credentials', 'forum_profile_unavailable', 'forum_login_failed'].includes(body?.error) && typeof body.message === 'string') {
      throw new MiniAppApiError(body.message);
    }
    if (acceptPendingProfile && response.status >= 500) {
      throw new MiniAppApiError(`Máy chủ chưa trả được kết quả đồng bộ hồ sơ (HTTP ${response.status}). Vui lòng báo Ban Quản trị.`);
    }
    throw new Error('Zalo identity verification failed.');
  }
  return body;
}

export async function verifyMiniAppSession(signal) {
  const response = await postZaloAccessToken(miniAppSessionUrl, signal, { include_forum_profile: true });
  if (response?.verified !== true) {
    throw new Error('Mini App session verification failed.');
  }
  const profile = response.forum_profile ?? response.zalo_profile;
  return {
    member: profile ? { display_name: profile.display_name, avatar: profile.avatar,
      ...sharedPhone(profile), forum_profile_synced: Boolean(response.forum_profile) } : null,
    forumProfileAvailable: response.forum_profile_available === true,
  };
}

function sharedPhone(data) {
  const verified = data?.phone_shared === true && data.phone_verified === true && typeof data.phone_masked === 'string';
  return { phone_verified: verified, phone_masked: verified ? data.phone_masked : null };
}

async function getApprovedZaloProfile(signal) {
  const { getUserInfo } = await import('zmp-sdk');
  if (signal.aborted) return null;
  try {
    const { userInfo } = await getUserInfo({ autoRequestPermission: true, avatarType: 'normal' });
    if (typeof userInfo?.name !== 'string' || !userInfo.name.trim()) throw new Error('Missing approved Zalo profile');
    return signal.aborted ? null : userInfo;
  } catch (error) {
    throw new MiniAppApiError(Number(error?.code) === -1403
      ? 'Zalo chưa cấp quyền lấy tên và ảnh cho Mini App này. Vui lòng báo Ban Quản trị.'
      : 'Chưa lấy được tên và ảnh từ Zalo. Bạn có thể kiểm tra Cài đặt quyền Zalo rồi thử lại.');
  }
}

export async function syncForumProfile(signal) {
  try {
    const userInfo = await getApprovedZaloProfile(signal);
    if (!userInfo) return null;
    const zaloAvatar = typeof userInfo.avatar === 'string' && /^https:\/\/(?:[\w-]+\.)+(?:zadn\.vn|zalo\.me)\//i.test(userInfo.avatar)
      ? userInfo.avatar : undefined;
    const { data } = await postZaloAccessToken(miniAppProfileUrl, signal,
      { forum_profile: true }, { acceptPendingProfile: true });
    if (typeof data?.forum_profile_synced !== 'boolean') throw new Error('Forum profile verification is incomplete');
    const { display_name, avatar, forum_profile_synced, forum_profile_error } = data;
    return {
      member: { display_name, avatar: avatar ?? zaloAvatar, ...sharedPhone(data), forum_profile_synced },
      forumError: forum_profile_error,
    };
  } catch (error) {
    return { profileNotice: error instanceof MiniAppApiError ? error.message
      : 'Máy chủ chưa phản hồi kết quả đồng bộ hồ sơ. Vui lòng thử lại.' };
  }
}

/**
 * Chia sẻ toàn bộ thông tin trong 1 lần dùng requestZaloPermissions():
 * - authorize gộp scope.userInfo + scope.userPhonenumber → Zalo hiện 1 sheet
 * - Gửi 1 request backend tạo tài khoản Discourse + lưu SĐT
 */
export async function syncFullProfile(signal) {
  try {
    const perms = await requestZaloPermissions(signal);
    if (!perms) return null;

    const { userInfo, phoneToken, accessToken } = perms;
    const zaloAvatar = typeof userInfo.avatar === 'string'
      && /^https:\/\/(?:[\w-]+\.)+(?:zadn\.vn|zalo\.me)\//i.test(userInfo.avatar)
      ? userInfo.avatar : undefined;

    // 1 request duy nhất: tạo tài khoản Discourse + lưu SĐT (nếu có)
    const payload = {
      forum_profile: true,
      ...(phoneToken ? { phone_token: phoneToken, share_phone: true } : {}),
    };
    const { data } = await postZaloAccessToken(
      miniAppProfileUrl, signal, payload,
      { acceptPendingProfile: true, ...(accessToken ? { accessToken } : {}) },
    );
    if (typeof data?.forum_profile_synced !== 'boolean') throw new Error('Forum profile verification is incomplete');
    const { display_name, avatar, forum_profile_synced, forum_profile_error } = data;
    return {
      member: { display_name, avatar: avatar ?? zaloAvatar, ...sharedPhone(data), forum_profile_synced },
      forumError: forum_profile_error,
    };
  } catch (error) {
    return {
      profileNotice: error instanceof MiniAppApiError
        ? error.message
        : 'Máy chủ chưa phản hồi kết quả đồng bộ hồ sơ. Vui lòng thử lại.',
    };
  }
}

export async function shareZaloPhone(signal) {
  const { getPhoneNumber } = await import('zmp-sdk');
  let accessToken;
  let phoneToken;
  try {
    if (signal.aborted) return null;
    accessToken = await getMiniAppAccessToken(signal);
    const { token } = await getPhoneNumber();
    if (typeof token !== 'string' || !token.trim()) throw new Error('Missing Zalo phone token');
    phoneToken = token;
  } catch (error) {
    return { phoneNotice: zaloPhoneNotice(error?.code) };
  }

  if (signal.aborted) return null;
  try {
    const { data } = await postZaloAccessToken(miniAppProfileUrl, signal,
      { phone_only: true, share_phone: true, phone_token: phoneToken }, { accessToken });
    const member = sharedPhone(data);
    if (!member.phone_verified) throw new Error('Phone verification is incomplete');
    return { member };
  } catch (error) {
    return { phoneNotice: error instanceof MiniAppApiError ? error.message
      : 'Chưa xác minh được số điện thoại đã chia sẻ. Vui lòng thử lại.' };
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

/**
 * Lấy preview thông tin Zalo đã cấp quyền — KHÔNG trigger native sheet.
 * Dùng để hiện trong PermissionSheet trước khi user bấm Đồng ý.
 * Trả về { avatar, name } — phone KHÔNG lấy ở đây (getPhoneNumber luôn trigger sheet).
 */
export async function previewZaloInfo() {
  const { getUserInfo } = await import('zmp-sdk');
  let avatar = null;
  let name = null;

  try {
    // autoRequestPermission: false — chỉ đọc nếu đã cấp, không hỏi
    const { userInfo } = await getUserInfo({ autoRequestPermission: false, avatarType: 'normal' });
    if (userInfo?.name?.trim()) name = userInfo.name.trim();
    if (typeof userInfo?.avatar === 'string' && userInfo.avatar) avatar = userInfo.avatar;
  } catch {
    // Chưa cấp quyền — không hiện gì
  }

  // getPhoneNumber KHÔNG gọi ở đây vì luôn trigger native Zalo sheet
  // Số điện thoại preview lấy từ member.phone_masked truyền vào từ ngoài

  return { avatar, name };
}

/**
 * Xin quyền avatar+tên và số điện thoại sau khi user bấm Đồng ý.
 * Dùng authorize() để gộp 2 scope → Zalo hiện 1 sheet native.
 * Sau authorize dùng autoRequestPermission: true để đảm bảo lấy được data.
 */
export async function requestZaloPermissions(signal) {
  const { authorize, getUserInfo, getPhoneNumber, getAccessToken } = await import('zmp-sdk');

  // Gộp 2 scope: tên+ảnh và SĐT — Zalo hiện 1 sheet native cho cả 2
  try {
    await authorize(['scope.userInfo', 'scope.userPhonenumber']);
  } catch {
    // Zalo cũ không hỗ trợ authorize — fallback, getUserInfo sẽ tự hỏi
  }

  if (signal.aborted) return null;

  // autoRequestPermission: true đảm bảo lấy được tên/ảnh sau authorize
  const { userInfo } = await getUserInfo({ autoRequestPermission: true, avatarType: 'normal' });
  if (!userInfo?.name?.trim()) {
    throw new MiniAppApiError('Chưa lấy được tên từ Zalo. Vui lòng kiểm tra Cài đặt quyền Zalo.');
  }

  if (signal.aborted) return null;

  // Lấy accessToken + phoneToken (tùy chọn)
  let phoneToken = null;
  let accessToken = null;
  try {
    accessToken = await getAccessToken();
    if (!signal.aborted) {
      const { token } = await getPhoneNumber();
      if (typeof token === 'string' && token.trim()) phoneToken = token;
    }
  } catch {
    // User từ chối SĐT — tiếp tục không có số
  }

  return { userInfo, phoneToken, accessToken };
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
