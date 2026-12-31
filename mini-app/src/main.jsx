import { useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { banners, visibleCategories } from './community';
import { ForumFeed, ForumTopic } from './Forum';
import { CategoryGrid, CommunityHome } from './CommunityHome';
import { Icon } from './icons';
import { isZaloWebView, scanMiniAppQr } from './miniapp-api';
import { Profile } from './Profile';
import { PermissionSheet } from './Sheet';
import { shouldPromptProfileConsent } from './profile-consent.mjs';
import { HelpdeskPage } from './helpdesk/Helpdesk';
import { withTicketApartment } from './helpdesk/catalog.mjs';
import { CampaignPopup } from './campaigns/Campaigns';
import { helpdeskRequest, campaignRequest } from './miniapp-api';
import { MiniCrmPage } from './minicrm/MiniCrm';
import { useCrmResource } from './minicrm/hooks';
import { parseCrmRoute, apartmentCardsRoute } from './minicrm/client.mjs';
import { useResidentSession } from './useResidentSession';
import { useMiniAppFeatures } from './useMiniAppFeatures';
import diamondLogo from './assets/Diamond-Alnata-Plus.png';

import '@fontsource/great-vibes/400.css';
import './style.css';

const myRequestsTitle = 'Yêu cầu của tôi';
const forumTitle = 'Diễn Đàn Diamond Alnata Plus';
const tabs = [
  { page: 'requests', label: myRequestsTitle, icon: 'eventTicket' },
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
  forum: forumTitle,
  topic: 'Bài viết',
  notifications: 'Thông báo',
  profile: 'Cá nhân',
  qr: 'Quét mã QR',
  privacy: 'Quyền riêng tư',
};

const bannerByKey = new Map(banners.map(banner => [banner.key, banner]));

function currentRoute() {
  return window.location.hash.slice(1);
}

function AppNavigation({ page, navigate, requestCount }) {
  return (
    <nav className="tab-bar" aria-label="Điều hướng chính">
      {tabs.map(({ page: tab, label, icon }) => { const count = tab === "requests" ? requestCount : 0; return tab === 'home' ? (
        <button key={tab} className="home-toggle" aria-label={label}
          aria-current={page === 'home' ? 'page' : undefined} onClick={() => navigate('home')}>
          <span className="tab-diamond" aria-hidden="true">
            <img src={diamondLogo} alt="" />
          </span>
        </button>
      ) : (
        <button key={tab} onClick={() => navigate(tab)} aria-current={page === tab ? 'page' : undefined}
          aria-label={count > 0 ? `${label}, ${count} yêu cầu chưa xử lý xong` : label}>
          <span className="tab-icon">
            <Icon name={icon} />
            {count > 0 && <span className="tab-count" aria-hidden="true">{count}</span>}
          </span>
          <span className="tab-label">{label}</span>
        </button>
      ); })}
    </nav>
  );
}

function App() {
  const [route, setRoute] = useState(currentRoute);
  const apartmentContext=useRef(null);
  const rememberApartment=useCallback(id=>{apartmentContext.current=/^[1-9]\d*$/.test(String(id??''))?String(id):null;},[]);
  const [calendar, setCalendar] = useState({});
  const [qrError, setQrError] = useState('');
  const [qrContent, setQrContent] = useState('');
  const qrScan = useRef(null);
  const [path, query] = route.split('?', 2);
  const params = new URLSearchParams(query);
  const session = useResidentSession();
  const { reviewCategoryEnabled } = useMiniAppFeatures();
  const categories = visibleCategories(reviewCategoryEnabled);
  const categoryByKey = new Map(categories.map(category => [category.key, category]));
  const selector = path.match(/^topic\/([a-z0-9-]{1,60})$/)?.[1];
  const category = categoryByKey.get(path.match(/^category\/([a-z0-9-]{1,60})$/)?.[1] ?? selector);
  const crmRoute = parseCrmRoute(path);
  const helpdeskTicket = /^requests\/([a-f0-9-]{36})$/.exec(path)?.[1];
  const businessTicket = /^requests\/business\/([1-9]\d*)$/.exec(path)?.[1];
  const legacyCardRequest=crmRoute?.section==='card-request';
  const reviewRouteDisabled = !reviewCategoryEnabled && (path === 'category/review'
    || (selector && /^category\/review(?:\?|$)/.test(params.get('from') ?? '')));
  const page = reviewRouteDisabled ? 'home' : helpdeskTicket || businessTicket || crmRoute?.section==='requests' ? 'requests' : legacyCardRequest ? 'service-requests' : crmRoute ? 'minicrm' : category ? 'category' : selector ? 'topic' : path !== 'topic' && Object.prototype.hasOwnProperty.call(titles, path) ? path : 'home';
  const [profilePromptDismissed,setProfilePromptDismissed] = useState(false);
  const showProfilePrompt = page === 'home' && !profilePromptDismissed && shouldPromptProfileConsent(session);
  useEffect(()=>{
    const reset=()=>{if(document.visibilityState==='hidden')apartmentContext.current=null;};
    document.addEventListener('visibilitychange',reset);
    return ()=>document.removeEventListener('visibilitychange',reset);
  },[]);
  // Campaign APIs validate the Zalo token independently. Do not wait for the slower forum profile reconciliation.
  const campaignBanners = useCrmResource('banners/summary', isZaloWebView(), campaignRequest);
  const helpdeskSummary = useCrmResource('summary', !['preview','loading'].includes(session.status), helpdeskRequest);
  const crmHome = useCrmResource('me', page === 'home' && !['preview','loading'].includes(session.status));
  const showMembers = crmHome.payload?.data?.system_active === true && (crmHome.payload.data.apartments?.length??0)>0;
  const shortcuts = showMembers ? [{page:'minicrm/members',icon:'user',label:'Thành viên'}, ...homeShortcuts.slice(1)] : homeShortcuts;
  const isFeed = ['forum', 'category', 'notifications', 'privacy'].includes(page);
  const feedCategory = ['notifications', 'privacy'].includes(page) ? page : category?.key;
  const hasCategory = Boolean(category || page === 'privacy');
  const feedPath = category ? 'category/' + category.key : page;
  const top = Boolean(feedCategory && params.get('sort') === 'top');
  const requestedSubcategory = params.get('subcategory');
  const subcategory = hasCategory && /^[1-9][0-9]{0,18}$/.test(requestedSubcategory ?? '') ? requestedSubcategory : null;
  const requestedPage = Number(params.get('page'));
  const feedPage = Number.isInteger(requestedPage) && requestedPage > 0 && requestedPage <= 1000 ? requestedPage : 1;
  const from = params.get('from') ?? '';
  const fromFeed = /^(forum|notifications|privacy|category\/[a-z0-9-]{1,60})(\?(sort=top&)?(subcategory=[1-9][0-9]{0,18}(&page=[1-9][0-9]*)?|page=[1-9][0-9]*|sort=top))?$/.test(from);
  const back = page==='service-requests'&&params.has('service') ? withTicketApartment('service-requests?new=1'+(params.get('tab')==='request'?'&tab=request':''),params.get('apartment_id')) : page==='service-requests'&&['lost','replacement'].includes(params.get('card_action'))&&/^[1-9]\d*$/.test(params.get('apartment_id')??'') ? apartmentCardsRoute(params.get('apartment_id')) : legacyCardRequest || (page==='service-requests'&&['resident','car','all'].includes(params.get('card_type'))) ? withTicketApartment('service-requests?new=1',legacyCardRequest?crmRoute.id:params.get('apartment_id')) : helpdeskTicket || businessTicket || (page==='service-requests' && params.get('new')==='1') ? 'requests' : page === 'minicrm' ? (crmRoute.section === 'requests' ? 'requests' : crmRoute.section === 'apartment' || (['verifications','cards'].includes(crmRoute.section) && crmRoute.id) ? 'minicrm' : crmRoute.section === 'members' ? 'home' : 'profile')
    : page === 'topic' ? (fromFeed ? from : 'forum')
    : page === 'profile' && /^topic\/[a-z0-9-]{1,60}(\?.*)?$/.test(from) ? from
      : subcategory ? feedPath : category && category.key !== 'management' ? 'forum' : 'home';
  const backLabel = back.startsWith('service-requests') ? 'Về dịch vụ' : back === 'requests' ? 'Về yêu cầu của tôi' : back.startsWith('minicrm') ? 'Về căn hộ của tôi' : back === 'profile' ? 'Về hồ sơ' : back.startsWith('category/') ? 'Về chuyên mục'
    : back.startsWith('forum') ? 'Về diễn đàn'
      : back.startsWith('notifications') ? 'Về thông báo'
        : back.startsWith('privacy') ? 'Về quyền riêng tư'
          : back.startsWith('topic/') ? 'Về bài viết' : 'Về trang chủ';
  const section = (page === 'topic' ? back : feedPath).split('?')[0];
  const memberSession = ['category/maintenance', 'category/management'].includes(section) ? session.status : undefined;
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
    const currentApartment=['apartment','cards'].includes(crmRoute?.section)?crmRoute.id:params.get('apartment_id');
    if (/^[1-9]\d*$/.test(String(currentApartment??''))) rememberApartment(currentApartment);
    // Landing on the request list defaults to all permitted apartments.
    // Explicit apartment links keep their filter; only creation inherits context.
    if (/^service-requests\?new=1(?:&|$)/.test(next)) next=withTicketApartment(next,apartmentContext.current);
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
    <div className={isZaloWebView() ? 'app-shell app-shell--zalo' : 'app-shell'} data-page={page}>
      {page !== 'home' && <div className="app-status-bar" aria-hidden="true" />}
      {page === 'home' ? (
        <CommunityHome member={session.member} navigate={navigate} onProfile={() => navigate('profile')} onTopic={showTopic}
          onCategory={showCategory} categories={categories} shortcuts={shortcuts} campaigns={campaignBanners.payload?.data} />
      ) : (
        <>
          <header className="inner-header">
            <button className="icon-button" aria-label={backLabel}
              onClick={() => navigate(back)}><Icon name="back" /></button>
          <h1>{legacyCardRequest ? 'Yêu cầu dịch vụ' : crmRoute ? (crmRoute.section === 'members' ? 'Thành viên' : crmRoute.section === 'cards' ? 'Thẻ căn hộ' : crmRoute.section === 'verifications' ? 'Xác minh căn hộ' : crmRoute.section === 'requests' ? 'Yêu cầu căn hộ' : crmRoute.section === 'voting' ? 'Biểu quyết' : 'Căn hộ của tôi') : category?.label ?? titles[page]}</h1>
          </header>
          <main className="inner-content" id="main-content">
            {page === 'profile' && <Profile session={session} navigate={navigate} />}
            {page === 'minicrm' && <MiniCrmPage route={crmRoute} apartmentFilter={params.get('apartment_id')} navigate={navigate} session={session} onApartmentContext={rememberApartment} />}
            {['service-requests','requests'].includes(page) && <HelpdeskPage key={route} page={page} ticket={helpdeskTicket} businessTicket={businessTicket} createNew={legacyCardRequest||params.get('new')==='1'} apartmentId={legacyCardRequest?crmRoute.id:params.get('apartment_id')} cardType={legacyCardRequest?'all':params.get('card_type')} cardAction={params.get('card_action')} cardId={params.get('card_id')} serviceKey={params.get('service')} initialTab={params.get('tab')} navigate={navigate} session={session} refreshSummary={helpdeskSummary.reload} />}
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
                    <CategoryGrid onCategory={showCategory} items={categories} />
                  </section>
                )}
                <ForumFeed key={feedRoute(1)} categoryKey={feedCategory} subcategory={subcategory} page={feedPage}
                  memberSession={memberSession} sessionStatus={session.status} calendar={calendar} onCalendarChange={setCalendar}
                  onSort={showTop => navigate(feedRoute(1, showTop))} top={top}
                  onSubcategory={hasCategory ? id => navigate(feedPath + '?subcategory=' + id) : undefined}
                  headingLabel={page === 'notifications' ? 'Thông báo' : page === 'privacy' ? 'Chính sách' : undefined}
                  onPage={nextPage => navigate(feedRoute(nextPage))}
                  onTopic={id => showTopic(id, feedRoute(feedPage))} />
              </>
            )}
            {page === 'privacy' && (
              <section className="surface flow-card">
                <h2>Thông tin tài khoản Zalo</h2>
                <p>Mini App dùng mã định danh Zalo để xác thực và liên kết tài khoản cư dân. Bạn có thể đọc bài viết và thông báo công khai ngay trong ứng dụng.</p>
                <p>Khi bạn xác thực hồ sơ diễn đàn, tên và ảnh đại diện Zalo sẽ hiển thị trên diễn đàn. Bạn có thể chọn cung cấp số điện thoại để Ban Quản trị đối chiếu hồ sơ. Số điện thoại chỉ hiển thị cho Ban Quản trị.</p>
                <p>Khi bạn chọn quét QR, Zalo có thể yêu cầu quyền camera để đọc mã.</p>
              </section>
            )}
            {page === 'topic' && (
              <ForumTopic selector={selector} fallbackId={/^[1-9]\d{0,18}$/.test(fallbackId ?? '') ? fallbackId : undefined}
                memberSession={memberSession} sessionStatus={session.status} reviewPreview={section === 'category/review'}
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
      {showProfilePrompt && <PermissionSheet
        onClose={()=>setProfilePromptDismissed(true)}
        onConfirm={sharePhone=>{setProfilePromptDismissed(true);session.syncProfile({sharePhone});}}
        userName={session.member?.display_name} userAvatar={session.member?.avatar}
        userPhone={session.member?.phone_masked} allowPhoneSharing={!session.member?.phone_verified}
      />}
      {page==='home' && profilePromptDismissed && (session.error || session.phoneNotice) && <p className="service-notice" role="status">{session.error || session.phoneNotice} <button type="button" className="secondary-button" onClick={()=>navigate('profile')}>Cá nhân</button></p>}
      <CampaignPopup enabled={isZaloWebView() && session.status!=='loading' && !showProfilePrompt && !session.saving} home={page==='home'} navigate={navigate} onTopic={showTopic}/>
      <AppNavigation page={activeTab} navigate={navigate} requestCount={helpdeskSummary.payload?.data?.open_count ?? 0} />
    </div>
  );
}

createRoot(document.getElementById('app')).render(<App />);
