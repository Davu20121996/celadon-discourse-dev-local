import { useState } from 'react';

export function AccountAvatar({ member, fallbackImage }) {
  const [failedImage, setFailedImage] = useState('');
  const avatar = member?.avatar || fallbackImage;
  const initials = member?.display_name?.trim().split(/\s+/).slice(-2)
    .map(word => Array.from(word)[0]).join('').toLocaleUpperCase('vi');

  return (
    <span className="account-avatar" aria-hidden="true">
      {avatar && avatar !== failedImage ? (
        <img src={avatar} alt="" referrerPolicy="no-referrer" onError={() => setFailedImage(avatar)} />
      ) : initials || <Icon name="user" />}
    </span>
  );
}

const shapes = {
  photo: <><rect x="3" y="3" width="18" height="18" rx="4"/><circle cx="9" cy="9" r="2"/><path d="m5 20 9-9 7 7"/></>,
  smile: <><circle cx="12" cy="12" r="9"/><path d="M8 14a4.8 4.8 0 0 0 8 0M9 9h.1m5.8 0h.1" /></>,
  mention: <><circle cx="12" cy="12" r="4"/><path d="M16 8v5a2.5 2.5 0 0 0 5 0v-1a9 9 0 1 0-4.5 7.8"/></>,
  send: <><path d="M21 3 3 10.5l7.5 3L14 21l7-18Z"/><path d="M10.5 13.5 21 3"/></>,
  heart: <path d="M20.5 9c0 4.5-8.5 10-8.5 10S3.5 13.5 3.5 9a4.5 4.5 0 0 1 8.5-2 4.5 4.5 0 0 1 8.5 2Z" />,
  reply: <><path d="m9 5-6 6 6 6"/><path d="M3 11h10a7 7 0 0 1 7 7v1"/></>,
  parking: <><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M9 17V7h4a3 3 0 0 1 0 6H9"/></>,
  residentCard: <><rect x="3" y="5" width="18" height="14" rx="3"/><circle cx="8" cy="10" r="2"/><path d="M5 15a3 3 0 0 1 6 0m3-5h4m-4 4h4"/></>,
  carCard: <><rect x="2.5" y="4" width="19" height="16" rx="3"/><path d="m6 12 1.5-3h9l1.5 3v4H6zm0 0h12M8 16v1m8-1v1m-8-3h1m6 0h1"/></>,
  home: <><path d="m3 10 9-7 9 7M5 9.5V21h4v-6h6v6h4V9.5"/><path d="M16 5V3h3v4"/></>,
  chat: <><path d="M13 10c0 3-2.5 5-5.5 5-.7 0-1.4-.1-2-.3L2 16l1-3.4A4.8 4.8 0 0 1 2 10c0-2.8 2.5-5 5.5-5S13 7.2 13 10Z"/><path d="M14.5 8.6C18 8.1 22 10 22 13.7c0 1.1-.4 2.1-1 2.9l1 3.4-3.6-1.3a7 7 0 0 1-2 .3c-2.3 0-4.2-1.2-5-2.7"/><path d="M6 10h3"/></>,
  moderator: <><circle cx="9" cy="6" r="3"/><path d="M2.5 20v-2a5 5 0 0 1 5-5H10m-7.5 7H10"/><path d="m16 12 1.4.4 1.3-.7 1.4 1.4-.7 1.3.4 1.4 1.4.5v2l-1.4.5-.4 1.4.7 1.3-1.4 1.4-1.3-.7-1.4.4-.5 1.4h-2l-.5-1.4-1.4-.4-1.3.7-1.4-1.4.7-1.3-.4-1.4-1.4-.5v-2l1.4-.5.4-1.4-.7-1.3 1.4-1.4 1.3.7 1.4-.4.5-1.4h2Z" transform="translate(3 2) scale(.82)"/><circle cx="14.9" cy="16.7" r="1.65"/></>,
  edit: <><path d="m14 6 4 4M3 21l4.8-1 13-13a1.4 1.4 0 0 0 0-2l-1.8-1.8a1.4 1.4 0 0 0-2 0l-13 13L3 21Z"/><path d="M13 21h8"/></>,
  layers: <><path d="m12 2 10 5-10 5L2 7l10-5ZM2 12l10 5 10-5M2 17l10 5 10-5"/></>,
  activityCalendar: <><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18M12 12l1 2 2.3.4-1.7 1.6.4 2.3-2-1.1-2 1.1.4-2.3-1.7-1.6L11 14z"/></>,
  serviceRequest: <><rect x="5" y="4" width="14" height="17" rx="2"/><rect x="9" y="2" width="6" height="4" rx="1"/><path d="M9 13h6m-3-3v6"/></>,
  calendar: <><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M7 3v4m10-4v4M3 10h18"/></>,
  lawBook: <><path d="M12 6.5C9.5 4.2 6 3.9 3 5.1v13.4c3-1.2 6.5-.9 9 1.4 2.5-2.3 6-2.6 9-1.4V5.1c-3-1.2-6.5-.9-9 1.4V20" /><path d="M6 8.5c1.4-.3 2.6-.1 3.8.5m-3.8 3c1.4-.3 2.6-.1 3.8.5m4.5-3.5c1.2-.6 2.4-.8 3.7-.5m-3.7 4c1.2-.6 2.4-.8 3.7-.5" /></>,
  meeting: <><circle cx="12" cy="5.5" r="2.5" /><path d="M8 11c.7-1.3 2.1-2 4-2s3.3.7 4 2M5 12h14v3H5zm2 3 1.5 6h7l1.5-6m-5 2v2" /></>,
  management: <><rect x="4" y="5" width="16" height="14" rx="2.5" /><path d="M4 10h16M8 7.5h.1m3 0h.1M8 14h4m-4 2.5h3m3.5-1.5 1.5 1.5 2.5-3" /></>,
  report: <><path d="M5 3.5h10l4 4V20a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1zM15 3.5v4h4M9 17v-3m3 3v-5m3 5v-3" /></>,
  suggestion: <><path d="M8 16.5H6a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-5l-5 3.5zM8 8.5h8M8 12h5" /></>,
  eventTicket: <><path d="M4 6h16v3a3 3 0 0 0 0 6v3H4v-3a3 3 0 0 0 0-6zM14 8.5v1m0 2v1m0 2v1M8 11h2m-2 2h2" /></>,
  expertBadge: <><path d="m12 3 2.5 1.5 2.9.4.6 2.9 1.5 2.4-1.5 2.5-.6 2.9-2.9.4L12 17.5 9.5 16l-2.9-.4-.6-2.9-1.5-2.5L6 7.8l.6-2.9 2.9-.4zM9 10.5l2 2 4-4M8 16l-1.5 5 3.5-1.5 2 2 1-4.5m3-1 1.5 5-3-1.2" /></>,
  club: <><circle cx="12" cy="6.5" r="3.1" /><circle cx="7.5" cy="14" r="3.1" /><circle cx="16.5" cy="14" r="3.1" /><path d="M6 20h12" /></>,
  kite: <><path d="m12 3 6.5 6.5L12 17l-6.5-7.5zM12 3v14M5.5 9.5h13M12 17c.5 1.3 2.4 1.4 2.4 2.6 0 .8-.6 1.3-1.5 1.4m1-2.8 2-.6m-2.3 1.4-.1 1.4" /></>,
  shoppingBag: <><path d="M6 8h12l1.5 12h-15zM9 9V6a3 3 0 0 1 6 0v3m-5 5a2 2 0 0 0 4 0" /></>,
  tender: <><path d="M9 5H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-3"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="m7.5 14 2.5 2.5 6-6"/></>,
  offerTag: <><path d="M3 4h8l10 10-7 7L3 10V4Z"/><path d="M7 7h.01M10.5 15.5l5-5m-4.5 1h.01m4 3h.01"/></>,
  sponsorship: <><path d="m12 12.2-4.2-4.1a2.6 2.6 0 0 1 3.7-3.7l.5.5.5-.5a2.6 2.6 0 0 1 3.7 3.7L12 12.2Z"/><path d="M3 14.5h3l2.5 2h3a1.4 1.4 0 0 0 0-2.8H10m2.8 2.2 5.5-2.2a1.4 1.4 0 0 1 1.4 2.4l-6.4 4H8L5.5 18H3"/></>,
  grid: <><rect x="3" y="3" width="7.5" height="7.5" rx="1.6"/><rect x="13.5" y="3" width="7.5" height="7.5" rx="1.6"/><rect x="3" y="13.5" width="7.5" height="7.5" rx="1.6"/><rect x="13.5" y="13.5" width="7.5" height="7.5" rx="1.6"/></>,
  flag: <path d="M4 22V3m0 1c5-4 10 4 16 0v11c-6 4-11-4-16 0"/>,
  megaphone: <><path d="M3 11a2 2 0 0 1 2-2h4l9-5v15l-9-5H5a2 2 0 0 1-2-2v-1Zm5 3 2 6H7l-2-6m16-6 2-2m-2 6h2m-2 4 2 2"/></>,
  message: <><path d="M22 11.2c0 4.4-4.5 7.8-10 7.8-1.1 0-2.1-.2-3.1-.4L3 22l1.3-5.6A6.8 6.8 0 0 1 2 11.2C2 6.8 6.5 3 12 3s10 3.8 10 8.2Z"/><path d="M7.5 11.5h.1m4.4 0h.1m4.4 0h.1" strokeWidth="2.5"/></>,
  plus: <path d="M12 4v16M4 12h16"/>,
  qr: <><rect x="3" y="3" width="6" height="6" rx="1"/><rect x="15" y="3" width="6" height="6" rx="1"/><rect x="3" y="15" width="6" height="6" rx="1"/><path d="M12 3v3m0 6h4m5 0v4h-4v5h-5v-5m9 5h.01M3 12h4M12 9h.01"/></>,
  incident: <><path d="M10.3 4.8 2.7 18a1.4 1.4 0 0 0 1.2 2h16.2a1.4 1.4 0 0 0 1.2-2L13.7 4.8a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4m0 3h.01"/></>,
  phone: <path d="m7 3 3 5-2.5 2a15 15 0 0 0 6.5 6.5l2-2.5 5 3v2a2 2 0 0 1-2 2C10 20.6 3.4 14 3 5a2 2 0 0 1 2-2Z"/>,
  bell: <><path d="M18 8a6 6 0 0 0-12 0c0 6-1.4 7-3 9h18c-1.6-2-3-3-3-9ZM10 21h4"/></>,
  user: <><circle cx="12" cy="7" r="3.5"/><path d="M4.5 21v-2a4 4 0 0 1 4-4h7a4 4 0 0 1 4 4v2h-15Z"/></>,
  chevron: <path d="m9 5 7 7-7 7"/>,
  arrow: <path d="M3 12h17m-7-6 7 6-7 6"/>,
  back: <path d="M21 12H4m7-6-7 6 7 6"/>,
  shield: <><path d="M12 22S4 18 4 11V5l8-3 8 3v6c0 7-8 11-8 11Z"/><path d="m8.5 11.5 2.5 2.5 5-5"/></>,
  support: <><path d="M3 13v-1a9 9 0 0 1 18 0v1m-18 0h3v6H4a1 1 0 0 1-1-1v-5Zm18 0h-3v6h2a1 1 0 0 0 1-1v-5Zm-2 6c0 2-2.5 3-6 3"/></>,
  mail: <><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></>,
  link: <><path d="M10 13a4 4 0 0 0 6 0l4-4a4 4 0 0 0-6-6l-2 2m2 6a4 4 0 0 0-6 0l-4 4a4 4 0 0 0 6 6l2-2"/></>,
  check: <path d="m5 12 4 4L19 6"/>,
};

export function Icon({ name, className }) {
  return (
    <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor"
      strokeWidth="1.65" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      {shapes[name]}
    </svg>
  );
}

