import { useEffect, useRef, useState } from 'react';

const reactions = ['👍', '❤️', '😊', '🙏', '👏', '🎉', '😂', '😍', '😮', '😢', '🤝', '🌷'];

function Thumbnail({ image, remove, busy }) {
  const [src, setSrc] = useState('');
  useEffect(() => {
    const url = URL.createObjectURL(image);
    setSrc(url);
    return () => URL.revokeObjectURL(url);
  }, [image]);

  return <div className="comment-thumbnail">
    {src && <img src={src} alt={image.name} />}
    <button type="button" disabled={busy} aria-label={`Bỏ ảnh ${image.name}`} onClick={remove}>×</button>
  </div>;
}

export function CommentTools({ editor, draft, setDraft, images, setImages, busy, replyTo, setFeedback, picking, setPicking }) {
  const [expanded, setExpanded] = useState(false);
  const [nativePicker, setNativePicker] = useState(true);
  const picker = useRef(null);
  function insert(prefix, suffix = '', placeholder = '') {
    const field = editor.current;
    const start = field.selectionStart;
    const end = field.selectionEnd;
    const content = draft.slice(start, end) || placeholder;
    const next = draft.slice(0, start) + prefix + content + suffix + draft.slice(end);
    if (next.length > field.maxLength) {
      setFeedback({ title: 'Bình luận quá dài', message: 'Vui lòng nhập tối đa 5.000 ký tự.' });
      return;
    }
    setDraft(next);
    field.focus();
    requestAnimationFrame(() => editor.current?.setSelectionRange(start + prefix.length, start + prefix.length + content.length));
  }

  function addImages(selected) {
    if (selected.length + images.length > 3 || selected.some(image =>
      !/^image\/(jpeg|png|gif|webp)$/i.test(image.type) || !image.size || image.size > 3 * 1024 * 1024)) {
      setFeedback({ title: 'Chưa thêm được ảnh', message: 'Chọn tối đa 3 ảnh JPG, PNG, GIF hoặc WebP, mỗi ảnh tối đa 3 MB.' });
      return;
    }
    setImages([...images, ...selected]);
  }

  async function pickImages() {
    if (!nativePicker) return picker.current.click();
    setPicking(true);
    try {
      const { chooseImage } = await import('zmp-sdk');
      const { filePaths } = await chooseImage({ count: 3 - images.length, sourceType: ['album', 'camera'] });
      const files = await Promise.all(filePaths.map(async (path, index) => {
        const response = await fetch(path, { credentials: 'omit' });
        if (!response.ok) throw new Error('Image unavailable');
        const blob = await response.blob();
        return new File([blob], 'image-' + index + '.' + blob.type.split('/')[1], { type: blob.type });
      }));
      addImages(files);
    } catch (error) {
      if (/cancel|hủy/i.test(error?.message ?? '')) return;
      setNativePicker(false);
      setFeedback({ title: 'Chưa đọc được ảnh', message: 'Nhấn Ảnh lần nữa để chọn tệp trực tiếp từ thiết bị.' });
    } finally {
      setPicking(false);
    }
  }

  return (
    <fieldset className="comment-tools" disabled={busy || picking} aria-label="Công cụ bình luận">
      <input type="file" hidden multiple accept="image/jpeg,image/png,image/webp,image/gif" ref={picker} onChange={event => {
        addImages(Array.from(event.target.files));
        event.target.value = '';
      }} />
      <div className="comment-tool-row">
        <button type="button" onClick={pickImages} disabled={images.length >= 3}>
          <svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" strokeWidth="1.7" aria-hidden="true">
            <rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="2"/><path d="m5 20 9-9 7 7"/>
          </svg>Ảnh
        </button>
        <button type="button" aria-label="Biểu cảm" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>😊</button>
        <button type="button" aria-label="In đậm" onClick={() => insert('**', '**', 'Chữ đậm')}><b>B</b></button>
        <button type="button" aria-label="In nghiêng" onClick={() => insert('*', '*', 'Chữ nghiêng')}><i>I</i></button>
        <button type="button" aria-label="Nhắc thành viên" onClick={() => insert('@', ' ', replyTo?.username || 'tên')}>@</button>
        <button type="button" aria-label="Trích dẫn" onClick={() => insert(draft ? '\n\n> ' : '> ', '\n\n', replyTo?.body?.replace(/\s+/g, ' ').slice(0, 240) || 'Trích dẫn')}>❞</button>
      </div>
      {expanded && <div className="comment-emoji-grid">
        {reactions.map(emoji => <button key={emoji} type="button" onClick={() => insert(emoji)}>{emoji}</button>)}
      </div>}
      {!!images.length && <div className="comment-tool-row">
        {images.map((image, index) => <Thumbnail key={index} image={image} busy={busy}
          remove={() => setImages(images.filter((_, i) => i !== index))} />)}
      </div>}
    </fieldset>
  );
}
