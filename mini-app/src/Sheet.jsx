import { useEffect, useId, useRef, useState } from 'react';
import logoSrc from './assets/Logo A6a trans.png';
import { previewZaloInfo } from './miniapp-api';

export function PermissionSheet({
  onClose,
  onConfirm,
  userAvatar = null,
  userName = null,
  userPhone = null,
  allowPhoneSharing = true,
}) {
  const overlayRef = useRef(null);
  const titleId = useId();
  const descriptionId = useId();
  const [preview, setPreview] = useState(null);
  const [phoneStep, setPhoneStep] = useState(false);
  const displayName = preview?.name ?? userName;
  const avatar = preview?.avatar ?? userAvatar;

  useEffect(() => {
    let open = true;
    previewZaloInfo().then(info => { if (open) setPreview(info); });
    return () => { open = false; };
  }, []);

  useEffect(() => {
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    return () => { document.body.style.overflow = previousOverflow; };
  }, []);

  useEffect(() => {
    function onKey(e) { if (e.key === 'Escape') onClose(); }
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [onClose]);

  return (
    <div
      ref={overlayRef}
      className="sheet-overlay"
      role="presentation"
      onClick={(e) => { if (e.target === overlayRef.current) onClose(); }}
    >
      <div
        className="sheet-panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        aria-describedby={descriptionId}
      >
        <div className="sheet-handle" aria-hidden="true" />

        {/* Ô 1 — banner logo Diamond A6 */}
        <div className="perm-sheet-banner" aria-hidden="true">
          <img src={logoSrc} alt="Diamond A6" className="perm-sheet-logo" />
        </div>

        {allowPhoneSharing && <p className="perm-sheet-step">Bước {phoneStep ? '2' : '1'} / 2</p>}
        <p className="perm-sheet-title" id={titleId}>
          {phoneStep ? 'Chia sẻ số điện thoại' : allowPhoneSharing ? 'Xác nhận tên và ảnh Zalo' : 'Đồng bộ thông tin với diễn đàn'}
        </p>
        <p className="perm-sheet-desc" id={descriptionId}>
          {phoneStep ? 'Số điện thoại giúp Ban Quản trị đối chiếu hồ sơ cư dân. Bạn có thể bỏ qua bước này.'
            : allowPhoneSharing ? 'Dùng tên và ảnh Zalo để tạo hồ sơ diễn đàn của bạn.'
              : 'Hãy kiểm tra tên và ảnh Zalo bên dưới. Bấm Đồng bộ để cập nhật tài khoản diễn đàn hiện có.'}
        </p>

        <div className="perm-sheet-items" role="list">

          {/* Ô 2 — avatar thật + tên */}
          {!phoneStep && <div className="perm-sheet-item" role="listitem">
            <div className="perm-sheet-item-icon perm-sheet-item-icon--avatar" aria-hidden="true">
              {!preview && !avatar ? (
                <span className="perm-sheet-avatar-placeholder" />
              ) : avatar && /^https:\/\/(?:[\w-]+\.)+(?:zadn\.vn|zalo\.me)\//i.test(avatar) ? (
                <img src={avatar} alt="" className="perm-sheet-avatar-img" referrerPolicy="no-referrer" />
              ) : (
                <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                  <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                </svg>
              )}
            </div>
            <div className="perm-sheet-item-text">
              <span className="perm-sheet-item-label">
                {displayName ?? 'Tên và ảnh đại diện Zalo'}
              </span>
              <span className="perm-sheet-item-hint">
                Thông tin hồ sơ Zalo
              </span>
            </div>
          </div>}

          {/* Ô 3 — số điện thoại */}
          {phoneStep && <div role="listitem">
            <div className="perm-sheet-item">
              <span className="perm-sheet-item-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="currentColor">
                  <path d="M6.6 10.8c1.4 2.8 3.8 5.1 6.6 6.6l2.2-2.2c.3-.3.7-.4 1-.2 1.1.4 2.3.6 3.6.6.6 0 1 .4 1 1V20c0 .6-.4 1-1 1-9.4 0-17-7.6-17-17 0-.6.4-1 1-1h3.5c.6 0 1 .4 1 1 0 1.3.2 2.5.6 3.6.1.3 0 .7-.2 1L6.6 10.8z"/>
                </svg>
              </span>
              <span className="perm-sheet-item-text">
                <span className="perm-sheet-item-label">Chia sẻ số điện thoại Zalo</span>
                <span className="perm-sheet-item-hint">
                  {userPhone ? `${userPhone} · Chỉ Ban Quản trị được xem` : 'Tùy chọn · Dùng để đối chiếu hồ sơ cư dân'}
                </span>
              </span>
            </div>
          </div>}

        </div>

        <div className="perm-sheet-btns">
          <button
            type="button"
            className="perm-sheet-btn-cancel"
            onClick={phoneStep ? () => onConfirm(false) : onClose}
          >
            {phoneStep ? 'Bỏ qua' : 'Để sau'}
          </button>
          <button
            type="button"
            className="perm-sheet-btn-confirm"
            onClick={() => allowPhoneSharing && !phoneStep ? setPhoneStep(true) : onConfirm(phoneStep)}
          >
            {phoneStep ? 'Chia sẻ số điện thoại' : allowPhoneSharing ? 'Tiếp tục' : 'Đồng bộ'}
          </button>
        </div>
      </div>
    </div>
  );
}
