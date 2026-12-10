import { useEffect, useRef } from 'react';

/**
 * Modal Bottom Sheet theo Zalo Mini App design pattern.
 * Dismiss khi bấm overlay hoặc Escape.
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
 * Thiết kế theo Zalo Mini App guideline:
 *   - Banner minh hoạ ở trên
 *   - Tiêu đề + mô tả rõ mục đích
 *   - Danh sách quyền cần xin (icon + label)
 *   - 2 nút: Từ chối / Đồng ý
 *
 * Chính sách Zalo (từ 01/03/2024):
 *   Chỉ hiện khi người dùng bấm nút hành động, không hiện ngay khi mở app.
 */
export function PermissionSheet({ visible, onClose, onConfirm, loading = false }) {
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
        {/* Handle bar */}
        <div className="sheet-handle" aria-hidden="true" />

        {/* Banner minh hoạ */}
        <div className="perm-sheet-banner" aria-hidden="true">
          <span className="perm-sheet-banner-icon">🏠</span>
        </div>

        {/* Tiêu đề */}
        <p className="perm-sheet-title" id="perm-sheet-title">
          Diamond A6 cần truy cập thông tin của bạn
        </p>

        {/* Mô tả mục đích */}
        <p className="perm-sheet-desc" id="perm-sheet-desc">
          Thông tin được dùng để tạo tài khoản diễn đàn và đối chiếu hồ sơ cư dân.
          Số điện thoại là tùy chọn, bạn có thể bỏ qua.
        </p>

        {/* Danh sách quyền */}
        <div className="perm-sheet-items" role="list">
          <div className="perm-sheet-item" role="listitem">
            <div className="perm-sheet-item-icon" aria-hidden="true">👤</div>
            <div className="perm-sheet-item-text">
              <span className="perm-sheet-item-label">Tên và ảnh đại diện Zalo</span>
              <span className="perm-sheet-item-hint">Hiển thị trên hồ sơ diễn đàn</span>
            </div>
          </div>
          <div className="perm-sheet-item" role="listitem">
            <div className="perm-sheet-item-icon" aria-hidden="true">📞</div>
            <div className="perm-sheet-item-text">
              <span className="perm-sheet-item-label">Số điện thoại Zalo</span>
              <span className="perm-sheet-item-hint">Chỉ Ban Quản trị được xem • Tùy chọn</span>
            </div>
          </div>
        </div>

        {/* 2 nút hành động */}
        <div className="perm-sheet-btns">
          <button
            type="button"
            className="perm-sheet-btn-cancel"
            disabled={loading}
            onClick={onClose}
          >
            Từ chối
          </button>
          <button
            type="button"
            className="perm-sheet-btn-confirm"
            disabled={loading}
            onClick={onConfirm}
          >
            {loading ? 'Đang xử lý…' : 'Đồng ý'}
          </button>
        </div>
      </div>
    </div>
  );
}
