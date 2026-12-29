import { forumInteractionUrl, miniAppProfileUrl, miniAppSessionUrl, miniCrmUrl, helpdeskUrl, campaignUrl } from './community';
import { createCrmClient } from './minicrm/client.mjs';
import { uploadPhotos } from './comment-images.mjs';

class MiniAppApiError extends Error {
  constructor(message, code) {
    super(message);
    this.code = code;
  }
}

export function isZaloWebView() {
  return /zalo/i.test(navigator.userAgent) && /android|iphone|ipad|ipod/i.test(navigator.userAgent);
}

export function isForumEnrollmentPending(enrollment) {
  return enrollment?.status === 'queued' || enrollment?.status === 'processing';
}

// Cache access token trong memory — tránh gọi Zalo SDK nhiều lần liên tiếp.
// Token Zalo valid ~1 giờ, cache 50s để an toàn.
let cachedToken = null;
let cachedTokenExpiry = 0;
let tokenFetchPromise = null;

// Zalo may resume the same WebView under a different account.
if (typeof document !== 'undefined') {
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
      cachedToken = null;
      cachedTokenExpiry = 0;
      tokenFetchPromise = null;
    }
  });
}

async function getMiniAppAccessToken(signal) {
  const now = Date.now();
  if (cachedToken && now < cachedTokenExpiry) {
    if (signal.aborted) throw new Error('Zalo access token is unavailable.');
    return cachedToken;
  }
  // Deduplicate: nếu đang fetch thì dùng lại promise hiện có
  if (!tokenFetchPromise) {
    const pending = (async () => {
      try {
        const { getAccessToken } = await import('zmp-sdk');
        const token = await getAccessToken();
        if (tokenFetchPromise !== pending) throw new Error('Zalo account changed.');
        if (typeof token === 'string' && token) {
          cachedToken = token;
          cachedTokenExpiry = Date.now() + 50_000; // 50s
        }
        return token;
      } finally {
        if (tokenFetchPromise === pending) tokenFetchPromise = null;
      }
    })();
    tokenFetchPromise = pending;
  }
  const accessToken = await tokenFetchPromise;
  if (signal.aborted || typeof accessToken !== 'string' || !accessToken) {
    throw new Error('Zalo access token is unavailable.');
  }
  return accessToken;
}

export const miniCrmRequest = createCrmClient({
  urlFor: miniCrmUrl,
  getToken: getMiniAppAccessToken,
  invalidateToken: token => { if (cachedToken === token) { cachedToken = null; cachedTokenExpiry = 0; } },
});

export const campaignRequest = createCrmClient({
  urlFor: campaignUrl,
  getToken: getMiniAppAccessToken,
  invalidateToken: token => { if (cachedToken === token) { cachedToken = null; cachedTokenExpiry = 0; } },
  moduleName: 'Nội dung Mini App',
});

export const helpdeskRequest = createCrmClient({
  urlFor: helpdeskUrl,
  getToken: getMiniAppAccessToken,
  invalidateToken: token => { if (cachedToken === token) { cachedToken = null; cachedTokenExpiry = 0; } },
  moduleName: 'Helpdesk',
});

