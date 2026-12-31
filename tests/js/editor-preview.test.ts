import { runInNewContext } from 'node:vm';
import { expect, it } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

type PreviewImage = (poster: unknown, id: string, signed: boolean) => string;
const window: { cueflagBlockHelpers?: { previewImage: PreviewImage } } = {};
// The editor's window has URL; a bare vm context doesn't.
runInNewContext(helpersSource, { window, URL }, { filename: 'helpers.js' });
const { previewImage } = window.cueflagBlockHelpers!;

it('shows an unsigned block\'s poster, else its Mux thumbnail, else nothing', () => {
  expect(previewImage('https://example.com/p.jpg', 'abc', false)).toBe('https://example.com/p.jpg');
  expect(previewImage('', 'abc', false)).toBe('https://image.mux.com/abc/thumbnail.jpg?width=640');
  expect(previewImage('', '', false)).toBe('');
});

it('never asks Mux for a signed block\'s image: it would need a token', () => {
  expect(previewImage('', 'abc', true)).toBe('');
  for (const poster of [
    'https://image.mux.com/abc/thumbnail.jpg', 'https://IMAGE.MUX.COM/abc/t.png', 'https://image.mux.com./abc/t.png',
    'https://mux.com/x.png', '//image.mux.com/abc/t.webp', ' https://image.mux.com/abc/t.webp ',
  ]) {
    expect(previewImage(poster, 'abc', true), poster).toBe('');
  }
});

it('shows a signed block\'s own poster that isn\'t a Mux image', () => {
  expect(previewImage('https://example.com/p.jpg', 'abc', true)).toBe('https://example.com/p.jpg');
  expect(previewImage('/wp-content/uploads/p.jpg', 'abc', true)).toBe('/wp-content/uploads/p.jpg');
  expect(previewImage('https://notmux.com/p.jpg', 'abc', true)).toBe('https://notmux.com/p.jpg');
  expect(previewImage(undefined, 'abc', true)).toBe('');
});
