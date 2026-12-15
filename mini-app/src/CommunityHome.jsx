import { useEffect, useRef, useState } from 'react';

import { banners, categories, contentImageUrl, heroCopy, miniAppContentUrl } from './community';
import { AccountAvatar, Icon } from './icons';
import heroPhoto from './assets/ho-boi-diamond-alnata-plus-blue-sky.jpg';
import diamondIcon from './assets/miniapp-diamond-icon.webp';
import diamondWordmark from './assets/miniapp-diamond-wordmark.webp';

let heroIntroPlayed = false;

function Artwork({ source, fallback, className, fallbackClassName, ...props }) {
  const [failed, setFailed] = useState(null);
  const showSource = source && source !== failed;
  const imageClassName = !showSource && fallbackClassName ? `${className} ${fallbackClassName}` : className;
  const image = showSource ? source : fallback;
  return <img key={image} {...props} className={imageClassName} src={image}
    onError={showSource ? () => setFailed(source) : undefined} />;
}

export function CommunityHero({ member, onProfile, onTopic, content }) {
  const [playIntro] = useState(() => !heroIntroPlayed);
  const [failedLogo, setFailedLogo] = useState(null);
  const [contactNotice, setContactNotice] = useState(false);
  const contactId = content?.contact_topic_id;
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
        <Artwork className="hero-photo" fallbackClassName="hero-photo--pool"
          source={contentImageUrl(content?.image_url)} fallback={heroPhoto} alt="" fetchpriority="high" />
        {customLogo ? (
          <span className="brand-logo brand-logo--custom">
            <img src={logo} alt="Diamond Alnata Plus" onError={() => setFailedLogo(logo)} />
          </span>
        ) : (
          <span className="brand-logo brand-logo--original">
            <img className="brand-logo-gem" width="115" height="135" src={diamondIcon} alt="" />
            <img className="brand-logo-wordmark" width="308" height="110" src={diamondWordmark} alt="Diamond Alnata Plus" />
          </span>
        )}
        <p className="hero-motto">
          <span>{line1}</span>
          {line2 && <span>{line2}</span>}
        </p>
      </div>
      <div className="account-band">
        <button type="button" className="account-panel" onClick={onProfile}
          aria-label={member?.display_name ? 'Hồ sơ của ' + member.display_name : 'Hồ sơ cư dân'}
          aria-describedby={member?.display_name ? undefined : 'resident-profile-hint'}>
          <AccountAvatar member={member} />
          <span className="account-copy">
            <span className="account-name">{member?.display_name ?? 'Hồ sơ cư dân'}</span>
            {!member?.display_name && <span className="account-hint" id="resident-profile-hint">
              Dùng tên và ảnh Zalo cho hồ sơ diễn đàn. Số điện thoại tùy chọn để Ban Quản trị đối chiếu.
            </span>}
          </span>
          <span className="account-accent" aria-hidden="true"><Icon name="chevron" /></span>
        </button>
        <button type="button" className="hero-contact" aria-label="Liên hệ khẩn cấp"
          onClick={() => contactId ? onTopic(contactId) : setContactNotice(value => !value)}>
          <Icon name="phone" />
          Liên hệ
        </button>
        {contactNotice && !contactId && (
          <p className="contact-notice" role="status">Hiện chưa có thông tin liên hệ. Vui lòng thử lại sau.</p>
        )}
      </div>
    </header>
  );
}

const eventsBanner = banners.find(({ key }) => key === 'banner-events');
const featuredBanners = [eventsBanner, ...banners.filter((banner) => banner !== eventsBanner)];

function CommunityBanners({ onTopic, slides }) {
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
        <h2 id="banners-title">Sự kiện nổi bật</h2>
        <div className="banner-arrows">
          <button aria-label="Banner trước" onClick={() => selectBanner(active - 1)}><Icon name="chevron" /></button>
          <button aria-label="Banner tiếp theo" onClick={() => selectBanner(active + 1)}><Icon name="chevron" /></button>
        </div>
      </div>
      <div className="banner-frame">
        <div className="banner-track" ref={track} onScroll={updateActiveBanner}>
          {featuredBanners.map(({ key, title, heading, description, icon, image, position }) => {
            const custom = slides?.[key];
            const detail = custom?.description ?? description;
            return (
              <button className="banner-card" key={key} onClick={() => onTopic(custom?.topic_id ?? key)}>
                <Artwork source={contentImageUrl(custom?.image_url)} fallback={image} alt=""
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
        {featuredBanners.map(({ title, key }, index) => (
          <button key={key} aria-label={'Xem banner ' + (slides?.[key]?.title ?? title)}
            aria-current={index === active ? 'true' : undefined} onClick={() => selectBanner(index)} />
        ))}
      </div>
    </section>
  );
}

const promotedCategories = new Set(['operations', 'feedback', 'maintenance']);
const homeCategories = categories.filter(({ key }) => !promotedCategories.has(key));

export function CategoryGrid({ onCategory, items = categories }) {
  return (
    <div className="category-grid">
      {items.map(({ key, tone, label, icon }) => (
        <button className={'category-card tone-' + tone} key={key} onClick={() => onCategory(key)}>
          <span className="category-icon"><Icon name={icon} /></span><span>{label}</span>
        </button>
      ))}
    </div>
  );
}

export function CommunityHome({ member, navigate, onProfile, onTopic, onCategory, shortcuts }) {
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
      <CommunityHero member={member} onProfile={onProfile} onTopic={onTopic} content={content?.hero} />
      <main className="home-content" id="main-content">
        <nav className="quick-nav" aria-label="Dịch vụ cư dân">
          {shortcuts.map(({ page, icon, label }) => (
            <button key={page} onClick={() => navigate(page)}>
              <span className="quick-nav-icon"><Icon name={icon} /></span><span>{label}</span>
            </button>
          ))}
        </nav>

        <CommunityBanners onTopic={onTopic} slides={content?.slides} />

        <section className="categories" aria-labelledby="categories-title">
          <div className="section-heading">
            <h2 id="categories-title"><Icon name="grid" />Khám phá chuyên mục</h2>
            <button className="text-button view-all" onClick={() => navigate('forum')}>
              Xem tất cả <Icon name="chevron" />
            </button>
          </div>
          <CategoryGrid onCategory={onCategory} items={homeCategories} />
        </section>

        <button className="invitation" onClick={() => onTopic('93')}>
          <span className="invitation-icon"><Icon name="megaphone" /></span>
          <span className="invitation-copy">
            <strong>Lời mời từ Ban Quản trị</strong>
            <span>Đăng ký làm điều phối viên diễn đàn cư dân Diamond Alnata Plus.</span>
          </span>
          <Icon name="chevron" />
        </button>
      </main>
    </>
  );
}

