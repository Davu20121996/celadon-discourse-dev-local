import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { banners, canOpenDestination, categories, destinations } from './community';
import { ForumFeed, ForumTopic } from './Forum';
import { CategoryGrid, CommunityHome } from './CommunityHome';
import { Icon } from './icons';
import { openMiniAppService, openService, refreshMiniAppMember, scanMiniAppQr } from './miniapp-api';
import { Profile } from './Profile';
import diamondLogo from './assets/Diamond-Alnata-Plus.png';

import './style.css';

const tabs = [
  { page: 'contact', label: 'Liên hệ', icon: 'phone' },
  { page: 'forum', label: 'Diễn đàn', icon: 'message' },
  { page: 'qr', label: 'Quét mã QR' },
  { page: 'notifications', label: 'Thông báo', icon: 'bell' },
  { page: 'privacy', label: 'Quyền riêng tư', icon: 'shield' },
];

const homeShortcuts = [
  { id: 'request', icon: 'support', label: 'Yêu cầu dịch vụ' },
  { id: 'incident', icon: 'incident', label: 'Thông báo sự cố' },
  { id: 'operations', icon: 'report', label: 'Báo cáo vận hành', topicKey: 'operations' },
  { id: 'feedback', icon: 'suggestion', label: 'Góp ý' },
  { id: 'contact', icon: 'phone', label: 'Liên hệ', topicKey: 'management' },
];

const pages = {
  forum: { title: 'Diễn đàn' },
  topic: { title: 'Bài viết' },
  post: { title: 'Bài viết', heading: 'Bắt đầu một chủ đề', description: 'Mở trình soạn thảo trên diễn đàn để chia sẻ với hàng xóm.' },
  mod: { title: 'Làm Mod', heading: 'Cùng xây dựng cộng đồng', description: 'Chọn một chủ đề bạn muốn phụ trách và chia sẻ một ý tưởng hoạt động. Ban Quản trị sẽ trao đổi với bạn trên diễn đàn.' },
  feedback: { title: 'Góp ý', heading: 'Góp ý và hỗ trợ cư dân', description: 'Mở cổng hỗ trợ để gửi yêu cầu hoặc theo dõi phản hồi từ Ban Quản trị.' },
  notifications: { title: 'Thông báo', heading: 'Thông báo từ diễn đàn', description: 'Xem phản hồi, lời nhắc tên và các cập nhật dành cho bạn trên diễn đàn.' },
  profile: { title: 'Cá nhân' },
  qr: { title: 'Quét mã QR' },
  privacy: { title: 'Quyền riêng tư' },
};

const topicDestinations = new Map([...categories, ...banners].map(({ destination }) => [destination.topicKey, destination]));

function currentRoute() {
  return window.location.hash.slice(1);
}

