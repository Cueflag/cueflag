import { runInNewContext } from 'node:vm';
import { expect, it } from 'vitest';
import helpersSource from '../../cueflag/blocks/player/helpers.js?raw';
import fieldsPhp from '../../cueflag/includes/Fields.php?raw';

/* The Custom fields panel (helpers.js): what each value can come from. */

interface Field { name: string; label: string; type: string; group: string }
interface Option { value: string; label: string }
interface Helpers {
  withField: (fields: unknown, attribute: string, source: unknown) => Record<string, string>;
  fieldOptions: (attribute: string, list: Field[] | null, i18n: unknown) => Option[];
  fieldNameRefused: (attribute: string, source: string) => boolean;
  POST_DATA: Record<string, string[]>;
}
const window: { cueflagBlockHelpers?: Helpers } = {};
runInNewContext(helpersSource, { window, URL }, { filename: 'helpers.js' });
const h = window.cueflagBlockHelpers!;
const i18n = { __: (s: string) => s };
const values = (attribute: string) => h.fieldOptions(attribute, list, i18n).map((o) => o.value);

const list: Field[] = [
  { name: 'playback_id', label: 'Mux ID', type: 'text', group: 'Session' },
  { name: 'transcript_json', label: 'Cue points', type: 'file', group: 'Session' },
  { name: 'still', label: 'Still', type: 'image', group: 'Session' },
  { name: 'points', label: 'Points', type: 'repeater', group: 'Session' },
  { name: 'members', label: 'Members', type: 'true_false', group: 'Session' },
  { name: 'meta_key', label: 'meta_key', type: '', group: '' },
];

it('sets one source and takes a blank one out, without touching the saved object', () => {
  const saved = Object.freeze({ title: 'post:title' });
  expect({ ...h.withField(saved, 'playbackId', ' video ') }).toEqual({ title: 'post:title', playbackId: 'video' });
  expect({ ...h.withField(saved, 'title', '') }).toEqual({});
  expect({ ...h.withField(undefined, 'title', 'x') }).toEqual({ title: 'x' });
});

it('offers post data first, then fields of a fitting type and any of no known type', () => {
  expect(values('playbackId')).toEqual(['playback_id', 'transcript_json', 'meta_key']); // a file field may hold a video
  expect(values('title')).toEqual(['post:title', 'post:author', 'post:date', 'playback_id', 'meta_key']);
  expect(values('poster')).toEqual(['post:featured_image', 'playback_id', 'transcript_json', 'still', 'meta_key']);
  expect(values('transcript')).toEqual(['playback_id', 'transcript_json', 'meta_key']);
  expect(values('chapters')).toEqual(['playback_id', 'points', 'meta_key']);
  expect(values('signed')).toEqual(['playback_id', 'members', 'meta_key']);
});

it('names them so two groups\' fields can be told apart', () => {
  const labels = h.fieldOptions('playbackId', list, i18n).map((o) => o.label);
  expect(labels).toEqual(['Session: Mux ID (playback_id)', 'Session: Cue points (transcript_json)', 'meta_key']);
});

it('refuses the names Fields.php refuses', () => {
  const pattern = /NAME\s*= '\/(.+)\/D'/.exec(fieldsPhp)![1];
  expect(helpersSource).toContain(`/${pattern}/.test( source )`);
  for (const ok of ['', 'video', 'my-video_2', '2nd']) expect(h.fieldNameRefused('title', ok), ok).toBe(false);
  for (const bad of ['Video ID', '_secret', 'field_64ab', 'a:b', 'vidéo']) expect(h.fieldNameRefused('title', bad), bad).toBe(true);
  expect(h.fieldNameRefused('title', 'post:title')).toBe(false);
  expect(h.fieldNameRefused('playbackId', 'post:title')).toBe(true);
});

it('offers the post data Fields.php reads', () => {
  const block = /POST_DATA = array\(([\s\S]*?)\n\t\);/.exec(fieldsPhp)![1];
  const php = Object.fromEntries([...block.matchAll(/'(\w+)'\s*=> array\(([^)]*)\)/g)].map((m) => [m[1], [...m[2].matchAll(/'([^']+)'/g)].map((s) => s[1])]));
  expect(JSON.parse(JSON.stringify(h.POST_DATA))).toEqual(php);
});
