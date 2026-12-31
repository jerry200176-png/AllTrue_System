import test from 'node:test';
import assert from 'node:assert/strict';
import { shouldForceParent } from './lineEntry.js';

const line = 'Mozilla/5.0 (iPhone) Mobile/15E148 Line/14.1.0';
const safari = 'Mozilla/5.0 (iPhone) Version/17.0 Mobile/15E148 Safari/604.1';

test('#6584: a bare visit inside LINE, and any LIFF visit, goes to the parent portal', () => {
  assert.equal(shouldForceParent({ userAgent: line }), true);
  assert.equal(shouldForceParent({ userAgent: line, search: '?campus_id=3' }), true);
  assert.equal(shouldForceParent({ userAgent: safari, search: '?liff.state=%2F' }), true);
  assert.equal(shouldForceParent({ userAgent: line, search: '?staff=1&liff.state=%2F' }), true);
});

test('#1442: the binding request page is left alone inside LINE', () => {
  assert.equal(shouldForceParent({ userAgent: line, hash: '#/bind?campus=3' }), false);
});

test('#6584: the public admissions form is left alone inside LINE', () => {
  assert.equal(shouldForceParent({ userAgent: line, hash: '#/admissions?branch=16' }), false);
  assert.equal(shouldForceParent({ userAgent: line, hash: '#/admissions' }), false);
  assert.equal(shouldForceParent({ userAgent: line, search: '?admissions=1' }), false);
});

test('#6584: staff are left alone inside LINE (explicit staff visit or an existing staff sign-in)', () => {
  assert.equal(shouldForceParent({ userAgent: line, search: '?staff=1' }), false);
  assert.equal(shouldForceParent({ userAgent: line, hasStaffSession: true }), false);
  assert.equal(shouldForceParent({ userAgent: line, search: '?staff=0' }), true);
});

test('#6584: nothing happens outside LINE or when already on the parent portal', () => {
  assert.equal(shouldForceParent({ userAgent: safari }), false);
  assert.equal(shouldForceParent({ userAgent: line, hash: '#/parent' }), false);
  assert.equal(shouldForceParent({ userAgent: line, search: '?parent=1' }), false);
  assert.equal(shouldForceParent(), false);
});