function topicId(path) {
  return path?.match(/^\x2ft\x2f([1-9][0-9]{0,18})$/)?.[1];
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

function qrHttpsUrl(content) {
  try {
    const url = new URL(content);
    return url.protocol === 'https:' && !url.username && !url.password ? url.href : null;
  } catch {
    return null;
  }
}


function App() {
  const [route, setRoute] = useState(currentRoute);
  const selector = route.match(/^topic\/([a-z0-9-]{1,60})$/)?.[1];
  const page = selector ? 'topic' : route !== 'topic' && Object.hasOwn(pages, route) ? route : 'home';
  const mappedTopic = topicDestinations.get(selector);
  const back = page === 'topic' && selector !== 'management' ? 'forum' : 'home';
  const activeTab = page === 'topic' ? (selector === 'management' ? 'contact' : 'forum') : page;
  const [member, setMember] = useState(null);
  const [destination, setDestination] = useState(null);
  const [serviceError, setServiceError] = useState('');
  const [openingService, setOpeningService] = useState(false);
  const [signingIn, setSigningIn] = useState(false);
  const [qrContent, setQrContent] = useState('');
  const opening = useRef(false);
  const qrScan = useRef(null);

  useEffect(() => {
    function onHistoryChange() {
      const next = currentRoute();
      if (qrScan.current?.route !== next) qrScan.current?.controller.abort();
      setRoute(next);
      setServiceError('');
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

  function navigate(next, target = null) {
    setServiceError('');
    setDestination(target);
    if (next !== route) {
      setRoute(next);
      window.location.hash = next;
    }
  }

  function showTopic(id) {
    navigate('topic/' + id);
  }

  function openTopic(target) {
    const id = target.topicKey || topicId(target.discoursePath);
    if (id) showTopic(id);
    else requestAccess(target);
  }

  function openShortcut(topicKey) {
    const target = topicDestinations.get(topicKey);
    if (target) openTopic(target);
    else void requestAccess(destinations.feedback);
  }

  async function scan() {
    const previous = qrScan.current;
    const startedAt = performance.now();
    if (opening.current || (previous && startedAt - previous.startedAt < 350)) return;

    // Closing the native scanner may leave the SDK request pending.
    previous?.controller.abort();
    const controller = new AbortController();
    const request = { controller, startedAt, route: currentRoute() };
    qrScan.current = request;
    setServiceError('');

    try {
      const content = await scanMiniAppQr(controller.signal);
      if (content && !controller.signal.aborted && currentRoute() === request.route) {
        setQrContent(content);
        navigate('qr');
      }
    } catch (error) {
      if (!controller.signal.aborted) setServiceError(error.message);
    } finally {
      if (qrScan.current === request) qrScan.current = null;
    }
  }

  async function openQrLink(url) {
    setServiceError('');
    try {
      await openService(url, 'bottomSheet');
    } catch {
      setServiceError('Chưa mở được liên kết từ mã QR. Hãy thử lại.');
    }
  }

  function selectPage(next) {
    if (next === 'contact') {
      openShortcut('management');
      return;
    }
    const target = destinations[next];
    if (target && next !== 'forum') {
      void requestAccess(target);
    } else {
      navigate(next);
    }
  }

  async function openAccount() {
    if (member) {
      navigate('profile');
      return;
    }
    if (opening.current) return;

    opening.current = true;
    setSigningIn(true);
    setServiceError('');
    try {
      await refreshMiniAppMember(setMember, true);
    } catch (error) {
      setServiceError(error instanceof Error ? error.message : 'Chưa xác minh được tài khoản Zalo.');
    } finally {
      setSigningIn(false);
      opening.current = false;
    }
  }

  async function requestAccess(target, account = member) {
    if (opening.current) return;
    if (!canOpenDestination(account, target)) {
      navigate('profile', target);
      return;
    }
    opening.current = true;
    setOpeningService(true);
    setServiceError('');
    try {
      await openMiniAppService(target);
    } catch (error) {
      setServiceError(error instanceof Error ? error.message : 'Chưa mở được ' + target.service + '. Hãy thử lại.');
    } finally {
      setOpeningService(false);
      opening.current = false;
    }
  }

  const current = pages[page];
  const qrUrl = page === 'qr' && qrContent ? qrHttpsUrl(qrContent) : null;
  const topicTarget = mappedTopic || {
    ...destinations.forum,
    discoursePath: /^[1-9][0-9]{0,18}$/.test(selector) ? '/t/' + selector : destinations.forum.discoursePath,
  };
  return (
    <div className="app-shell">
      {page === 'home' ? (
        <CommunityHome member={member} navigate={selectPage} onProfile={openAccount}
          signingIn={signingIn} onAccess={openTopic} shortcuts={homeShortcuts} onShortcut={openShortcut} />
      ) : (
        <>
          <header className="inner-header">
            <button className="icon-button" aria-label={back === 'forum' ? 'Về diễn đàn' : 'Về trang chủ'}
              onClick={() => navigate(back)}><Icon name="back" /></button>
            <h1>{current.title}</h1>
            <span className="header-brand">Diamond A6</span>
          </header>
          <main className="inner-content" id="main-content">
            {page === 'profile' ? (
              <Profile member={member} setMember={setMember} destination={destination} onAccess={requestAccess} />
            ) : page === 'privacy' ? (
              <section className="surface flow-card">
                <h2>Thông tin tài khoản Zalo</h2>
                <p>Khi bạn đồng ý đăng nhập bằng Zalo, Mini App dùng thông tin tài khoản để xác minh danh tính và hiển thị tên, ảnh đại diện của bạn.</p>
                <button className="secondary-button" onClick={() => selectPage('contact')}>
                  <Icon name="phone" />Liên hệ Ban Quản trị
                </button>
              </section>
            ) : page === 'qr' ? (
              <section className="surface flow-card">
                {qrContent && <p className="qr-content">{qrContent}</p>}
                {qrUrl && <button className="primary-button" onClick={() => openQrLink(qrUrl)}>Mở liên kết<Icon name="arrow" /></button>}
                <button className="secondary-button" onClick={scan}>
                  <Icon name="qr" />{qrContent ? 'Quét mã khác' : 'Quét mã QR'}
                </button>
              </section>
            ) : page === 'forum' ? (
              <>
                <ForumFeed onTopic={showTopic} onCompose={() => requestAccess(destinations.post)}
                  onOpen={() => requestAccess(destinations.forum)} />
                <section className="forum-categories" aria-labelledby="forum-categories-title">
                  <div className="section-heading"><h2 id="forum-categories-title">Chuyên mục cộng đồng</h2></div>
                  <CategoryGrid onAccess={openTopic} />
                </section>
              </>
            ) : page === 'topic' ? (
              <ForumTopic selector={selector} fallbackId={mappedTopic && topicId(mappedTopic.discoursePath)}
                onOpen={() => requestAccess(topicTarget)} />
            ) : (
              <section className="surface flow-card">
                <span className="surface-icon"><Icon name={destinations[page].icon} /></span>
                <h2>{current.heading}</h2>
                <p>{current.description}</p>
                <button className="primary-button" onClick={() => requestAccess(destinations[page])}>
                  {destinations[page].label}<Icon name="arrow" />
                </button>
              </section>
            )}
          </main>
        </>
      )}
      {serviceError && <p className="service-notice" role="alert">{serviceError}</p>}
      {openingService && <div className="service-loading" role="status" aria-label="Đang mở dịch vụ" />}
      <AppNavigation page={activeTab} navigate={selectPage} onScan={scan} />
    </div>
  );
}

createRoot(document.getElementById('app')).render(<App />);

