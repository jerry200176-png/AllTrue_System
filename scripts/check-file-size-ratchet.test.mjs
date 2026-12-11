import assert from 'node:assert/strict';
import { test } from 'node:test';
import { check, MAX } from './check-file-size-ratchet.mjs';

test('file-size ratchet', () => {
  const limits = { 'a.php': 2000 };
  assert.deepEqual(check({ sizes: { 'a.php': 2000, 'b.php': MAX }, limits, baseLimits: limits }), []);
  assert.match(check({ sizes: { 'a.php': 2001 }, limits })[0], /its limit 2000/); // a listed file grew
  assert.match(check({ sizes: { 'a.php': 1900, 'c.php': MAX + 1 }, limits })[0], /new files may not cross/); // a new big file
  assert.match(check({ sizes: {}, limits: { 'a.php': 2100 }, baseLimits: limits })[0], /limit rose/);
  assert.match(check({ sizes: {}, limits: { 'a.php': 2000, 'd.php': 1600 }, baseLimits: limits })[0], /was added/);
  assert.match(check({ sizes: {}, limits: { 'a.php': MAX } })[0], /remove the entry/);
});
