import { runInNewContext } from 'node:vm';
import { expect, it } from 'vitest';
import acfPhp from '../../cueflag/includes/Integrations/Acf.php?raw';
import editorSource from '../../cueflag/blocks/player/editor.js?raw';
import fieldSource from '../../cueflag/blocks/player/video-field.js?raw';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

/* The "Cueflag video" ACF field's values (helpers.js), and what video-field.js takes from editor.js. */

interface Video { id: string; signed: boolean }
interface Helpers {
  parseVideo: (value: unknown, zone?: string) => Video;
  formatVideo: (video: Video) => string;
  nextVideo: (current: Video, attributes: Record<string, string>, zone?: string) => Video;
  readsPostFields: (fields: unknown, postFields: unknown) => boolean;
  withPostFields: (fields: unknown, postFields: unknown) => Record<string, string>;
  fieldOptions: (attribute: string, list: unknown[], i18n: unknown) => Array<{ value: string }>;
}
const window: { cueflagBlockHelpers?: Helpers } = {};
runInNewContext(helpersSource, { window, URL }, { filename: 'helpers.js' });
const h = window.cueflagBlockHelpers!;
const plain = <T extends object>(o: T): T => ({ ...o }); // out of the vm's realm

it('reads and writes the stored value', () => {
  for (const [stored, id, signed] of [['abc', 'abc', false], ['abc signed', 'abc', true], ['', '', false], [null, '', false], ['two words', '', false], ['https://stream.mux.com/abc.m3u8 signed', 'abc', true]] as const) {
    expect(plain(h.parseVideo(stored)), String(stored)).toEqual({ id, signed });
  }
  expect(h.formatVideo({ id: 'abc', signed: true })).toBe('abc signed');
  expect(h.formatVideo({ id: 'abc', signed: false })).toBe('abc');
  expect(h.formatVideo({ id: '', signed: true })).toBe('');
});

it('signs only what came signed, and unsigns the same video only when Mux says public', () => {
  const signed = { id: 'abc', signed: true };
  expect(plain(h.nextVideo(signed, { playbackId: 'new' }))).toEqual({ id: 'new', signed: false });
  expect(plain(h.nextVideo(signed, { playbackId: 'new', signed: 'on' }))).toEqual({ id: 'new', signed: true });
  expect(plain(h.nextVideo(signed, { playbackId: 'abc' }))).toEqual({ id: 'abc', signed: true });
  expect(plain(h.nextVideo({ id: 'abc', signed: false }, { signed: 'on' }))).toEqual({ id: 'abc', signed: true });
  expect(plain(h.nextVideo(signed, { signed: '' }))).toEqual({ id: 'abc', signed: false }); // lookupResult()'s, for a public ID
  expect(plain(h.nextVideo(signed, { playbackId: '' }))).toEqual({ id: '', signed: false });
});

it('keeps the link of a video that is not on Mux, never signed', () => {
  const file = 'https://media.example.com/talk.mp4';
  const embed = 'https://iframe.mediadelivery.net/embed/7/eb1c4f77-0cda-46be-b47d-1118ad7c2ffe';
  expect(plain(h.parseVideo(` ${file} `))).toEqual({ id: file, signed: false });
  expect(plain(h.parseVideo(`${file} signed`))).toEqual({ id: file, signed: false });
  expect(plain(h.parseVideo(embed))).toEqual({ id: '', signed: false });
  expect(plain(h.parseVideo(embed, 'vz-1'))).toEqual({ id: embed, signed: false });
  expect(plain(h.nextVideo({ id: 'abc', signed: true }, { playbackId: file, signed: 'on' }))).toEqual({ id: file, signed: false });
  expect(plain(h.nextVideo({ id: file, signed: false }, { signed: 'on' }))).toEqual({ id: file, signed: false });
  expect(h.formatVideo({ id: file, signed: false })).toBe(file);
});

it('knows when a block already reads the post\'s Cueflag fields', () => {
  const post = { playbackId: 'cueflag_video', title: 'cueflag_title' };
  expect(h.readsPostFields(undefined, post)).toBe(false);
  expect(h.readsPostFields({ playbackId: 'cueflag_video', title: '' }, post)).toBe(false);
  expect(h.readsPostFields({ playbackId: 'mine', title: 'cueflag_title' }, post)).toBe(false);
  expect(h.readsPostFields({ playbackId: 'cueflag_video', title: 'post:title' }, post)).toBe(true); // its own choice
  expect(h.readsPostFields({ ...post, chapters: 'x' }, post)).toBe(true);
});

it('is offered as a video source, and as nothing else', () => {
  const list = [{ name: 'clip', label: 'Clip', type: 'cueflag_video', group: '' }];
  for (const attribute of ['playbackId', 'title', 'poster', 'transcript', 'chapters', 'captionsFile', 'signed']) {
    expect(h.fieldOptions(attribute, list, { __: (s: string) => s }).some((o) => o.value === 'clip'), attribute).toBe('playbackId' === attribute);
  }
});

it('has the same type name in PHP and JS, and every part editor.js hands over', () => {
  expect(acfPhp).toContain("VIDEO  = 'cueflag_video'");
  expect(fieldSource).toContain("type: 'cueflag_video'");
  const given = /window\.cueflagEditorParts = \{ (.+) \};/.exec(editorSource)![1].split(', ');
  const taken = /const \{ (.+) \} = parts;/.exec(fieldSource)![1].split(', ');
  expect(given).toEqual(expect.arrayContaining(taken));
});

it('fills in the post\'s Cueflag fields: all of them, or only the missing ones where it reads their video already', () => {
  const post = { playbackId: 'cueflag_video', title: 'cueflag_title', loop: 'cueflag_loop' };
  const plain = (v: unknown) => JSON.parse(JSON.stringify(v));
  expect(plain(h.withPostFields(undefined, post))).toEqual(post);
  expect(plain(h.withPostFields({ playbackId: 'mine', title: 'post:title', signed: 's' }, post))).toEqual({ ...post, signed: 's' });
  expect(plain(h.withPostFields({ playbackId: 'cueflag_video', title: 'post:title', loop: '' }, post))).toEqual({ ...post, title: 'post:title' });
});
