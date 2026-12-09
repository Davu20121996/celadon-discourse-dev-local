import { useEffect, useRef } from 'react';

/**
 * Bottom sheet theo Zalo Mini App design pattern.
 * Dùng thay thế <dialog> HTML để phù hợp với ZaUI Sheet.
 *
 * Props:
 *   visible  - boolean, hiện/ẩn sheet
 *   onClose  - callback khi đóng (bấm overlay hoặc nút đóng)
 *   title    - tiêu đề sheet (string, tuỳ chọn)
 *   children - nội dung bên trong
 */
export function Sheet({ visible, onClose, title, children }) {
  const overlayRef = useRef(null);

  // Khoá scroll body khi sheet mở
  useEffect(() => {
    if (visible) {
      document.body.style.overflow = 'hidden';
    } else {
      document.body.style.overflow = '';
    }
    return () => { document.body.style.overflow = ''; };
  }, [visible]);

  // Đóng khi bấm phím Escape
  useEffect(() => {
    if (!visible) return undefined;
    function onKey(e) {
      if (e.key === 'Escape') onClose();
    }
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
      <div
        className="sheet-panel"
        role="dialog"
        aria-modal="true"
        aria-label={title}
      >
        <div className="sheet-handle" aria-hidden="true" />
        {title && <h2 className="sheet-title">{title}</h2>}
        <div className="sheet-body">{children}</div>
      </div>
    </div>
  );
}
