import { runInNewContext } from 'node:vm';
import { expect, it } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';

const window: { cueflagBlockHelpers?: { titleFieldVisible(block: unknown, site: unknown, elsewhere?: boolean): boolean } } = {};
runInNewContext(helpersSource, { window }, { filename: 'helpers.js' });
const { titleFieldVisible } = window.cueflagBlockHelpers!;

it('shows the Title field when the block says Custom, whatever the site default', () => {
  for (const site of ['hide', 'mux', 'custom', undefined]) expect(titleFieldVisible('custom', site)).toBe(true);
});

it('hides it when the block says Hide or Mux title, whatever the site default', () => {
  for (const block of ['hide', 'mux']) {
    for (const site of ['hide', 'mux', 'custom']) expect(titleFieldVisible(block, site)).toBe(false);
  }
});

it('follows the site default when the block says Site default', () => {
  expect(titleFieldVisible('', 'custom')).toBe(true);
  expect(titleFieldVisible('', 'hide')).toBe(false);
  expect(titleFieldVisible('', 'mux')).toBe(false);
});

it('shows for "Mux title" when the video is not on Mux: its own title is what shows', () => {
  expect(titleFieldVisible('mux', 'hide', true)).toBe(true);
  expect(titleFieldVisible('', 'mux', true)).toBe(true);
  expect(titleFieldVisible('hide', 'mux', true)).toBe(false);
});

it('reads values as Settings does: trimmed, any case; anything else is the site default, then hide', () => {
  expect(titleFieldVisible(' Custom ', 'hide')).toBe(true);
  expect(titleFieldVisible('bogus', 'custom')).toBe(true); // an unknown block value: the site default
  expect(titleFieldVisible('', 'CUSTOM')).toBe(true);
  expect(titleFieldVisible('', undefined)).toBe(false); // no site default known: hide, the default
  expect(titleFieldVisible(undefined, 'bogus')).toBe(false);
});
