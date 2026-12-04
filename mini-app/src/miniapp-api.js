import { apiUrl } from './community';

const ssoUnavailableMessages = new Set([
  'Chưa đồng bộ được tài khoản với Authentik.',
  'Chưa cấu hình đăng nhập Authentik.',
  'Chưa cấu hình địa chỉ đăng nhập SSO của GLPI.',
  'DiscourseConnect chưa được cấu hình.',
  'Chưa cấu hình địa chỉ diễn đàn.',
  'Chưa cấp được tài khoản qua API Discourse.',
]);

function isZaloWebView() {
  return /zalo/i.test(navigator.userAgent) && /android|iphone|ipad|ipod/i.test(navigator.userAgent);
}

export async function openService(url, style = 'normal') {
  if (!url) throw new Error('Địa chỉ dịch vụ chưa được cấu hình.');
  if (isZaloWebView() && new URL(url).protocol === 'https:') {
    const { openWebview } = await import('zmp-sdk');
    await openWebview({ url, config: { style, leftButton: 'back' } });
  } else {
    window.location.assign(url);
  }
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

export class MiniAppError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

export async function requestIdentity(endpoint = '', fields = {}, { requestProfile = false } = {}) {
  if (!isZaloWebView()) {
    throw new Error('Mở Mini App Diamond A6 trong Zalo trên điện thoại để xác minh danh tính.');
  }

  const url = apiUrl(endpoint);
  if (!url) throw new Error('Địa chỉ API xác minh chưa được cấu hình.');

  let accessToken;
  try {
    const { authorize, getAccessToken } = await import('zmp-sdk');
    if (requestProfile) {
      const result = await authorize({ scopes: ['scope.userInfo'] }).catch(() => null);
      if (result?.['scope.userInfo'] !== true) {
        throw new MiniAppError(403, 'Bạn cần đồng ý chia sẻ thông tin Zalo để đăng nhập.');
      }
    }
    accessToken = await getAccessToken();
  } catch (error) {
    if (error instanceof MiniAppError) throw error;
    throw new Error('Chưa lấy được thông tin xác thực từ Zalo. Vui lòng thử lại.');
  }

  if (typeof accessToken !== 'string' || !accessToken) {
    throw new Error('Chưa lấy được thông tin xác thực từ Zalo. Vui lòng thử lại.');
  }

  const controller = new AbortController();
  const timeout = window.setTimeout(() => controller.abort(), 25000);
  let response;
  let payload;
  try {
    response = await fetch(url, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ ...fields, access_token: accessToken }),
      credentials: 'omit',
      cache: 'no-store',
      signal: controller.signal,
    });
    payload = await response.json().catch(() => null);
  } catch {
    throw new Error('Chưa kết nối được máy chủ xác minh. Hãy kiểm tra mạng và thử lại.');
  } finally {
    window.clearTimeout(timeout);
  }

  if (!response.ok) {
    const messages = {
      401: 'Laravel chưa xác minh được danh tính Zalo. Vui lòng thử lại.',
      403: 'Máy chủ từ chối yêu cầu xác minh. Vui lòng liên hệ Ban Quản trị.',
      404: 'Máy chủ chưa bật API xác minh cho Mini App.',
      429: 'Bạn thao tác quá nhanh. Vui lòng đợi rồi thử lại.',
      503: endpoint === '/discourse'
        ? 'Chưa mở được diễn đàn. Vui lòng kiểm tra kết nối Authentik và Discourse.'
        : endpoint === '/glpi' ? 'Chưa mở được phiên SSO. Vui lòng kiểm tra cấu hình Authentik và GLPI.' : null,
    };
    const validation = response.status === 409 || response.status === 422;
    const knownSsoError = response.status === 503
      && (endpoint === '/glpi' || endpoint === '/discourse')
      && ssoUnavailableMessages.has(payload?.message);
    const mailUnavailable = response.status === 503 && endpoint === '/register'
      && payload?.message === 'Máy chủ chưa bật gửi email xác minh.';
    const message = ((knownSsoError || mailUnavailable) && payload.message) || messages[response.status] || (validation && payload?.message)
      || 'Máy chủ chưa xử lý được yêu cầu. Vui lòng thử lại.';
    throw new MiniAppError(response.status, message);
  }

  if (!payload || typeof payload !== 'object') {
    throw new Error('Máy chủ trả về dữ liệu không hợp lệ. Vui lòng thử lại.');
  }
  return payload;
}

export async function getZaloAvatar() {
  try {
    const { getUserInfo } = await import('zmp-sdk');
    const { userInfo } = await getUserInfo({ avatarType: 'small', autoRequestPermission: false });
    return typeof userInfo.avatar === 'string' && userInfo.avatar.startsWith('https://') ? userInfo.avatar : '';
  } catch {
    return '';
  }
}

export async function refreshMiniAppMember(setMember, requestProfile = false) {
  const { data } = await requestIdentity('', {}, { requestProfile });
  if (!data?.user_id || data.registration_complete !== true) {
    throw new Error('Máy chủ chưa xác nhận tài khoản Zalo.');
  }
  setMember(current => current?.user_id === data.user_id && current.avatar ? { ...data, avatar: current.avatar } : data);
  if (requestProfile) {
    void getZaloAvatar().then(avatar => {
      if (avatar) {
        setMember(current => current?.user_id === data.user_id ? { ...current, avatar } : current);
      }
    });
  }
  return data;
}

export async function openMiniAppService({ discoursePath, topicKey, categoryKey }) {
  const { launch_url: launchUrl, direct_launch_url: directLaunchUrl } = discoursePath
    ? await requestIdentity('/discourse', { return_path: discoursePath, topic_key: categoryKey ?? topicKey })
    : await requestIdentity('/glpi');
  const url = new URL(launchUrl);
  const service = discoursePath ? 'discourse' : 'glpi';
  const ticket = url.hash.slice(1);
  if (url.origin !== new URL(apiUrl()).origin || url.username || url.password || url.search
    || !url.pathname.endsWith('/auth/' + service + '/miniapp') || !/^[A-Za-z0-9_-]{43}$/.test(ticket)) {
    throw new Error('Máy chủ trả về địa chỉ đăng nhập dịch vụ không hợp lệ.');
  }

  if (!discoursePath && directLaunchUrl) {
    const direct = new URL(directLaunchUrl);
    const [directTicket, proof, extra] = direct.hash.slice(1).split('.');
    if (direct.protocol !== 'https:' || direct.username || direct.password || direct.pathname !== '/a6a-zalo.php'
      || direct.search !== '?start=1' || directTicket !== ticket || !/^[0-9a-f]{64}$/.test(proof) || extra !== undefined) {
      throw new Error('Máy chủ trả về địa chỉ đăng nhập GLPI không hợp lệ.');
    }
    await openService(direct.href, 'bottomSheet');
    return;
  }

  await openService(url.href, 'bottomSheet');
}
