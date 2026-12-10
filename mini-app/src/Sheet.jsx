import { useEffect, useRef } from 'react';
import logoSrc from './assets/Logo A6a trans.png';

/**
 * Modal Bottom Sheet theo Zalo Mini App design pattern.
 */
export function Sheet({ visible, onClose, title, children }) {
  const overlayRef = useRef(null);

  useEffect(() => {
    document.body.style.overflow = visible ? 'hidden' : '';
    return () => { document.body.style.overflow = ''; };
  }, [visible]);

  useEffect(() => {
    if (!visible) return undefined;
    function onKey(e) { if (e.key === 'Escape') onClose(); }
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [visible, onClose]);

  if (!visible) return null;

  return (
    <div
      ref={overlayRef}
      className="sheet-overlay"
      role="presentation"
      onClick={(e) => { if (e.target === overlayRef.current) onClose(); }}
    >
      <div className="sheet-panel" role="dialog" aria-modal="true" aria-label={title}>
        <div className="sheet-handle" aria-hidden="true" />
        {title && <h2 className="sheet-title">{title}</h2>}
        <div className="sheet-body">{children}</div>
      </div>
    </div>
  );
}

/**
 * Permission Sheet — xin quyền avatar, tên và số điện thoại.
 *
 * Props:
 *   visible        - hiện/ẩn
 *   onClose        - bấm "Từ chối" hoặc overlay
 *   onConfirm      - bấm "Đồng ý" → gọi authorize() Zalo
 *   loading        - đang xử lý sau khi confirm
 *   previewLoading - đang tải preview info
 *   userAvatar     - URL avatar Zalo của user (ô 2)
 *   userPhone      - số điện thoại masked (ô 3), null nếu chưa có
 */
export function PermissionSheet({
  visible,
  onClose,
  onConfirm,
  loading = false,
  previewLoading = false,
  userAvatar = null,
  userName = null,
  userPhone = null,
}) {
  const overlayRef = useRef(null);

  useEffect(() => {
    document.body.style.overflow = visible ? 'hidden' : '';
    return () => { document.body.style.overflow = ''; };
  }, [visible]);

  useEffect(() => {
    if (!visible) return undefined;
    function onKey(e) { if (e.key === 'Escape' && !loading) onClose(); }
    document.addEventListener('keydown', onKey);
    return () => document.removeEventListener('keydown', onKey);
  }, [visible, onClose, loading]);

  if (!visible) return null;

  return (
    <div
      ref={overlayRef}
      className="sheet-overlay"
      role="presentation"
      onClick={(e) => { if (e.target === overlayRef.current && !loading) onClose(); }}
    >
      <div
        className="sheet-panel"
        role="dialog"
        aria-modal="true"
        aria-labelledby="perm-sheet-title"
        aria-describedby="perm-sheet-desc"
      >
        <div className="sheet-handle" aria-hidden="true" />

        {/* Ô 1 — banner logo Diamond A6 */}
        <div className="perm-sheet-banner" aria-hidden="true">
          <img src={logoSrc} alt="Diamond A6" className="perm-sheet-logo" />
        </div>

        <p className="perm-sheet-title" id="perm-sheet-title">
          Diamond A6 cần truy cập thông tin của bạn
        </p>
        <p className="perm-sheet-desc" id="perm-sheet-desc">
          Thông tin được dùng để tạo tài khoản diễn đàn và đối chiếu hồ sơ cư dân.
          Số điện thoại là tùy chọn, bạn có thể bỏ qua.
        </p>

        <div className="perm-sheet-items" role="list">

          {/* Ô 2 — avatar thật + tên */}
          <div className="perm-sheet-item" role="listitem">
            <div className="perm-sheet-item-icon perm-sheet-item-icon--avatar" aria-hidden="true">
              {previewLoading ? (
                <span className="perm-sheet-avatar-placeholder" />
              ) : userAvatar ? (
                <img src={userAvatar} alt="" className="perm-sheet-avatar-img" />
              ) : (
                <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                  <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                </svg>
              )}
            </div>
            <div className="perm-sheet-item-text">
              <span className="perm-sheet-item-label">
                {previewLoading ? 'Đang tải…' : userName ?? 'Tên và ảnh đại diện Zalo'}
              </span>
              <span className="perm-sheet-item-hint">
                {userName ? 'Tên, ảnh đại diện Zalo' : 'Hiển thị trên hồ sơ diễn đàn'}
              </span>
            </div>
          </div>

          {/* Ô 3 — số điện thoại */}
          <div className="perm-sheet-item" role="listitem">
            <div className="perm-sheet-item-icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                <path d="M6.6 10.8c1.4 2.8 3.8 5.1 6.6 6.6l2.2-2.2c.3-.3.7-.4 1-.2 1.1.4 2.3.6 3.6.6.6 0 1 .4 1 1V20c0 .6-.4 1-1 1-9.4 0-17-7.6-17-17 0-.6.4-1 1-1h3.5c.6 0 1 .4 1 1 0 1.3.2 2.5.6 3.6.1.3 0 .7-.2 1L6.6 10.8z"/>
              </svg>
            </div>
            <div className="perm-sheet-item-text">
              <span className="perm-sheet-item-label">
                {previewLoading
                  ? 'Đang tải…'
                  : userPhone
                    ? userPhone
                    : 'Số điện thoại Zalo'}
              </span>
              <span className="perm-sheet-item-hint">
                {userPhone
                  ? 'Chỉ Ban Quản trị được xem'
                  : 'Chỉ Ban Quản trị được xem • Tùy chọn'}
              </span>
            </div>
          </div>

        </div>

        <div className="perm-sheet-btns">
          <button
            type="button"
            className="perm-sheet-btn-cancel"
            disabled={loading || previewLoading}
            onClick={onClose}
          >
            Từ chối
          </button>
          <button
            type="button"
            className="perm-sheet-btn-confirm"
            disabled={loading || previewLoading}
            onClick={onConfirm}
          >
            {loading ? 'Đang xử lý…' : 'Đồng ý'}
          </button>
        </div>
      </div>
    </div>
  );
}
