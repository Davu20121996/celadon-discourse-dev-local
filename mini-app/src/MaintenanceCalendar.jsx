import { eventTime, monthDays, occursOn, shiftMonth } from './calendar.mjs';
import { Icon } from './icons';
import './maintenance-calendar.css';

export { vietnamToday } from './calendar.mjs';

export function MaintenanceCalendar({ today, month, selected, result, onChange, onTopic }) {
  const events = result.data?.events ?? [];
  const shown = selected ? events.filter(event => occursOn(event, selected)) : events;
  const [year, number] = month.split('-');
  return (
    <section className="surface maintenance" aria-labelledby="maintenance-month">
      <div className="maintenance-head">
        <button type="button" aria-label="Tháng trước" onClick={() => onChange({ month: shiftMonth(month, -1) })}>
          <Icon name="chevron" />
        </button>
        <h2 id="maintenance-month" aria-live="polite">Tháng {Number(number)}/{year}</h2>
        <button type="button" aria-label="Tháng sau" onClick={() => onChange({ month: shiftMonth(month, 1) })}>
          <Icon name="chevron" />
        </button>
        <button type="button" className="maintenance-today" onClick={() => onChange({ month: today.slice(0, 7), day: today })}>Hôm nay</button>
      </div>
      <div className="maintenance-grid">
        {['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN'].map(label => <span key={label}>{label}</span>)}
        {monthDays(month).map((day, i) => {
          if (!day) return <span key={i} />;
          const count = events.filter(event => occursOn(event, day)).length;
          const label = Number(day.slice(8));
          return (
            <button key={day} type="button" aria-current={day === today ? 'date' : undefined}
              aria-pressed={selected === day} className={count ? 'has-event' : undefined}
              aria-label={label + '/' + number + '/' + year + (count ? ', ' + count + ' sự kiện' : '')}
              onClick={() => onChange({ month, day: day === selected ? undefined : day })}>{label}</button>
          );
        })}
      </div>
      <div className="maintenance-summary">
        <strong>{selected ? 'Ngày ' + selected.slice(8) + '/' + number : 'Lịch trong tháng'}</strong>
        {selected && <button type="button" onClick={() => onChange({ month })}>Xem cả tháng</button>}
      </div>
      {result.loading ? <p role="status">Đang tải lịch…</p> : !result.data ? (
        <div className="forum-status">
          <p role="status">Chưa tải được lịch. Vui lòng kiểm tra lại quyền xem lịch trên diễn đàn.</p>
          <button className="secondary-button" onClick={result.retry}>Thử lại</button>
        </div>
      ) : shown.length ? (
        <ul className="forum-list">
          {shown.map(event => (
            <li key={event.topic_id + event.start}>
              <button type="button" onClick={() => onTopic(event.topic_id)}>
                <span className="forum-list-icon"><Icon name="calendar" /></span>
                <span className="forum-list-copy"><strong>{event.title}</strong><small>{eventTime(event)}</small></span>
                <Icon name="chevron" />
              </button>
            </li>
          ))}
        </ul>
      ) : <p role="status">{selected ? 'Ngày này chưa có lịch.' : 'Tháng này chưa có lịch.'}</p>}
    </section>
  );
}
