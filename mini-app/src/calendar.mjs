// The API supplies local Vietnam wall times, independent of the phone's time zone.
export function vietnamToday(now = Date.now()) {
  return new Date(now + 7 * 3600000).toISOString().slice(0, 10);
}

export function shiftMonth(month, delta) {
  const [year, number] = month.split('-').map(Number);
  return new Date(Date.UTC(year, number - 1 + delta, 1)).toISOString().slice(0, 7);
}

export function monthDays(month) {
  const [year, number] = month.split('-').map(Number);
  const offset = (new Date(Date.UTC(year, number - 1, 1)).getUTCDay() + 6) % 7;
  const length = new Date(Date.UTC(year, number, 0)).getUTCDate();
  return Array.from({ length: offset + length }, (_, i) => i < offset ? null
    : month + '-' + String(i - offset + 1).padStart(2, '0'));
}

export function occursOn(event, day) {
  return event.start.slice(0, 10) === day
    || (event.start.slice(0, 10) < day && event.end && event.end > day + ' 00:00');
}

export function eventTime({ start, end, all_day }) {
  const date = stamp => stamp.slice(8, 10) + '/' + stamp.slice(5, 7);
  if (all_day) return date(start) + ' · Cả ngày';
  const until = end ? ' – ' + (end.slice(0, 10) === start.slice(0, 10) ? '' : date(end) + ' ') + end.slice(11) : '';
  return date(start) + ' · ' + start.slice(11) + until;
}
