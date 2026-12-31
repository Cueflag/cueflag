import { describe, expect, it } from 'vitest';
import { nameSwitch, readNameState } from '../../src/lib/name';

describe('nameSwitch', () => {
  it('switches to the label when the title the container points at is empty', () => {
    expect(nameSwitch('', 'title')).toBe('label');
    expect(nameSwitch('  \n ', 'title')).toBe('label');
    expect(nameSwitch(null, 'title')).toBe('label');
    expect(nameSwitch(undefined, 'title')).toBe('label');
  });
  it('switches back to the title once it has text', () => {
    expect(nameSwitch('Bulletproof Backups', 'label')).toBe('title');
  });
  it('leaves a name that already fits alone', () => {
    expect(nameSwitch('Bulletproof Backups', 'title')).toBeNull();
    expect(nameSwitch('', 'label')).toBeNull();
    expect(nameSwitch(' ', 'label')).toBeNull();
  });
});

describe('readNameState', () => {
  it('reads a container still labelled by its title', () => {
    expect(readNameState('cm1_title', null)).toEqual({ titleId: 'cm1_title', source: 'title' });
    expect(readNameState('cm1_title', 'cm1_title')).toEqual({ titleId: 'cm1_title', source: 'title' });
  });
  it('reads a container another controller already gave the label', () => {
    // A controller moved into this player finds the container named by data-cueflag-title.
    expect(readNameState(null, 'cm1_title')).toEqual({ titleId: 'cm1_title', source: 'label' });
    expect(readNameState('', 'cm1_title')).toEqual({ titleId: 'cm1_title', source: 'label' });
  });
  it('has nothing to manage without either (hide mode)', () => {
    expect(readNameState(null, null)).toBeNull();
    expect(readNameState('', '')).toBeNull();
  });
});