async function postZaloAccessToken(url, signal, data = {}, { accessToken, acceptPendingProfile = false } = {}) {
  if (!url) throw new Error('Mini App identity API is unavailable.');
  const token = accessToken ?? await getMiniAppAccessToken(signal);
  const { images, ...fields } = data;
  const form = images?.length ? new FormData() : null;
  if (form) {
    Object.entries(fields).forEach(([key, value]) => form.append(key, value));
    form.append('access_token', token);
    const files = await uploadPhotos(images);
    files.forEach(image => form.append('images[]', image, image.name));
  }

  const response = await fetch(url, {
    method: 'POST',
    headers: form ? { Accept: 'application/json' } : { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: form ?? JSON.stringify({ ...fields, access_token: token }),
    signal,
    credentials: 'omit',
    cache: 'no-store',
    redirect: 'error',
  });
  const body = await response.json().catch(() => null);
  if (!response.ok && !(acceptPendingProfile && body?.data?.forum_profile_synced === false)) {
    if (response.status === 401 && cachedToken === token) cachedToken = null;
    if (form && (response.status === 413 || Object.keys(body?.errors ?? {}).some(key => key.startsWith('images')))) {
      throw new MiniAppApiError('Chọn tối đa 3 ảnh JPG, PNG, GIF hoặc WebP, mỗi ảnh tối đa 3 MB.', 'forum_image_invalid');
    }
    if (body?.error === 'forum_account_required') {
      throw new MiniAppApiError('Hãy đăng nhập diễn đàn để tiếp tục.', body.error);
    }
    if (body?.error === 'forum_reply_target_unavailable') {
      throw new MiniAppApiError('Bình luận gốc không còn hiển thị. Hãy làm mới danh sách.', body.error);
    }
    if (body?.error === 'forum_topic_closed') {
      throw new MiniAppApiError('Chủ đề đã đóng bình luận.', body.error);
    }
    if (body?.error === 'forum_reply_forbidden') {
      throw new MiniAppApiError('Tài khoản của bạn chỉ có quyền đọc chủ đề này.', body.error);
    }
    if (body?.error === 'forum_permission_unavailable') {
      throw new MiniAppApiError('Chưa xác minh được quyền bình luận với diễn đàn. Vui lòng thử lại.', body.error);
    }
    if (body?.error === 'forum_comment_too_short' && typeof body.message === 'string') {
      throw new MiniAppApiError(body.message, body.error);
    }
    if (body?.error === 'invalid_credentials') {
      throw new MiniAppApiError('Chưa xác minh được tài khoản Zalo. Hãy mở lại Mini App rồi thử lại.');
    }
    if (['forum_profile_unavailable', 'forum_login_failed'].includes(body?.error)) {
      throw new MiniAppApiError('Chưa kết nối được với diễn đàn. Vui lòng thử lại sau.');
    }
    if (acceptPendingProfile && response.status >= 500) {
      throw new MiniAppApiError('Chưa đồng bộ được hồ sơ diễn đàn. Vui lòng thử lại sau.');
    }
    throw new Error('Zalo identity verification failed.');
  }
  return body;
}

export async function verifyMiniAppSession(signal, { reconcileAuthentik = false } = {}) {
  const response = await postZaloAccessToken(miniAppSessionUrl, signal, {
    include_forum_profile: true,
    request_sync_notice: document.visibilityState === 'visible',
    ...(reconcileAuthentik ? { reconcile_authentik: true } : {}),
  });
  if (response?.verified !== true) {
    throw new Error('Mini App session verification failed.');
  }
  const profile = response.forum_profile ?? response.zalo_profile;
  return {
    member: profile ? { display_name: profile.display_name, avatar: profile.avatar,
      ...sharedPhone(profile), forum_profile_synced: Boolean(response.forum_profile) } : null,
    forumProfileAvailable: response.forum_profile_available === true,
    reviewCategoryEnabled: response.review_category_enabled === true,
    forumEnrollment: response.forum_enrollment,
    showForumSyncNotice: response.show_forum_sync_notice === true,
  };
}

export async function fetchForum(url, signal) {
  const headers = { Accept: 'application/json' };
  const options = { headers, credentials: 'omit', cache: 'no-store', signal, redirect: 'error' };
  const prefix = forumInteractionUrl('read/');
  if (!prefix || !url.startsWith(prefix)) return fetch(url, options);

  const token = await getMiniAppAccessToken(signal);
  headers['Content-Type'] = 'application/json';
  const response = await fetch(url, { ...options, method: 'POST', body: JSON.stringify({ access_token: token }) });
  if (response.status === 401 && cachedToken === token) cachedToken = null;
  return response;
}

export async function forumInteractionRequest(path, signal, payload) {
  return postZaloAccessToken(forumInteractionUrl(path), signal, payload);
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

export async function syncForumProfile(signal, { sharePhone = false } = {}) {
  try {
    const userInfo = await getApprovedZaloProfile(signal);
    if (!userInfo) return null;
    const zaloAvatar = typeof userInfo.avatar === 'string' && /^https:\/\/(?:[\w-]+\.)+(?:zadn\.vn|zalo\.me)\//i.test(userInfo.avatar)
      ? userInfo.avatar : undefined;
    const accessToken = await getMiniAppAccessToken(signal);
    const phoneResult = sharePhone ? await shareZaloPhone(signal, accessToken) : null;
    if (signal.aborted) return null;
    let data;
    try {
      ({ data } = await postZaloAccessToken(miniAppProfileUrl, signal, { forum_profile: true }, { accessToken, acceptPendingProfile: true }));
    } catch (error) {
      return {
        member: phoneResult?.member,
        phoneNotice: phoneResult?.phoneNotice,
        profileNotice: error instanceof MiniAppApiError ? error.message
          : 'Máy chủ chưa phản hồi kết quả đồng bộ hồ sơ. Vui lòng thử lại.',
      };
    }
    if (typeof data?.forum_profile_synced !== 'boolean') throw new Error('Forum profile verification is incomplete');
    const { display_name, avatar, forum_profile_synced, forum_profile_error, forum_enrollment } = data;
    return {
      member: { display_name, avatar: avatar ?? zaloAvatar, ...sharedPhone(data), ...phoneResult?.member, forum_profile_synced },
      phoneNotice: phoneResult?.phoneNotice,
      forumError: forum_profile_error,
      forumEnrollment: forum_enrollment,
    };
  } catch (error) {
    return { profileNotice: error instanceof MiniAppApiError ? error.message
      : 'Máy chủ chưa phản hồi kết quả đồng bộ hồ sơ. Vui lòng thử lại.' };
  }
}

// Explicit resident consent; phone-only API does not provision a forum account.
export async function verifyCrmPhone(signal) {
  const accessToken = await getMiniAppAccessToken(signal);
  return shareZaloPhone(signal, accessToken);
}

async function shareZaloPhone(signal, accessToken) {
  let phoneToken;
  try {
    const { getPhoneNumber } = await import('zmp-sdk');
    if (signal.aborted) return null;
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
  let avatar = null;
  let name = null;

  try {
    const { getUserInfo } = await import('zmp-sdk');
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
