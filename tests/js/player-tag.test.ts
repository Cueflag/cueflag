import { describe, expect, it } from 'vitest';
import { MEDIA, PLAYER } from '../../src/lib/player-tag';

describe('PLAYER', () => {
  it('is a selector list of exactly the on-demand and live player elements', () => {
    expect(PLAYER.split(',').map((s) => s.trim())).toEqual(['video-player', 'live-video-player']);
  });

  it('MEDIA is the five elements Render prints', () => {
    expect(MEDIA.split(',').map((s) => s.trim())).toEqual(['mux-video', 'hlsjs-video', 'video', 'youtube-video', 'vimeo-video']);
  });
});
