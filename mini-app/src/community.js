import lobbyPhoto from './assets/DSC00944-HDR-scaled.jpg';
import poolPhoto from './assets/ho-boi-diamond-alnata-plus.jpg';
import communityPhoto from './assets/20240910153023-4bf0_wm.jpg';
import topicCatalog from '../../backend/resources/community-topics.json';
import { shouldShowReviewCategory } from './review-category.mjs';

const backendUrl = import.meta.env.VITE_API_BASE_URL?.trim();
if (!backendUrl && import.meta.env.PROD) {
  throw new Error('VITE_API_BASE_URL is required in production build.');
}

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

export const miniCrmUrl = (path) => {
  const [resource, query] = path.split('?', 2);
  if (!/^[a-z0-9/-]+$/.test(resource)) return null;
  return serviceUrl(backendUrl, '/api/v1/minicrm/' + resource, Object.fromEntries(new URLSearchParams(query)));
};
export const helpdeskUrl = (path) => {
  const [resource, query] = path.split('?', 2);
  if (!/^[a-z0-9/-]+$/.test(resource)) return null;
  return serviceUrl(backendUrl, '/api/v1/helpdesk/' + resource, Object.fromEntries(new URLSearchParams(query)));
};
export const miniAppSessionUrl = serviceUrl(backendUrl, '/api/v1/auth/zalo/miniapp/session');
export const miniAppProfileUrl = serviceUrl(backendUrl, '/api/v1/auth/zalo/miniapp');
export const forumInteractionUrl = (path) => serviceUrl(backendUrl, '/api/v1/auth/zalo/miniapp/forum/' + path);
export const forumEmojiUrl = params => serviceUrl(backendUrl, '/api/v1/forum/emojis', params);
export const memberReadUrl = (resource, params) => serviceUrl(backendUrl,
  '/api/v1/auth/zalo/miniapp/forum/read/' + resource, params);
export const forumTopicUrl = (selector, fallbackId, reviewPreview = false) => serviceUrl(backendUrl,
  '/api/v1/forum/topics' + (selector ? '/' + encodeURIComponent(selector) : ''),
  { ...(fallbackId ? { topic_id: fallbackId } : {}), ...(reviewPreview ? { review_preview: 1 } : {}) });
export const forumFeedUrl = (page, categoryKey, subcategory, top) => serviceUrl(backendUrl,
  categoryKey ? '/api/v1/forum/categories/' + encodeURIComponent(categoryKey) + '/topics' : '/api/v1/forum/topics',
  { page, ...(categoryKey && subcategory ? { subcategory } : {}), ...(categoryKey && !top ? { sort: 'latest' } : {}),
    ...(categoryKey === 'review' ? { review_preview: 1 } : {}) });
export const campaignUrl = path => {
  if (!/^[a-z0-9/-]+$/.test(path)) return null;
  return serviceUrl(backendUrl,'/api/v1/miniapp/campaigns/'+path);
};
export const miniAppFeaturesUrl = serviceUrl(backendUrl, '/api/v1/miniapp/features');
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

const bannerDetails = {
  'banner-mod': {
    icon: 'club',
    image: lobbyPhoto,
    position: 'center 52%',
    fallbackId: import.meta.env.VITE_BANNER_MOD_TOPIC_ID,
  },
  'banner-pool': {
    icon: 'layers',
    image: poolPhoto,
    position: 'center 64%',
    fallbackId: import.meta.env.VITE_BANNER_POOL_TOPIC_ID,
  },
  'banner-events': {
    icon: 'calendar',
    image: communityPhoto,
    position: 'center 49%',
    fallbackId: import.meta.env.VITE_BANNER_EVENTS_TOPIC_ID,
  },
};

export const banners = topicCatalog.banners.map(({ key, label: title, heading, description }) => {
  return { key, title, heading, description, ...bannerDetails[key] };
});

// Privacy has its own tab and should not be duplicated in the category grids.
export const categories = topicCatalog.categories.filter(({ key }) => key !== 'privacy');
const reviewCategory = { key:'review', label:'Dev · Kiểm thử', icon:'message', tone:'amethyst' };

export function visibleCategories(serverEnabled) {
  return shouldShowReviewCategory({ serverEnabled })
    ? [...categories, reviewCategory] : categories;
}
