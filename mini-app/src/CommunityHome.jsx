import { useEffect, useRef, useState } from 'react';

import { banners, categories, contentImageUrl, heroCopy, miniAppContentUrl } from './community';
import { AccountAvatar, Icon } from './icons';
import brandLogo from './assets/diamond-alnata-plus-miniapp-432x135.webp';
import poolPhoto from './assets/ho-boi-diamond-alnata-plus.jpg';

let heroIntroPlayed = false;

function Artwork({ source, fallback, ...props }) {
  const [failed, setFailed] = useState(null);
  return <img {...props} src={source && source !== failed ? source : fallback} onError={() => setFailed(source)} />;
}

export function CommunityHero({ member, onProfile, signingIn, content }) {
  const name = member?.display_name?.trim();
  const [playIntro] = useState(() => !heroIntroPlayed);
  const [failedLogo, setFailedLogo] = useState(null);
  const logo = contentImageUrl(content?.logo_url);
  const customLogo = logo && logo !== failedLogo;
  const line1 = content?.line1 ?? heroCopy.line1;
  const line2 = content?.line2 ?? heroCopy.line2;

  useEffect(() => {
    heroIntroPlayed = true;
  }, []);

  return (
    <header className={playIntro ? 'community-hero hero-intro' : 'community-hero'}>
      <div className="hero-scene">
        <Artwork className="hero-photo" source={contentImageUrl(content?.image_url)} fallback={poolPhoto} alt="" fetchpriority="high" />
        {customLogo ? (
          <span className="brand-logo brand-logo--custom">
            <img src={logo} alt="Diamond Alnata Plus" onError={() => setFailedLogo(logo)} />
          </span>
        ) : (
          <span className="brand-logo brand-logo--original">
            <img width="432" height="135" src={brandLogo} alt="Diamond Alnata Plus" />
            <img className="brand-logo-gem" width="432" height="135" src={brandLogo} alt="" />
          </span>
        )}
        <p className="hero-motto">
          <span>{line1}</span>
          {line2 && <span>{line2}</span>}
        </p>
      </div>
      <div className="account-band">
        <button type="button" className="account-panel" onClick={onProfile} disabled={signingIn}
          aria-busy={signingIn} aria-label={member ? (name ? 'Hồ sơ của ' + name : 'Hồ sơ cư dân') : 'Đăng nhập bằng Zalo'}>
          <AccountAvatar member={member} />
          <span className="account-copy">
            <span className="account-name">{name || 'Tài khoản cư dân'}</span>
            {!member && <span className="account-hint">{signingIn ? 'Đang xác minh…' : 'Đăng nhập bằng Zalo'}</span>}
          </span>
          <span className="account-accent" aria-hidden="true"><Icon name="chevron" /></span>
        </button>
      </div>
    </header>
  );
}

const eventsBanner = banners.find(({ destination }) => destination.topicKey === 'banner-events');
const featuredBanners = [eventsBanner, ...banners.filter((banner) => banner !== eventsBanner)];
const invitationDestination = banners.find(({ destination }) => destination.topicKey === 'banner-mod').destination;

