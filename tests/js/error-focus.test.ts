import { describe, expect, it, vi } from 'vitest';
import { calmErrorFocus, type FocusPlayer } from '../../src/elements/error-focus';

class Button { static focused = vi.fn(); focus(options?: FocusOptions): void { Button.focused(options); } }

function setup(inside: Node | null = null) {
  Button.focused.mockClear();
  const button = new Button();
  const player = Object.assign(new EventTarget(), {
    querySelector: (selector: string) => (selector === 'media-error-dialog media-dialog-close' ? button : null),
    contains: (node: Node | null) => node !== null && node === inside,
  }) as unknown as FocusPlayer;
  return { button, player };
}

describe('the error dialog’s focus', () => {
  it('isn’t taken from a visitor who hasn’t used the player', () => {
    const { button, player } = setup();
    calmErrorFocus(player, () => null);
    button.focus();
    expect(Button.focused).not.toHaveBeenCalled();
  });
  it('goes to the button, without scrolling, for a viewer who has, by pointer, key or focus', () => {
    for (const type of ['pointerdown', 'keydown']) {
      const { button, player } = setup();
      calmErrorFocus(player, () => null);
      player.dispatchEvent(new Event(type));
      button.focus();
      expect(Button.focused.mock.calls, type).toEqual([[{ preventScroll: true }]]);
    }
    const here = {} as Node;
    const { button, player } = setup(here);
    calmErrorFocus(player, () => here);
    button.focus();
    expect(Button.focused).toHaveBeenCalledTimes(1);
  });
  it('is the element’s own again once undone, and a player with no dialog is left alone', () => {
    const { button, player } = setup();
    calmErrorFocus(player, () => null)();
    button.focus();
    expect(Button.focused).toHaveBeenCalledWith(undefined);
    expect(() => calmErrorFocus({ ...player, querySelector: () => null } as FocusPlayer, () => null)()).not.toThrow();
  });
});
