import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { AccountAvatar, Icon } from './icons';
import { preparePhoto } from './comment-images.mjs';
import { EmojiPicker } from './EmojiPicker';
import { emojiText } from './emoji-catalog.mjs';

export function LocalCommentImage({ image, prepare = false }) {
  const [src, setSrc] = useState('');
  useEffect(() => {
    const url = URL.createObjectURL(image);
    setSrc(url);
    return () => URL.revokeObjectURL(url);
  }, [image]);

  return src && <img src={src} alt={image.name}
    onLoad={prepare ? event => preparePhoto(image, event.currentTarget) : undefined} />;
}

function Thumbnail({ image, remove, busy }) {
  return <div className="comment-thumbnail">
    <LocalCommentImage image={image} prepare />
    <button type="button" disabled={busy} aria-label={`Bỏ ảnh ${image.name}`} onClick={remove}>×</button>
  </div>;
}

export function CommentTools({ editor, draft, setDraft, images, setImages, busy, replyTo, comments, topicAuthor, setFeedback, picking, setPicking, sending, onSend }) {
  const [panel, setPanel] = useState(null);
  const [mention, setMention] = useState(null);
  const [nativePicker, setNativePicker] = useState(true);
  const picker = useRef(null);
  const form = useRef(null);
  const selection = useRef(null);
  const emojiCursor = useRef(null);

  useLayoutEffect(() => {
    const field = editor.current;
    field.style.height = 'auto';
    field.style.height = field.scrollHeight + 'px';
    if (emojiCursor.current !== null) {
      field.setSelectionRange(emojiCursor.current, emojiCursor.current);
      emojiCursor.current = null;
    }
  }, [draft, editor]);

  useEffect(() => {
    if (!panel) return;
    function outside(event) {
      if (!form.current?.contains(event.target)) setPanel(null);
    }
    document.addEventListener('pointerdown', outside);
    return () => document.removeEventListener('pointerdown', outside);
  }, [panel]);

  useEffect(() => () => selection.current?.abort(), []);
  useEffect(() => {
    if (busy) {
      setPanel(null);
      selection.current?.abort();
    }
  }, [busy]);

  function replace(start, end, text, from = text.length, to = from, focus = true) {
    const field = editor.current;
    const next = draft.slice(0, start) + text + draft.slice(end);
    if (next.length > field.maxLength) {
      setFeedback({ title: 'Bình luận quá dài', message: 'Vui lòng nhập tối đa 5.000 ký tự.' });
      return;
    }
    setDraft(next);
    if (!focus) {
      // Keep the picker open without summoning the mobile keyboard after each tap.
      if (next === draft) field.setSelectionRange(start + from, start + to);
      else emojiCursor.current = start + from;
      return;
    }
    field.focus({ preventScroll: true });
    requestAnimationFrame(() => editor.current?.setSelectionRange(start + from, start + to));
  }

  function pickEmoji(name, quick) {
    const { selectionStart: start, selectionEnd: end } = editor.current;
    const value = quick ?? emojiText(name, draft, start, end);
    replace(start, end, value, value.length, value.length, false);
  }

  function insert(prefix, suffix = '', placeholder = '') {
    const { selectionStart: start, selectionEnd: end } = editor.current;
    const content = suffix ? draft.slice(start, end) || placeholder : '';
    replace(start, end, prefix + content + suffix, prefix.length, prefix.length + content.length);
    if (suffix) setPanel(null);
  }

  function detectMention(field) {
    const end = field.selectionStart;
    const match = field.value.slice(0, end).match(/(?:^|\s)@([^\s@]*)$/u);
    if (!match) {
      setPanel(null);
      return;
    }
    setMention({ start: end - match[1].length - 1, end, query: match[1] });
    setPanel('mention');
  }

  function startMention() {
    if (panel === 'mention') return setPanel(null);
    const { selectionStart: start, selectionEnd: end } = editor.current;
    const prefix = start && !/\s/.test(draft[start - 1]) ? ' @' : '@';
    replace(start, end, prefix);
    const cursor = start + prefix.length;
    setMention({ start: cursor - 1, end: cursor, query: '' });
    setPanel('mention');
  }

  const members = panel === 'mention' ? (() => {
    // Gom tất cả người tham gia: author bài viết + người đã comment, loại trùng username
    const authorEntry = topicAuthor ? { username: topicAuthor.username, author: topicAuthor.name ?? topicAuthor.username, avatar: topicAuthor.avatar } : null;
    const all = [...new Map(
      [authorEntry, replyTo, ...comments]
        .filter(post => post?.username)
        .map(post => [post.username, post])
    ).values()];
    const q = mention?.query?.toLowerCase() ?? '';
    return all.filter(post =>
      !q || [post.username, post.author].some(v => v?.toLowerCase().includes(q))
    ).slice(0, 6);
  })() : [];

  function addImages(selected) {
    if (!selected.length) return;
    if (selected.length + images.length > 3 || selected.some(image =>
      !/^image\/(jpeg|png|gif|webp)$/i.test(image.type) || !image.size || image.size > 3 * 1024 * 1024)) {
      setFeedback({ title: 'Chưa thêm được ảnh', message: 'Chọn tối đa 3 ảnh JPG, PNG, GIF hoặc WebP, mỗi ảnh tối đa 3 MB.' });
      return;
    }
    setImages([...images, ...selected]);
  }

  async function pickImages() {
    setPanel(null);
    if (!nativePicker) return picker.current.click();
    // Closing the native sheet can leave the SDK promise pending. A new tap
    // supersedes it and only actual file reads block submission.
    selection.current?.abort();
    const attempt = new AbortController();
    selection.current = attempt;
    let timeout;
    try {
      const { chooseImage } = await import('zmp-sdk');
      if (attempt.signal.aborted) return;
      const result = await chooseImage({ count: 3 - images.length, sourceType: ['album', 'camera'] });
      if (attempt.signal.aborted || !result?.filePaths?.length) return;
      setPicking(true);
      timeout = setTimeout(() => attempt.abort(), 15000);
      const files = await Promise.all(result.filePaths.map(async (path, index) => {
        const response = await fetch(path, { credentials: 'omit', signal: attempt.signal });
        if (!response.ok) throw new Error('Image unavailable');
        const blob = await response.blob();
        return new File([blob], 'image-' + index + '.' + blob.type.split('/')[1], { type: blob.type });
      }));
      if (!attempt.signal.aborted) addImages(files);
    } catch (error) {
      if (selection.current !== attempt || /cancel|hủy|huỷ/i.test(String(error?.message ?? error))) return;
      setNativePicker(false);
      setFeedback({ title: 'Chưa đọc được ảnh', message: 'Nhấn nút ảnh lần nữa để chọn tệp trực tiếp từ thiết bị.' });
    } finally {
      clearTimeout(timeout);
      if (selection.current === attempt) {
        selection.current = null;
        setPicking(false);
      }
    }
  }

  return (
    <form className="forum-comment-form" ref={form}
      onKeyDown={event => { if (event.key === 'Escape') setPanel(null); }}
      onSubmit={event => {
        event.preventDefault();
        selection.current?.abort();
        setPanel(null);
        onSend();
      }}>
      <textarea ref={editor} aria-label={replyTo ? 'Nội dung trả lời' : 'Bình luận chủ đề'}
        placeholder={replyTo ? 'Viết phản hồi…' : 'Viết bình luận…'}
        rows={1} maxLength={5000} value={draft} disabled={busy}
        onClick={event => detectMention(event.currentTarget)}
        onChange={event => { setDraft(event.target.value); detectMention(event.target); }} />
      <input type="file" hidden multiple accept="image/jpeg,image/png,image/webp,image/gif" ref={picker} onChange={event => {
        addImages(Array.from(event.target.files));
        event.target.value = '';
      }} />
      {images.length > 0 && <div className="comment-previews">
        {images.map((image, index) => <Thumbnail key={index} image={image} busy={busy || picking}
          remove={() => {
            selection.current?.abort();
            setImages(images.filter((_, i) => i !== index));
          }} />)}
      </div>}
      {picking && <span className="comment-reading" role="status">Đang đọc ảnh…</span>}
      {panel === 'mention' && <div className="comment-members" aria-label="Thành viên trong bài">
        {members.length > 0 ? members.map(member => <button key={member.username} type="button" onClick={() => {
          replace(mention.start, mention.end, '@' + member.username + ' ');
          setPanel(null);
        }}>
          <AccountAvatar member={{ display_name: member.author, avatar: member.avatar }} />
          <strong>{member.author || member.username}</strong><span>@{member.username}</span>
        </button>) : <span className="comment-members-empty">Không tìm thấy thành viên</span>}
      </div>}
      <div className="comment-tool-row">
        <button type="button" aria-label="Thêm ảnh" disabled={busy || picking || images.length >= 3} onClick={pickImages}>
          <Icon name="photo" />
        </button>
        <button type="button" disabled={busy} aria-label="Biểu cảm" aria-expanded={panel === 'emoji'}
          onClick={() => setPanel(panel === 'emoji' ? null : 'emoji')}><Icon name="smile" /></button>
        <button type="button" disabled={busy} aria-label="Nhắc thành viên" aria-expanded={panel === 'mention'}
          onClick={startMention}><Icon name="mention" /></button>
        <button type="button" disabled={busy} aria-label="Định dạng" aria-expanded={panel === 'format'}
          onClick={() => setPanel(panel === 'format' ? null : 'format')}>Aa</button>
        <button type="submit" className="comment-send" disabled={busy || picking || sending}
          aria-label={sending ? 'Đang gửi' : replyTo ? 'Gửi trả lời' : 'Gửi bình luận'}><Icon name="send" /></button>
      </div>
      {panel === 'emoji' && <EmojiPicker onPick={pickEmoji} />}
      {panel === 'format' && <div className="comment-format">
        <button type="button" aria-label="In đậm" onClick={() => insert('**', '**', 'Chữ đậm')}><b>Đậm</b></button>
        <button type="button" aria-label="In nghiêng" onClick={() => insert('*', '*', 'Chữ nghiêng')}><i>Nghiêng</i></button>
        <button type="button" onClick={() => insert(draft ? '\n\n> ' : '> ', '\n\n', replyTo?.body?.replace(/\s+/g, ' ').slice(0, 240) || 'Trích dẫn')}>Trích dẫn</button>
      </div>}
    </form>
  );
}