function CommunityBanners({ onAccess, slides }) {
  const track = useRef(null);
  const [active, setActive] = useState(0);

  function selectBanner(index) {
    const next = (index + featuredBanners.length) % featuredBanners.length;
    track.current.scrollTo({ left: track.current.clientWidth * next });
  }

  function updateActiveBanner(event) {
    const { scrollLeft, clientWidth } = event.currentTarget;
    const index = Math.round(scrollLeft / clientWidth);
    setActive(Math.max(0, Math.min(featuredBanners.length - 1, index)));
  }

  return (
    <section className="community-banners" aria-labelledby="banners-title">
      <div className="section-heading">
        <h2 id="banners-title">Nổi bật</h2>
        <div className="banner-arrows">
          <button aria-label="Banner trước" onClick={() => selectBanner(active - 1)}><Icon name="chevron" /></button>
          <button aria-label="Banner tiếp theo" onClick={() => selectBanner(active + 1)}><Icon name="chevron" /></button>
        </div>
      </div>
      <div className="banner-frame">
        <div className="banner-track" ref={track} onScroll={updateActiveBanner}>
          {featuredBanners.map(({ title, heading, description, icon, image, position, destination }, index) => {
            const custom = slides?.[destination.topicKey];
            const detail = custom?.description ?? description;
            return (
              <button className="banner-card" key={destination.topicKey} onClick={() => onAccess(destination)}>
                <Artwork source={contentImageUrl(custom?.image_url)} fallback={image} alt="" loading={index === 0 ? 'eager' : 'lazy'}
                  style={{ objectPosition: position }} />
                <span className="banner-accent" aria-hidden="true" />
                <span className="banner-copy">
                  <span className="banner-badge"><span><Icon name={icon} /></span>{custom?.title ?? title}</span>
                  <strong>{custom?.heading ?? heading}</strong>
                  {detail && <span className="banner-description">{detail}</span>}
                  <span className="banner-link">Xem chi tiết <Icon name="arrow" /></span>
                </span>
              </button>
            );
          })}
        </div>
      </div>
      <div className="banner-pagination" aria-label="Chọn banner">
        {featuredBanners.map(({ title, destination: { topicKey } }, index) => (
          <button key={topicKey} aria-label={'Xem banner ' + (slides?.[topicKey]?.title ?? title)}
            aria-current={index === active ? 'true' : undefined} onClick={() => selectBanner(index)} />
        ))}
      </div>
    </section>
  );
}

const promotedCategories = new Set(['management', 'operations', 'feedback']);
const homeCategories = categories.filter(({ destination }) => !promotedCategories.has(destination.categoryKey));

export function CategoryGrid({ onAccess, items = categories }) {
  return (
    <div className="category-grid">
      {items.map(({ tone, label, icon, destination }) => (
        <button className={'category-card tone-' + tone} key={label} onClick={() => onAccess(destination)}>
          <span className="category-icon"><Icon name={icon} /></span><span>{label}</span>
        </button>
      ))}
    </div>
  );
}

export function CommunityHome({ member, navigate, onProfile, signingIn, onAccess, shortcuts, onShortcut }) {
  const [content, setContent] = useState(null);

  useEffect(() => {
    if (!miniAppContentUrl) return undefined;
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 8000);
    fetch(miniAppContentUrl, { signal: controller.signal, credentials: 'omit', headers: { Accept: 'application/json' } })
      .then(response => response.ok ? response.json() : null)
      .then(data => { if (!controller.signal.aborted) setContent(data); })
      .catch(() => {})
      .finally(() => clearTimeout(timer));

    return () => {
      clearTimeout(timer);
      controller.abort();
    };
  }, []);

  return (
    <>
      <CommunityHero member={member} onProfile={onProfile} signingIn={signingIn} content={content?.hero} />
      <main className="home-content" id="main-content">
        <nav className="quick-nav" aria-label="Dịch vụ cư dân">
          {shortcuts.map(({ id, icon, label, categoryKey }) => (
            <button key={id} onClick={() => onShortcut(categoryKey)}>
              <span className="quick-nav-icon"><Icon name={icon} /></span><span>{label}</span>
            </button>
          ))}
        </nav>

        <CommunityBanners onAccess={onAccess} slides={content?.slides} />

        <section className="categories" aria-labelledby="categories-title">
          <div className="section-heading">
            <h2 id="categories-title"><Icon name="grid" />Khám phá chuyên mục</h2>
            <button className="text-button view-all" onClick={() => navigate('forum')}>
              Xem tất cả <Icon name="chevron" />
            </button>
          </div>
          <CategoryGrid onAccess={onAccess} items={homeCategories} />
        </section>

        <button className="invitation" onClick={() => onAccess(invitationDestination)}>
          <span className="invitation-icon"><Icon name="megaphone" /></span>
          <span className="invitation-copy">
            <strong>Lời mời từ Ban Quản trị</strong>
            <span>Diamond A6 mời cư dân cùng phụ trách các nhóm và hoạt động cộng đồng. Hãy bình luận tên chủ đề và một ý tưởng muốn thử, hoặc nhắn riêng cho Ban Quản trị để trao đổi.</span>
          </span>
          <Icon name="chevron" />
        </button>
      </main>
    </>
  );
}

