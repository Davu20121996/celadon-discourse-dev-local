import { useEffect, useId, useRef, useState } from 'react';
import { forumEmojiUrl } from './community';
import { Icon } from './icons';
import { columns, emojiPage, emojiWindow, rowHeight, visibleRows } from './emoji-catalog.mjs';

const quick = ['👍', '❤️', '😊', '🙏', '👏', '🎉', '😂', '😍', '😮', '😢', '🤝', '🌷'];
const tabs = new Map([
  ['', ['Tất cả', <Icon name="grid" />]], ['smileys_&_emotion', ['Cảm xúc', '😊']],
  ['people_&_body', ['Cử chỉ', '👋']], ['animals_&_nature', ['Thiên nhiên', '🐻']],
  ['food_&_drink', ['Ăn uống', '🍉']], ['travel_&_places', ['Du lịch', '🚗']],
  ['activities', ['Hoạt động', '⚽']], ['objects', ['Đồ vật', '💡']],
  ['symbols', ['Ký hiệu', '💕']], ['flags', ['Cờ', '🚩']], ['custom', ['Tùy chỉnh', '✨']],
]);

function EmojiTabs({ id, groups, selected, onSelect }) {
  const list = useRef(null);
  const keys = ['', ...groups];
  function choose(index) {
    const tab = list.current.children[index];
    tab.focus({ preventScroll: true });
    tab.scrollIntoView({ inline: 'nearest', block: 'nearest' });
    onSelect(keys[index]);
  }
  function navigate(event, index) {
    const target = { ArrowRight: (index + 1) % keys.length, ArrowLeft: (index + keys.length - 1) % keys.length,
      Home: 0, End: keys.length - 1 }[event.key];
    if (typeof target !== 'number') return;
    event.preventDefault();
    choose(target);
  }
  return <div ref={list} role="tablist" aria-label="Nhóm emoji" className="emoji-tabs">
    {keys.map((key, index) => {
      const [label, icon] = tabs.get(key) || [key.replaceAll('_', ' '), '✨'];
      return <button type="button" role="tab" key={key} id={id + '-tab-' + index}
        aria-controls={id} aria-selected={selected === key} tabIndex={selected === key ? 0 : -1}
        onClick={() => choose(index)} onKeyDown={event => navigate(event, index)}>
        <span aria-hidden="true">{icon}</span>{label}
      </button>;
    })}
  </div>;
}

function EmojiButton({ item, onPick }) {
  const [failed, setFailed] = useState(false);
  return <button type="button" title={item.name} aria-label={item.name.replaceAll('_', ' ')}
    onClick={() => onPick(item.name)}>
    {failed ? <small>{item.name}</small> : <img width="26" height="26" alt="" loading="lazy"
      decoding="async" referrerPolicy="no-referrer" src={item.url} onError={() => setFailed(true)} />}
  </button>;
}

function EmojiResults({ group, term, onGroups, onPick }) {
  const [items, setItems] = useState([]);
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('loading');
  const [retry, setRetry] = useState(0);
  const [row, setRow] = useState(0);
  const version = useRef(null);
  const viewport = useRef(null);

  useEffect(() => {
    const controller = new AbortController();
    let active = true;
    const timeout = setTimeout(() => controller.abort(), 9000);
    setStatus('loading');
    const params = { page, group, q: term };
    if (page > 1) params.v = version.current;
    emojiPage(forumEmojiUrl(params), controller.signal, page === 1 && retry > 0).then(data => {
      if (!active) return;
      if (page > 1 && version.current !== data.version) {
        setStatus('changed');
        return;
      }
      version.current = data.version;
      if (page === 1) onGroups(data.groups);
      setItems(previous => page === 1 ? data.items : previous.concat(data.items));
      setStatus(data.more ? 'more' : 'done');
    }).catch(() => {
      if (active) setStatus('error');
    }).finally(() => clearTimeout(timeout));
    return () => {
      active = false;
      clearTimeout(timeout);
      controller.abort();
    };
  }, [group, term, page, retry, onGroups]);

  const { start, end, top, height } = emojiWindow(items.length, row);
  function scroll(event) {
    const next = Math.floor(event.currentTarget.scrollTop / rowHeight);
    setRow(Math.max(0, next));
    if (status === 'more' && (next + visibleRows + 2) * columns >= items.length) setPage(page + 1);
  }

  return <>
    {items.length > 0 && <div className="emoji-viewport" ref={viewport} onScroll={scroll}
      style={{ maxHeight: visibleRows * rowHeight }} aria-label="Danh sách emoji">
      <div style={{ height }}>
        <div className="comment-emoji-grid" style={{ paddingTop: top, gridTemplateColumns: 'repeat(' + columns + ', minmax(0, 1fr))', gridAutoRows: rowHeight }}>
          {items.slice(start, end).map(item => <EmojiButton key={item.name} item={item} onPick={onPick} />)}
        </div>
      </div>
    </div>}
    {status === 'loading' && !items.length && <div className="emoji-placeholder" aria-hidden="true">
      {Array.from({ length: visibleRows * columns }, (_, i) => <span key={i} />)}
    </div>}
    <div className="emoji-status" role="status">
      {status === 'loading' && 'Đang tải emoji…'}
      {status === 'done' && !items.length && 'Không tìm thấy emoji.'}
      {status === 'more' && <button type="button" onClick={() => setPage(page + 1)}>Tải thêm</button>}
      {status === 'error' && <>Chưa tải được emoji. <button type="button" onClick={() => setRetry(retry + 1)}>Thử lại</button></>}
      {status === 'changed' && <button type="button" onClick={() => {
        if (viewport.current) viewport.current.scrollTop = 0;
        setRow(0);
        setItems([]);
        setRetry(retry + 1);
        setPage(1);
      }}>Danh sách đã thay đổi. Tải lại</button>}
    </div>
  </>;
}

export function EmojiPicker({ onPick }) {
  const [query, setQuery] = useState('');
  const [term, setTerm] = useState('');
  const [group, setGroup] = useState('');
  const [groups, setGroups] = useState([]);
  const id = useId();
  const panel = useRef(null);

  useEffect(() => {
    panel.current?.scrollIntoView({ block: 'nearest' });
  }, []);
  useEffect(() => {
    const timer = setTimeout(() => setTerm(query.trim()), query ? 250 : 0);
    return () => clearTimeout(timer);
  }, [query]);

  return <section className="emoji-picker" ref={panel} aria-label="Chọn biểu cảm">
    <label className="emoji-search">
      <svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round">
        <circle cx="10" cy="10" r="6.5" /><path d="m15 15 5 5" />
      </svg>
      <input type="search" inputMode="search" placeholder="Tìm emoji theo tên" aria-label="Tìm theo tên emoji"
        maxLength={64} value={query} onChange={event => setQuery(event.target.value)}
        onKeyDown={event => { if (event.key === 'Enter') event.preventDefault(); }} />
    </label>
    <EmojiTabs id={id} groups={groups} selected={group} onSelect={setGroup} />
    <div id={id} role="tabpanel" aria-labelledby={id + '-tab-' + (groups.indexOf(group) + 1)}>
      {!group && !term && <div className="emoji-quick" aria-label="Biểu cảm nhanh">
        {quick.map(emoji => <button key={emoji} type="button" onClick={() => onPick(null, emoji)}>{emoji}</button>)}
      </div>}
      <EmojiResults key={JSON.stringify([group, term])} group={group} term={term} onGroups={setGroups} onPick={onPick} />
    </div>
  </section>;
}
