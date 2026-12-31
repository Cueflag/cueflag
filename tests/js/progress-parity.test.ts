import { describe, expect, it } from 'vitest';
import fixtureSource from '../fixtures/progress-parity.json?raw';
import { added, bound, clip, length, reached, resumePosition, take, toDs, union, type Range } from '../../src/lib/progress';

// The same cases tests/php/ProgressRangesTest.php runs against Cueflag\Progress\Ranges and Policy.
// parse and merge are server-only and aren't in the client.
const ran = new Set<string>();
const CLIENT_SECTIONS = ['toDs', 'union', 'clip', 'length', 'added', 'take', 'bound', 'resume', 'reached'];
const fixture = JSON.parse(fixtureSource) as {
  toDs: { seconds: unknown; ds: number | null }[];
  union: { lists: Range[][]; union: Range[] }[];
  clip: { ranges: Range[]; limit: number; clipped: Range[] }[];
  length: { ranges: Range[]; length: number }[];
  added: { old: Range[]; new: Range[]; added: Range[] }[];
  take: { ranges: Range[]; budget: number; taken: Range[] }[];
  bound: { ranges: Range[]; kept: Range[] }[];
  resume: { position: number; duration: number; saved: number }[];
  reached: { watched: number; duration: number; threshold: number; reached: boolean }[];
};

describe('src/lib/progress.ts agrees with the server (tests/fixtures/progress-parity.json)', () => {
  it.each(fixture.toDs.map((c, i) => [i, JSON.stringify(c.seconds) ?? 'undefined', c.seconds, c.ds]))('toDs #%i (%s)', (_i, _label, seconds, ds) => {
    ran.add('toDs');
    expect(toDs(seconds)).toBe(ds);
  });
  it.each(fixture.union.map((c, i) => [i, c.lists, c.union]))('union #%i', (_i, lists, expected) => {
    ran.add('union');
    expect(union(...(lists as Range[][]))).toEqual(expected);
  });
  it.each(fixture.clip.map((c, i) => [i, c.ranges, c.limit, c.clipped]))('clip #%i', (_i, ranges, limit, expected) => {
    ran.add('clip');
    expect(clip(ranges as Range[], limit as number)).toEqual(expected);
  });
  it.each(fixture.length.map((c, i) => [i, c.ranges, c.length]))('length #%i', (_i, ranges, expected) => {
    ran.add('length');
    expect(length(ranges as Range[])).toBe(expected);
  });
  it.each(fixture.added.map((c, i) => [i, c.old, c.new, c.added]))('added #%i', (_i, old, next, expected) => {
    ran.add('added');
    expect(added(old as Range[], next as Range[])).toEqual(expected);
  });
  it.each(fixture.take.map((c, i) => [i, c.ranges, c.budget, c.taken]))('take #%i', (_i, ranges, budget, expected) => {
    ran.add('take');
    expect(take(ranges as Range[], budget as number)).toEqual(expected);
  });
  it.each(fixture.bound.map((c, i) => [i, c.ranges, c.kept]))('bound #%i', (_i, ranges, expected) => {
    ran.add('bound');
    expect(bound(ranges as Range[])).toEqual(expected);
  });
  it.each(fixture.resume.map((c, i) => [i, c.position, c.duration, c.saved]))('resume #%i', (_i, position, duration, saved) => {
    ran.add('resume');
    expect(resumePosition(position as number, duration as number)).toBe(saved);
  });
  it.each(fixture.reached.map((c, i) => [i, c.watched, c.duration, c.threshold, c.reached]))('reached #%i', (_i, watched, duration, threshold, expected) => {
    ran.add('reached');
    expect(reached(watched as number, duration as number, threshold as number)).toBe(expected);
  });
  it('ran every client section of the fixture, and each had cases', () => {
    const { _comment, ...sections } = fixture as typeof fixture & { _comment: string };
    expect(typeof _comment).toBe('string');
    expect(Object.keys(sections).sort()).toEqual([...CLIENT_SECTIONS].sort());
    for (const name of CLIENT_SECTIONS) {
      expect((sections as Record<string, unknown[]>)[name]!.length, name).toBeGreaterThan(0);
      expect(ran.has(name), `${name} ran`).toBe(true);
    }
  });
});
