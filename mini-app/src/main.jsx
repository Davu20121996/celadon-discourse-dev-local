import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { banners, categories } from './community';
import { ForumFeed, ForumTopic, OpenForumButton } from './Forum';
import { CategoryGrid, CommunityHome } from './CommunityHome';
import { Icon } from './icons';
import { isZaloWebView, scanMiniAppQr, verifyMiniAppSession } from './miniapp-api';
import { Profile } from './Profile';
import diamondLogo from './assets/Diamond-Alnata-Plus.png';

import './style.css';

const tabs = [
  { page: 'category/management', label: 'Liên hệ', icon: 'phone' },
  { page: 'forum', label: 'Diễn đàn', icon: 'message' },
  { page: 'qr', label: 'Quét mã QR' },
  { page: 'notifications', label: 'Thông báo', icon: 'bell' },
  { page: 'privacy', label: 'Quyền riêng tư', icon: 'shield' },
];

const homeShortcuts = [
  { page: 'notifications', icon: 'bell', label: 'Thông báo' },
  { page: 'category/events', icon: 'eventTicket', label: 'Hoạt động cộng đồng' },
  { page: 'category/operations', icon: 'report', label: 'Báo cáo vận hành' },
  { page: 'category/feedback', icon: 'suggestion', label: 'Góp ý cư dân' },
  { page: 'category/management', icon: 'phone', label: 'Liên hệ' },
];

const titles = {
  forum: 'Diễn đàn',
  topic: 'Bài viết',
  notifications: 'Thông báo',
  profile: 'Cá nhân',
  qr: 'Quét mã QR',
  privacy: 'Quyền riêng tư',
};

const bannerByKey = new Map(banners.map(banner => [banner.key, banner]));
const categoryByKey = new Map(categories.map(category => [category.key, category]));

function currentRoute() {
  return window.location.hash.slice(1);
}

function AppNavigation({ page, navigate, onScan }) {
  return (
    <nav className="tab-bar" aria-label="Điều hướng chính">
      {tabs.map(({ page: tab, label, icon }) => tab === 'qr' ? (
        <button key={tab} className="qr-toggle" aria-label={label} onClick={onScan}>
          <span className="tab-diamond" aria-hidden="true">
            <img src={diamondLogo} alt="" />
          </span>
        </button>
      ) : (
        <button key={tab} onClick={() => navigate(tab)} aria-current={page === tab ? 'page' : undefined}>
          <span className="tab-icon"><Icon name={icon} /></span>
          <span className="tab-label">{label}</span>
        </button>
      ))}
    </nav>
  );
}

function useResidentSession(active) {
  const inZalo = isZaloWebView();
  const [result, setResult] = useState(null);
  const [attempt, setAttempt] = useState(0);
  const status = !inZalo ? 'preview' : result?.attempt === attempt ? result.status : 'loading';

  useEffect(() => {
    if (!active || status !== 'loading') return;

    const controller = new AbortController();
    const timeout = setTimeout(() => {
      controller.abort();
      setResult({ attempt, status: 'failed' });
    }, 15000);

    verifyMiniAppSession(controller.signal)
      .then(() => { if (!controller.signal.aborted) setResult({ attempt, status: 'verified' }); })
      .catch(() => { if (!controller.signal.aborted) setResult({ attempt, status: 'failed' }); })
      .finally(() => clearTimeout(timeout));

    return () => {
      clearTimeout(timeout);
      controller.abort();
    };
  }, [active, attempt, status]);

  return {
    status,
    retry: () => setAttempt(value => value + 1),
  };
}

