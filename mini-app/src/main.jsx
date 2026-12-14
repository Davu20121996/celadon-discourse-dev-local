import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { banners, categories } from './community';
import { ForumFeed, ForumTopic } from './Forum';
import { CategoryGrid, CommunityHome } from './CommunityHome';
import { Icon } from './icons';
import { isZaloWebView, scanMiniAppQr } from './miniapp-api';
import { Profile } from './Profile';
import { useResidentSession } from './useResidentSession';
import diamondLogo from './assets/Diamond-Alnata-Plus.png';

import '@fontsource/great-vibes/400.css';
import './style.css';

const myRequestsTitle = 'Yêu cầu của tôi';
const openRequestExamples = [
  { title: 'Kiểm tra đèn hành lang tầng 5', status: 'Đang xử lý' },
  { title: 'Vệ sinh khu vực hồ bơi', status: 'Đã tiếp nhận' },
  { title: 'Kiểm tra cửa ra vào sảnh', status: 'Chờ tiếp nhận' },
];

const tabs = [
  { page: 'requests', label: myRequestsTitle, icon: 'eventTicket', count: openRequestExamples.length },
  { page: 'forum', label: 'Diễn đàn', icon: 'message' },
  { page: 'home', label: 'Trang chủ', icon: 'home' },
  { page: 'notifications', label: 'Thông báo', icon: 'bell' },
  { page: 'privacy', label: 'Quyền riêng tư', icon: 'shield' },
];

const homeShortcuts = [
  { page: 'notifications', icon: 'bell', label: 'Thông báo' },
  { page: 'service-requests', icon: 'serviceRequest', label: 'Yêu cầu dịch vụ' },
  { page: 'category/operations', icon: 'report', label: 'Báo cáo vận hành' },
  { page: 'category/feedback', icon: 'suggestion', label: 'Góp ý' },
  { page: 'category/maintenance', icon: 'calendar', label: 'Lịch Bảo trì/Diễn tập' },
];

