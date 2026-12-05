import lobbyPhoto from './assets/DSC00944-HDR-scaled.jpg';
import poolPhoto from './assets/ho-boi-diamond-alnata-plus.jpg';
import communityPhoto from './assets/20240910153023-4bf0_wm.jpg';
import topicCatalog from '../../backend/resources/community-topics.json';

const backendUrl = import.meta.env.VITE_API_BASE_URL ?? 'https://icq-consultants-sam-belle.trycloudflare.com';

function serviceUrl(raw, path = '', query = {}) {
  try {
    const url = new URL(raw);
    const localPreview = import.meta.env.DEV && ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname);
    if (url.protocol !== 'https:' && !(localPreview && url.protocol === 'http:')) {
      return null;
    }
    if (url.username || url.password) return null;
    if (path) url.pathname = url.pathname.replace(/\/$/, '') + path;
    for (const [key, value] of Object.entries(query)) url.searchParams.set(key, value);
    return url.href;
  } catch {
    return null;
  }
}

export const apiUrl = (endpoint = '') => serviceUrl(backendUrl, '/api/v1/auth/zalo/miniapp' + endpoint);
export const forumTopicUrl = (selector, fallbackId) => serviceUrl(backendUrl,
  '/api/v1/forum/topics' + (selector ? '/' + encodeURIComponent(selector) : ''),
  fallbackId ? { topic_id: fallbackId } : {});
export const forumFeedUrl = (page, categoryKey) => serviceUrl(backendUrl,
  categoryKey ? '/api/v1/forum/categories/' + encodeURIComponent(categoryKey) + '/topics' : '/api/v1/forum/topics',
  { page });
export const webProfile = serviceUrl(backendUrl, '/me');
export const miniAppContentUrl = serviceUrl(backendUrl, '/api/v1/miniapp/content');
export const heroCopy = topicCatalog.hero;

export function contentImageUrl(value) {
  if (typeof value !== 'string' || !value || !miniAppContentUrl) return null;
  try {
    const base = new URL(miniAppContentUrl);
    const image = new URL(value, base);
    if (image.origin === base.origin && !image.username && !image.password
      && image.pathname.startsWith(base.pathname + '/images/')) return image.href;
  } catch {
    return null;
  }
  return null;
}

const forum = (label, path, query, icon = 'chat') => ({
  label, icon, service: 'Diễn đàn',
  discoursePath: query ? path + '?' + new URLSearchParams(query) : path,
});

export const destinations = {
  forum: forum('Mở diễn đàn', '/latest'),
  post: forum('Tạo bài viết', '/new-topic', {}, 'plus'),
  mod: forum('Đăng ký làm Mod', '/new-topic', { title: 'Đăng ký làm Mod · Diamond A6' }, 'moderator'),
  notifications: forum('Xem thông báo diễn đàn', '/my/notifications', {}, 'bell'),
  feedback: { label: 'Mở cổng hỗ trợ', icon: 'support', service: 'GLPI' },
};

const bannerTopic = (key, title, topicId) => ({
  ...(/^[1-9]\d*$/.test(topicId ?? '') ? forum(title, '/t/' + topicId) : forum(title, '/search', { q: title })),
  topicKey: key,
});

const bannerDetails = {
  'banner-mod': {
    icon: 'club',
    image: lobbyPhoto,
    position: 'center 52%',
    search: 'Đăng ký làm Mod',
    fallbackId: import.meta.env.VITE_BANNER_MOD_TOPIC_ID,
  },
  'banner-pool': {
    icon: 'layers',
    image: poolPhoto,
    position: 'center 64%',
    search: 'Hồ bơi',
    fallbackId: import.meta.env.VITE_BANNER_POOL_TOPIC_ID,
  },
  'banner-events': {
    icon: 'calendar',
    image: communityPhoto,
    position: 'center 49%',
    search: 'Sự kiện cư dân',
    fallbackId: import.meta.env.VITE_BANNER_EVENTS_TOPIC_ID,
  },
};

export const banners = topicCatalog.banners.map(({ key, label: title, heading, description }) => {
  const { search, fallbackId, ...art } = bannerDetails[key];
  return { title, heading, description, ...art, destination: bannerTopic(key, search, fallbackId) };
});

export function canOpenDestination(account, destination) {
  if (account?.registration_complete !== true) return false;
  if (destination?.discoursePath && account.discourse_provision_via_api === true) {
    return account.forum_email_verified === true && account.authentik_synced === true;
  }
  return account.authentik_synced === true
    || (Boolean(destination?.discoursePath) && account.discourse_requires_authentik === false);
}

export const categories = topicCatalog.categories.map(({ key, label, icon, tone }) => ({
  label, icon, tone,
  destination: { ...forum('Mở chuyên mục', '/categories', null, icon), categoryKey: key, title: label },
}));