function App() {
  const [route, setRoute] = useState(currentRoute);
  const [member, setMember] = useState(null);
  const [qrError, setQrError] = useState('');
  const [qrContent, setQrContent] = useState('');
  const qrScan = useRef(null);
  const [path, query] = route.split('?', 2);
  const params = new URLSearchParams(query);
  const selector = path.match(/^topic\/([a-z0-9-]{1,60})$/)?.[1];
  const category = categoryByKey.get(path.match(/^category\/([a-z0-9-]{1,60})$/)?.[1] ?? selector);
  const page = category ? 'category' : selector ? 'topic' : path !== 'topic' && Object.hasOwn(titles, path) ? path : 'home';
  const session = useResidentSession(page === 'profile');
  const isFeed = ['forum', 'category', 'notifications'].includes(page);
  const feedCategory = page === 'notifications' ? 'management' : category?.key;
  const feedPath = category ? 'category/' + category.key : page;
  const requestedPage = Number(params.get('page'));
  const feedPage = Number.isInteger(requestedPage) && requestedPage > 0 && requestedPage <= 1000 ? requestedPage : 1;
  const from = params.get('from') ?? '';
  const fromFeed = /^(forum|notifications|category\/[a-z0-9-]{1,60})(\?page=[1-9][0-9]*)?$/.test(from);
  const back = page === 'topic' ? (fromFeed ? from : 'forum')
    : category && category.key !== 'management' ? 'forum' : 'home';
  const backLabel = back.startsWith('category/') ? 'Về chuyên mục'
    : back.startsWith('forum') ? 'Về diễn đàn'
      : back.startsWith('notifications') ? 'Về thông báo' : 'Về trang chủ';
  const section = (page === 'topic' ? back : feedPath).split('?')[0];
  const activeTab = section.startsWith('category/') && section !== 'category/management' ? 'forum' : section;
  const fallbackId = bannerByKey.get(selector)?.fallbackId;

  useEffect(() => {
    function onHistoryChange() {
      const next = currentRoute();
      if (qrScan.current?.route !== next) qrScan.current?.controller.abort();
      setRoute(next);
      setQrError('');
    }
    window.addEventListener('hashchange', onHistoryChange);
    return () => {
      window.removeEventListener('hashchange', onHistoryChange);
      qrScan.current?.controller.abort();
    };
  }, []);

  useEffect(() => {
    window.scrollTo(0, 0);
  }, [route]);

  function navigate(next) {
    setQrError('');
    if (next !== route) {
      qrScan.current?.controller.abort();
      setRoute(next);
      window.location.hash = next;
    }
  }

  function feedRoute(nextPage) {
    return feedPath + (nextPage > 1 ? '?page=' + nextPage : '');
  }

  function showTopic(id, source) {
    navigate('topic/' + id + (source ? '?' + new URLSearchParams({ from: source }) : ''));
  }

  function showCategory(key) {
    navigate('category/' + key);
  }

  async function scan() {
    const previous = qrScan.current;
    const startedAt = performance.now();
    if (previous && startedAt - previous.startedAt < 350) return;

    // Closing the native scanner may leave the SDK request pending.
    previous?.controller.abort();
    const controller = new AbortController();
    const request = { controller, startedAt, route: currentRoute() };
    qrScan.current = request;
    setQrError('');

    try {
      const content = await scanMiniAppQr(controller.signal);
      if (content && !controller.signal.aborted && currentRoute() === request.route) {
        setQrContent(content);
        navigate('qr');
      }
    } catch (error) {
      if (!controller.signal.aborted) setQrError(error.message);
    } finally {
      if (qrScan.current === request) qrScan.current = null;
    }
  }

  return (
    <div className="app-shell">
      {page === 'home' ? (
        <CommunityHome member={member} navigate={navigate} onTopic={showTopic}
          onCategory={showCategory} shortcuts={homeShortcuts} />
      ) : (
        <>
          <header className="inner-header">
            <button className="icon-button" aria-label={backLabel}
              onClick={() => navigate(back)}><Icon name="back" /></button>
            <h1>{category?.label ?? titles[page]}</h1>
            <span className="header-brand">Diamond A6</span>
          </header>
          <main className="inner-content" id="main-content">
            {page === 'profile' && <Profile session={session} member={member} setMember={setMember} />}
            {page === 'privacy' && (
              <section className="surface flow-card">
                <h2>Thông tin tài khoản Zalo</h2>
                <p>Mini App dùng mã định danh Zalo để xác thực hồ sơ cư dân. Bạn có thể đọc bài viết và thông báo công khai ngay trong ứng dụng.</p>
                <p>Khi được bạn cấp quyền, Mini App dùng tên và ảnh đại diện Zalo để hiển thị hồ sơ. Khi bạn chọn đồng bộ, hệ thống dùng tên và mã tài khoản nội bộ để chuẩn bị tài khoản Authentik.</p>
                <p>Khi bạn chọn quét QR, Zalo có thể yêu cầu quyền camera để đọc mã.</p>
                <button className="secondary-button" onClick={() => showCategory('management')}>
                  <Icon name="phone" />Liên hệ Ban Quản trị
                </button>
              </section>
            )}
            {page === 'qr' && (
              <section className="surface flow-card">
                {qrContent && <p className="qr-content">{qrContent}</p>}
                <button className="secondary-button" onClick={scan}>
                  <Icon name="qr" />{qrContent ? 'Quét mã khác' : 'Quét mã QR'}
                </button>
              </section>
            )}
            {isFeed && (
              <>
                {page === 'forum' && (
                  <>
                    <OpenForumButton />
                    <section className="forum-categories" aria-labelledby="forum-categories-title">
                      <div className="section-heading"><h2 id="forum-categories-title">Chuyên mục cộng đồng</h2></div>
                      <CategoryGrid onCategory={showCategory} />
                    </section>
                  </>
                )}
                <ForumFeed key={feedPath} categoryKey={feedCategory} page={feedPage}
                  headingLabel={page === 'notifications' ? 'Thông báo Ban Quản trị' : undefined}
                  onPage={nextPage => navigate(feedRoute(nextPage))}
                  onTopic={id => showTopic(id, feedRoute(feedPage))} />
              </>
            )}
            {page === 'topic' && <ForumTopic selector={selector} fallbackId={/^[1-9]\d{0,18}$/.test(fallbackId ?? '') ? fallbackId : undefined} />}
          </main>
        </>
      )}
      {qrError && <p className="service-notice" role="alert">{qrError}</p>}
      <AppNavigation page={activeTab} navigate={navigate} onScan={scan} />
    </div>
  );
}

createRoot(document.getElementById('app')).render(<App />);
