import { runInNewContext } from 'node:vm';
import { describe, expect, it } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';
import fixtureSource from '../fixtures/editor-parity.json?raw';

interface Helpers {
  titleFieldVisible(block: unknown, site: unknown): boolean;
  idFrom(value: string): string;
  videoSource(value: unknown, zone?: string): object | null;
  toSeconds(value: string): number | null;
  chapterCount(text: string): number;
  chapterSummary(text: string): { kept: number; skipped: number };
}

// helpers.js is a classic script for the block editor: run it as the editor would, against a
// window of its own, and take what it attaches.
const window: { cueflagBlockHelpers?: Helpers } = {};
runInNewContext(helpersSource, { window }, { filename: 'helpers.js' });
const h = window.cueflagBlockHelpers as Helpers;

const fixture = JSON.parse(fixtureSource) as {
  ids: { input: string; id: string }[];
  chapters: { text: string; kept: number }[];
  sources: { input: string; zone: string; source: object | null }[];
  titleDisplay: { block: string; site: string; custom: boolean }[];
};

describe('helpers.js agrees with the server (tests/fixtures/editor-parity.json)', () => {
  it.each(fixture.ids.map((c) => [JSON.stringify(c.input), c.input, c.id]))('idFrom(%s)', (_, input, id) => {
    expect(h.idFrom(input)).toBe(id);
  });
  it.each(fixture.sources.map((c) => [JSON.stringify([c.input.slice(0, 90), c.zone]), c]))('videoSource(%s)', (_, c) => {
    const got = h.videoSource(c.input, c.zone);
    expect(got && { ...got }).toEqual(c.source);
  });
  it.each(fixture.titleDisplay.map((c) => [JSON.stringify([c.block, c.site]), c.block, c.site, c.custom]))(
    'titleFieldVisible(%s)',
    (_, block, site, custom) => {
      expect(h.titleFieldVisible(block, site)).toBe(custom);
    },
  );
  it.each(fixture.chapters.map((c) => [JSON.stringify(c.text), c.text, c.kept]))('chapterCount(%s)', (_, text, kept) => {
    expect(h.chapterCount(text)).toBe(kept);
  });
});

describe('toSeconds mirrors Time::to_seconds', () => {
  it.each([
    ['0:00', 0], ['3:41', 221], ['62:41', 3761], ['1:02:41', 3761], ['95', 95],
    ['0:04.5', 4.5], [' 05:41 ', 341], ['1:05.25', 65.25], ['168:00:00', 604800], ['604800', 604800],
  ] as const)('%j → %d', (input, seconds) => {
    expect(h.toSeconds(input)).toBe(seconds);
  });
  it.each(['', 'abc', '1:60', '1:60:00', '1:2:3:4', '-5', '1:', '1\n:05', '1:05\n:00', '1.', '.5', '1..2',
    ':', '.', '168:00:01', '604801', '200:00:00', '٣', ' 1:00'])('rejects %j', (input) => {
    expect(h.toSeconds(input)).toBeNull();
  });
});

describe('chapterSummary', () => {
  it('counts the non-blank lines that make no chapter as skipped', () => {
    expect(h.chapterSummary('0:00 Intro\n\n1:75 Bad\n0:00 Dup\nnotes\n  \n5:00 Five')).toEqual({ kept: 2, skipped: 3 });
    expect(h.chapterSummary('')).toEqual({ kept: 0, skipped: 0 });
    expect(h.chapterSummary('0:00 A\r\n1:00 B')).toEqual({ kept: 2, skipped: 0 });
  });
});
