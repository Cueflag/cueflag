import { describe, expect, it } from 'vitest';
import { capHeight, dragHeight, edgeSpeed, fitHeight, followBox, offScreen, readerScrolled, resizeAction, toolbarResize } from '../../src/lib/transcript-fit';

const REM = 16;

describe('fitHeight (decision 50)', () => {
  it('plenty of room: from the body top to the viewport bottom, less 1rem', () => {
    expect(fitHeight({ top: 300, viewport: 900, bar: 40, rem: REM })).toBe(900 - 300 - 16);
  });

  it('little room: the 12rem floor', () => {
    expect(fitHeight({ top: 800, viewport: 900, bar: 40, rem: REM })).toBe(12 * REM);
  });

  it('below the fold: still the floor, never negative', () => {
    expect(fitHeight({ top: 2400, viewport: 900, bar: 40, rem: REM })).toBe(12 * REM);
  });

  it('taller than the viewport (top scrolled above it): capped at the viewport less the bar', () => {
    expect(fitHeight({ top: -500, viewport: 900, bar: 40, rem: REM })).toBe(860);
  });

  it('a viewport shorter than the floor: the cap wins, so the box never runs off the screen', () => {
    expect(fitHeight({ top: 100, viewport: 200, bar: 40, rem: REM })).toBe(160);
  });

  it('rounds to whole pixels', () => {
    expect(fitHeight({ top: 300.4, viewport: 900, bar: 40.2, rem: REM })).toBe(584);
  });

  it('a bar taller than the viewport gives 0, not a negative size', () => {
    expect(fitHeight({ top: 0, viewport: 30, bar: 40, rem: REM })).toBe(0);
  });

  it('a rem that is not a number counts as 16px', () => {
    expect(fitHeight({ top: 800, viewport: 900, bar: 40, rem: Number.NaN })).toBe(192);
  });

  it('a phone: 812 tall, the body 330 from the top', () => {
    expect(fitHeight({ top: 330, viewport: 812, bar: 44, rem: REM })).toBe(466);
  });
});

describe('offScreen', () => {
  it('a bottom below the viewport is off screen', () => {
    expect(offScreen(901, 900)).toBe(true);
  });

  it('a bottom at or inside it is not (sub-pixel slack)', () => {
    expect(offScreen(900, 900)).toBe(false);
    expect(offScreen(900.4, 900)).toBe(false);
    expect(offScreen(300, 900)).toBe(false);
  });
});

describe('readerScrolled', () => {
  it('our own scrollTop (as read back) is not the reader', () => {
    expect(readerScrolled(400, 400)).toBe(false);
    expect(readerScrolled(400.5, 400)).toBe(false); // sub-pixel rounding
    expect(readerScrolled(401, 400)).toBe(false);
  });

  it('anything else is: a wheel, a key, the scrollbar, middle-click, find in page', () => {
    expect(readerScrolled(402, 400)).toBe(true);
    expect(readerScrolled(0, 400)).toBe(true);
  });

  it('before we ever set it, any move from where it was counts', () => {
    expect(readerScrolled(30, 0)).toBe(true);
  });
});

describe('followBox', () => {
  const para = { top: 1000, height: 120 };
  const seg = { top: 1060, height: 24 };

  it('a paragraph that fits comfortably: follow the paragraph', () => {
    expect(followBox(para, seg, 400)).toBe(para);
  });

  it('a paragraph taller than 60 % of the box: follow the live piece', () => {
    expect(followBox({ top: 1000, height: 300 }, seg, 400)).toBe(seg);
  });

  it('exactly 60 %: still the paragraph', () => {
    expect(followBox({ top: 1000, height: 240 }, seg, 400)).toEqual({ top: 1000, height: 240 });
  });

  it('no piece (an untimed paragraph): the paragraph', () => {
    expect(followBox({ top: 1000, height: 900 }, null, 400)).toEqual({ top: 1000, height: 900 });
  });
});

