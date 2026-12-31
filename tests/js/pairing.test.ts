import { expect, it } from 'vitest';
import { nearestPlayer, type Tree } from '../../src/lib/pairing';

// body > [section#a > (p1, t1)] [section#b > (t2, p2, p3)] t3   — document order as listed
const parent: Record<string, string | null> = { body: null, a: 'body', b: 'body', p1: 'a', t1: 'a', t2: 'b', p2: 'b', p3: 'b', t3: 'body' };
const order = ['body', 'a', 'p1', 't1', 'b', 't2', 'p2', 'p3', 't3'];
const tree: Tree<string> = {
  parent: (n) => parent[n],
  contains: (a, b) => { for (let n: string | null = b; n; n = parent[n]) if (n === a) return true; return false; },
  precedes: (a, b) => order.indexOf(a) < order.indexOf(b),
};
const players = ['p1', 'p2', 'p3'];

it('pairs with the player in its own section', () => expect(nearestPlayer('t1', players, tree)).toBe('p1'));
it('prefers the closest player before it, else the first after it', () => {
  expect(nearestPlayer('t2', players, tree)).toBe('p2');
  expect(nearestPlayer('t3', players, tree)).toBe('p3');
});
it('is null with no players, and the only player when detached', () => {
  expect(nearestPlayer('t1', [], tree)).toBeNull();
  expect(nearestPlayer('loose', ['p1'], { ...tree, parent: () => null })).toBe('p1');
});
