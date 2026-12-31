import { describe, expect, it } from 'vitest';
import { buildIndex, findMatches, matchPosition, normalize, parseCues, stepFrom } from '../../src/lib/search';

const cues = [
  { start: 0, end: 1, text: 'Back up your Café files' },
  { start: 2, end: 3, text: 'so you never lose' },
  { start: 4, end: 5, text: 'your work — “backup” again' },
  { start: 9, end: 10, text: 'BACKUP, backup, backup' },
];
const index = buildIndex(cues);

describe('normalize', () => {
  it('folds case, diacritics, width, quotes, dashes and spaces', () => {
    expect(normalize('Ｃａｆé  İstanbul ’quote’ “x” a–b')).toBe('cafe istanbul \'quote\' "x" a-b');
  });
});

describe('findMatches', () => {
  it('matches without diacritics or case', () => expect(findMatches(index, 'CAFE')).toEqual([0]));
  it('matches a phrase across two cues, at the cue it starts in', () => expect(findMatches(index, 'never lose your')).toEqual([1]));
  it('counts a cue once however often it matches', () => expect(findMatches(index, 'backup')).toEqual([2, 3]));
  it('needs the minimum length', () => {
    expect(findMatches(index, 'b')).toEqual([]);
    expect(findMatches(index, ' b ')).toEqual([]);
  });
  it('folds final sigma, format characters, ligatures and the minus sign', () => {
    expect(findMatches(buildIndex([{ start: 0, end: 1, text: 'ΟΔΟΣΗΜΑ' }]), 'οδοσ')).toEqual([0]);
    expect(findMatches(buildIndex([{ start: 0, end: 1, text: 'ΟΔΟΣ' }]), 'οδοσ')).toEqual([0]);
    expect(findMatches(buildIndex([{ start: 0, end: 1, text: 'ΟΔΟΣ' }]), 'οδος')).toEqual([0]);
    expect(findMatches(buildIndex([{ start: 0, end: 1, text: 'back\u00ADup and zero\u200Bwidth' }]), 'backup')).toEqual([0]);
    expect(findMatches(buildIndex([{ start: 0, end: 1, text: 'zero\u200Bwidth' }]), 'zerowidth')).toEqual([0]);
    expect(findMatches(buildIndex([{ start: 0, end: 1, text: 'a file' }]), 'ﬁle')).toEqual([0]);
    expect(normalize('a\u2212b')).toBe('a-b');
  });
  it('reports exactly `limit` matches as limit, and one more as limit + 1 when asked for limit + 1', () => {
    const many = (n: number) => buildIndex(Array.from({ length: n }, (_, i) => ({ start: i, end: i + 1, text: 'aa' })));
    expect(findMatches(many(5), 'aa', { limit: 5 })).toHaveLength(5);
    expect(findMatches(many(6), 'aa', { limit: 6 })).toHaveLength(6);
    expect(findMatches(many(6), 'aa', { limit: 5 })).toHaveLength(5);
  });
  it('stops at the limit', () => expect(findMatches(buildIndex(Array.from({ length: 900 }, (_, i) => ({ start: i, end: i + 1, text: 'aa' }))), 'aa', { limit: 500 })).toHaveLength(500));
});

describe('stepFrom', () => {
  const starts = [10, 20, 30];
  it('steps from the current match while the playhead is on it', () => {
    expect(stepFrom(starts, 1, 20.5, 1)).toBe(2);
    expect(stepFrom(starts, 1, 20.5, -1)).toBe(0);
  });
  it('wraps around', () => {
    expect(stepFrom(starts, 2, 30, 1)).toBe(0);
    expect(stepFrom(starts, 0, 10, -1)).toBe(2);
  });
  it('steps from the playhead once it has moved away', () => {
    expect(stepFrom(starts, 0, 25, 1)).toBe(2);
    expect(stepFrom(starts, 0, 25, -1)).toBe(1);
    expect(stepFrom(starts, -1, 0, 1)).toBe(0);
    expect(stepFrom(starts, -1, 5, -1)).toBe(2);
  });
  it('steps from the playhead when it is just before a match (0.25 s slack)', () => {
    expect(stepFrom(starts, 0, 19.8, 1)).toBe(2);
    expect(stepFrom(starts, 0, 19.7, 1)).toBe(1);
    expect(stepFrom(starts, 2, 5, 1)).toBe(0);
  });
  it('is -1 with no matches', () => expect(stepFrom([], -1, 0, 1)).toBe(-1));
});

it('matchPosition is 1-based, 0 before the first', () => {
  expect([0, 10, 19.5, 29.8, 30].map((t) => matchPosition([10, 20, 30], t))).toEqual([0, 1, 1, 3, 3]); // 0.25 s of slack after a seek
});

describe('parseCues', () => {
  it('keeps well-formed rows only', () => {
    expect(parseCues({ cues: [[1, 2, 'a'], [3, 'x', 'b'], [5, 4, 'c'], 'junk', [6, 7, '']] })).toEqual([{ start: 1, end: 2, text: 'a' }, { start: 5, end: 5, text: 'c' }]);
    expect(parseCues(null)).toEqual([]);
  });
  it('drops infinite and negative starts, and text that is not a string', () => {
    expect(parseCues(JSON.parse('{"cues":[[1e400,2,"a"],[-1,2,"b"],[1,2,5],[1,1e400,"c"],[3,4,"ok"]]}'))).toEqual([{ start: 3, end: 4, text: 'ok' }]);
  });
  it('keeps at most 50,000 rows', () => {
    const rows = Array.from({ length: 50_005 }, (_, i) => [i, i + 1, 'x']);
    expect(parseCues({ cues: rows })).toHaveLength(50_000);
  });
  it('drops a cue that normalizes to nothing, so phrases still match across it', () => {
    const kept = parseCues({ cues: [[0, 1, 'foo'], [1, 2, '\u0301\u0302'], [2, 3, '\u200B'], [3, 4, 'bar']] });
    expect(kept).toHaveLength(2);
    expect(findMatches(buildIndex(kept), 'foo bar')).toEqual([0]);
  });
  it('sorts by start time, keeping the order of equal starts', () => {
    expect(parseCues({ cues: [[5, 6, 'c'], [1, 2, 'a'], [5, 6, 'd'], [3, 4, 'b']] }).map((c) => c.text)).toEqual(['a', 'b', 'c', 'd']);
  });
});

describe('parseCues then buildIndex', () => {
  it('indexes the text parseCues normalized, the same as indexing fresh cues', () => {
    const rows = [[0, 1, 'Back\u00ADup, CAFÉ'], [2, 3, '“Quoted”   text']];
    const parsed = parseCues({ cues: rows });
    const fresh = parsed.map((c) => ({ ...c }));
    expect(buildIndex(parsed)).toEqual(buildIndex(fresh));
    expect(buildIndex(parsed).haystack).toBe('backup, cafe "quoted" text');
  });

  it('indexing the same parsed cues twice gives the same index (the cache is read once, then dropped)', () => {
    const parsed = parseCues({ cues: [[0, 1, 'Back\u00ADup, CAFÉ']] });
    expect(buildIndex(parsed)).toEqual(buildIndex(parsed));
  });

  it('a cue whose text changed after parsing is normalized again', () => {
    const [cue] = parseCues({ cues: [[0, 1, 'Old text']] });
    cue.text = 'New TEXT';
    expect(buildIndex([cue]).haystack).toBe('new text');
  });
});