describe('toolbarResize', () => {
  it('only the height, by less than 120px: a phone toolbar showing or hiding', () => {
    expect(toolbarResize({ w: 412, h: 800 }, { w: 412, h: 860 })).toBe(true);
    expect(toolbarResize({ w: 412, h: 860 }, { w: 412, h: 741 })).toBe(true);
  });

  it('a width change, or a big height change, is a real resize', () => {
    expect(toolbarResize({ w: 412, h: 800 }, { w: 915, h: 412 })).toBe(false);
    expect(toolbarResize({ w: 1280, h: 900 }, { w: 1280, h: 600 })).toBe(false);
    expect(toolbarResize({ w: 1280, h: 900 }, { w: 1279, h: 900 })).toBe(false);
  });

  it('no change at all is ignored too', () => {
    expect(toolbarResize({ w: 412, h: 800 }, { w: 412, h: 800 })).toBe(true);
  });
});

describe('resizeAction', () => {
  it('a touch screen, height only, under 120px (its toolbar): only cap the box', () => {
    expect(resizeAction({ w: 412, h: 800 }, { w: 412, h: 860 }, true)).toBe('cap');
    expect(resizeAction({ w: 412, h: 860 }, { w: 412, h: 760 }, true)).toBe('cap');
  });

  it('a mouse: a desktop window shortened by 110px is fitted again', () => {
    expect(resizeAction({ w: 1280, h: 900 }, { w: 1280, h: 790 }, false)).toBe('refit');
  });

  it('a width change or a big height change: fitted again, touch or not', () => {
    expect(resizeAction({ w: 412, h: 800 }, { w: 915, h: 412 }, true)).toBe('refit');
    expect(resizeAction({ w: 412, h: 900 }, { w: 412, h: 600 }, true)).toBe('refit');
  });
});

describe('capHeight', () => {
  it('only ever shrinks: at most the viewport less the bar', () => {
    expect(capHeight(700, 760, 40)).toBe(700);
    expect(capHeight(800, 760, 40)).toBe(720);
  });

  it('never negative', () => {
    expect(capHeight(300, 20, 40)).toBe(0);
  });
});

describe('fitHeight with a strip under the words (U-16)', () => {
  it('leaves room for it, in the fit and in the cap', () => {
    expect(fitHeight({ top: 300, viewport: 900, bar: 48, foot: 26, rem: REM })).toBe(900 - 300 - 26 - 16);
    expect(fitHeight({ top: -500, viewport: 900, bar: 48, foot: 26, rem: REM })).toBe(900 - 48 - 26);
  });
});

describe('dragHeight', () => {
  it('goes where it is dragged, in whole pixels', () => {
    expect(dragHeight(400.6, 9000)).toBe(401);
  });

  it('from 96px to the whole transcript', () => {
    expect(dragHeight(-50, 9000)).toBe(96);
    expect(dragHeight(Infinity, 9000)).toBe(9000);
  });

  it('a transcript shorter than 96px still gets 96', () => {
    expect(dragHeight(500, 60)).toBe(96);
  });
});

describe('edgeSpeed', () => {
  it('0 away from the edges, and before any move', () => {
    expect(edgeSpeed(450, 400, 0, 900)).toBe(0);
    expect(edgeSpeed(890, 890, 0, 900)).toBe(0);
  });

  it('down near the bottom, faster the nearer, at most 600px a second', () => {
    expect(edgeSpeed(876, 700, 0, 900)).toBe(300);
    expect(edgeSpeed(900, 700, 0, 900)).toBe(600);
    expect(edgeSpeed(1200, 700, 0, 900)).toBe(600);
  });

  it('up near the top', () => {
    expect(edgeSpeed(24, 700, 0, 900)).toBe(-300);
    expect(edgeSpeed(-80, 700, 0, 900)).toBe(-600);
  });

  it('a drag that starts near the bottom, as an opened box’s does: slow at first', () => {
    expect(edgeSpeed(872, 870, 0, 900)).toBe(40);
    expect(edgeSpeed(885, 870, 0, 900)).toBe(300);
  });

  it('dragging up from a box that ends at the bottom doesn’t scroll down', () => {
    expect(edgeSpeed(880, 890, 0, 900)).toBe(0);
  });
});
