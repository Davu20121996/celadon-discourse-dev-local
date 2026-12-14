import test from 'node:test';
import assert from 'node:assert/strict';
import { vietnamToday, monthDays, shiftMonth, occursOn, eventTime } from '../src/calendar.mjs';

test('calendar uses Vietnam midnight, Monday first and leap years', () => {
  assert.equal(vietnamToday(Date.parse('2026-12-31T17:00:00Z')), '2027-01-01');
  assert.equal(shiftMonth('2026-12', 1), '2027-01');
  assert.equal(shiftMonth('2027-01', -1), '2026-12');
  assert.equal(monthDays('2028-02').at(-1), '2028-02-29');
  assert.equal(monthDays('2026-12')[5], '2026-12-05');
});

test('maintenance events keep the local hours and exclude the midnight end day', () => {
  const drill = { start: '2026-12-05 08:00', end: '2026-12-05 10:00' };
  assert.equal(eventTime(drill), '05/12 · 08:00 – 10:00');
  assert.equal(occursOn(drill, '2026-12-05'), true);
  const span = { start: '2026-12-31 18:00', end: '2027-01-02 00:00' };
  assert.equal(occursOn(span, '2027-01-01'), true);
  assert.equal(occursOn(span, '2027-01-02'), false);
  assert.equal(eventTime({ ...drill, end: null }), '05/12 · 08:00');
});