const titles = {
  'service-requests': 'Yêu cầu dịch vụ',
  requests: myRequestsTitle,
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

function AppNavigation({ page, navigate }) {
  return (
    <nav className="tab-bar" aria-label="Điều hướng chính">
      {tabs.map(({ page: tab, label, icon, count }) => tab === 'home' ? (
        <button key={tab} className="home-toggle" aria-label={label}
          aria-current={page === 'home' ? 'page' : undefined} onClick={() => navigate('home')}>
          <span className="tab-diamond" aria-hidden="true">
            <img src={diamondLogo} alt="" />
          </span>
        </button>
      ) : (
        <button key={tab} onClick={() => navigate(tab)} aria-current={page === tab ? 'page' : undefined}
          aria-label={count > 0 ? `${label}, ${count} yêu cầu chưa xử lý xong` : undefined}>
          <span className="tab-icon">
            <Icon name={icon} />
            {count > 0 && <span className="tab-count" aria-hidden="true">{count}</span>}
          </span>
          <span className="tab-label">{label}</span>
        </button>
      ))}
    </nav>
  );
}

function MyRequests() {
  return (
    <section className="surface flow-card" aria-labelledby="open-requests-title">
      <h2 id="open-requests-title">{openRequestExamples.length} yêu cầu chưa xử lý xong</h2>
      <p>Dữ liệu mẫu</p>
      <ul className="request-list">
        {openRequestExamples.map(({ title, status }) => (
          <li key={title}>
            <strong>{title}</strong>
            <span>{status}</span>
          </li>
        ))}
      </ul>
    </section>
  );
}

function App() {
  const [route, setRoute] = useState(currentRoute);
  const [qrError, setQrError] = useState('');
  const [qrContent, setQrContent] = useState('');
  const qrScan = useRef(null);
  const [path, query] = route.split('?', 2);
  const params = new URLSearchParams(query);
  const selector = path.match(/^topic\/([a-z0-9-]{1,60})$/)?.[1];
  const category = categoryByKey.get(path.match(/^category\/([a-z0-9-]{1,60})$/)?.[1] ?? selector);
  const page = category ? 'category' : selector ? 'topic' : path !== 'topic' && Object.hasOwn(titles, path) ? path : 'home';
  const session = useResidentSession();
  const isFeed = ['forum', 'category', 'notifications'].includes(page);
  const feedCategory = page === 'notifications' ? 'notifications' : category?.key;
  const feedPath = category ? 'category/' + category.key : page;
  const top = Boolean(feedCategory && params.get('sort') === 'top');
  const requestedSubcategory = params.get('subcategory');
  const subcategory = category && /^[1-9][0-9]{0,18}$/.test(requestedSubcategory ?? '') ? requestedSubcategory : null;
  const requestedPage = Number(params.get('page'));
  const feedPage = Number.isInteger(requestedPage) && requestedPage > 0 && requestedPage <= 1000 ? requestedPage : 1;
  const from = params.get('from') ?? '';
  const fromFeed = /^(forum|notifications|category\/[a-z0-9-]{1,60})(\?(sort=top&)?(subcategory=[1-9][0-9]{0,18}(&page=[1-9][0-9]*)?|page=[1-9][0-9]*|sort=top))?$/.test(from);
  const back = page === 'topic' ? (fromFeed ? from : 'forum')
    : page === 'profile' && /^topic\/[a-z0-9-]{1,60}(\?.*)?$/.test(from) ? from
      : subcategory ? feedPath : category && category.key !== 'management' ? 'forum' : 'home';
  const backLabel = back.startsWith('category/') ? 'Về chuyên mục'
    : back.startsWith('forum') ? 'Về diễn đàn'
      : back.startsWith('notifications') ? 'Về thông báo'
        : back.startsWith('topic/') ? 'Về bài viết' : 'Về trang chủ';
  const section = (page === 'topic' ? back : feedPath).split('?')[0];
  const activeTab = section.startsWith('category/') && section !== 'category/management' ? 'forum' : section;
  const fallbackId = bannerByKey.get(selector)?.fallbackId;
  const isHome = page === 'home';

  useEffect(() => {
    if (isHome) return;
    const theme = document.querySelector('meta[name="theme-color"]');
    const original = theme?.content ?? '#eadcf1';
    const color = '#300a40';
    if (theme) theme.content = color;
    // Keep the Zalo status bar transparent over the page artwork.
    let active = true;
    const sdk = isZaloWebView() ? import('zmp-sdk') : null;
    sdk?.then(({ setNavigationBarColor }) => {
      if (active) return setNavigationBarColor({ color, textColor: 'white' });
    }).catch(() => {});
    return () => {
      active = false;
      if (theme) theme.content = original;
      sdk?.then(({ setNavigationBarColor }) =>
        setNavigationBarColor({ color: original, textColor: 'black' })
      ).catch(() => {});
    };
  }, [isHome]);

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

  function feedRoute(nextPage, showTop = top) {
    const feedParams = new URLSearchParams();
    if (showTop) feedParams.set('sort', 'top');
    if (subcategory) feedParams.set('subcategory', subcategory);
    if (nextPage > 1) feedParams.set('page', String(nextPage));
    const query = feedParams.toString();
    return feedPath + (query ? '?' + query : '');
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
    <div className={isZaloWebView() ? 'app-shell app-shell--zalo' : 'app-shell'}>
      {page !== 'home' && <div className="app-status-bar" aria-hidden="true" />}
      {page === 'home' ? (
        <CommunityHome member={session.member} navigate={navigate} onProfile={() => navigate('profile')} onTopic={showTopic}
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
            {page === 'profile' && <Profile session={session} />}
            {page === 'service-requests' && (
              <section className="surface flow-card">
                <h2>Coming soon</h2>
                <p>Tính năng gửi yêu cầu dịch vụ sẽ sớm ra mắt.</p>
              </section>
            )}
            {page === 'requests' && <MyRequests />}
            {page === 'privacy' && (
              <section className="surface flow-card">
                <h2>Thông tin tài khoản Zalo</h2>
                <p>Mini App dùng mã định danh Zalo để xác thực và liên kết tài khoản cư dân. Bạn có thể đọc bài viết và thông báo công khai ngay trong ứng dụng.</p>
                <p>Khi bạn xác thực hồ sơ diễn đàn, tên và ảnh đại diện Zalo sẽ hiển thị trên diễn đàn. Bạn có thể chọn cung cấp số điện thoại để Ban Quản trị đối chiếu hồ sơ. Số điện thoại chỉ hiển thị cho Ban Quản trị.</p>
                <p>Khi bạn chọn quét QR, Zalo có thể yêu cầu quyền camera để đọc mã.</p>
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
                  <section className="forum-categories" aria-labelledby="forum-categories-title">
                    <div className="section-heading"><h2 id="forum-categories-title">Chuyên mục cộng đồng</h2></div>
                    <CategoryGrid onCategory={showCategory} />
                  </section>
                )}
                <ForumFeed key={feedRoute(1)} categoryKey={feedCategory} subcategory={subcategory} page={feedPage}
                  onSort={showTop => navigate(feedRoute(1, showTop))} top={top}
                  onSubcategory={category ? id => navigate(feedPath + '?subcategory=' + id) : undefined}
                  headingLabel={page === 'notifications' ? 'Thông báo' : undefined}
                  onPage={nextPage => navigate(feedRoute(nextPage))}
                  onTopic={id => showTopic(id, feedRoute(feedPage))} />
              </>
            )}
            {page === 'topic' && (
              <ForumTopic selector={selector} fallbackId={/^[1-9]\d{0,18}$/.test(fallbackId ?? '') ? fallbackId : undefined}
                onEnrollmentChanged={session.updateForumEnrollment} member={session.member} />
            )}
          </main>
        </>
      )}
      {qrError && <p className="service-notice" role="alert">{qrError}</p>}
      {session.showSyncNotice && <div className="forum-sync-toast" role="status">
        <span className="forum-sync-toast__icon" aria-hidden="true"><Icon name="check" /></span>
        <div><strong>Đã cập nhật thông tin</strong><p>Hồ sơ của bạn đã đồng bộ với diễn đàn.</p></div>
      </div>}
      <AppNavigation page={activeTab} navigate={navigate} />
    </div>
  );
}

createRoot(document.getElementById('app')).render(<App />);
