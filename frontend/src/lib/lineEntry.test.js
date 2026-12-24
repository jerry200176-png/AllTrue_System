import { describe, expect, it } from 'vitest';
import { shouldForceParent } from './lineEntry.js';

const line = 'Mozilla/5.0 (iPhone) Mobile/15E148 Line/14.1.0';
const safari = 'Mozilla/5.0 (iPhone) Version/17.0 Mobile/15E148 Safari/604.1';

describe('shouldForceParent (#6584)', () => {
  it('sends a bare visit inside LINE, and any LIFF visit, to the parent portal', () => {
    expect(shouldForceParent({ userAgent: line })).toBe(true);
    expect(shouldForceParent({ userAgent: line, search: '?campus_id=3' })).toBe(true);
    expect(shouldForceParent({ userAgent: safari, search: '?liff.state=%2F' })).toBe(true);
    expect(shouldForceParent({ userAgent: line, search: '?staff=1&liff.state=%2F' })).toBe(true);
  });

  it('leaves the public admissions form alone inside LINE', () => {
    expect(shouldForceParent({ userAgent: line, hash: '#/admissions?branch=16' })).toBe(false);
    expect(shouldForceParent({ userAgent: line, hash: '#/admissions' })).toBe(false);
    expect(shouldForceParent({ userAgent: line, search: '?admissions=1' })).toBe(false);
  });

  it('leaves staff alone inside LINE: explicit staff visit or an existing staff sign-in', () => {
    expect(shouldForceParent({ userAgent: line, search: '?staff=1' })).toBe(false);
    expect(shouldForceParent({ userAgent: line, hasStaffSession: true })).toBe(false);
    expect(shouldForceParent({ userAgent: line, search: '?staff=0' })).toBe(true);
  });

  it('does nothing outside LINE or when already on the parent portal', () => {
    expect(shouldForceParent({ userAgent: safari })).toBe(false);
    expect(shouldForceParent({ userAgent: line, hash: '#/parent' })).toBe(false);
    expect(shouldForceParent({ userAgent: line, search: '?parent=1' })).toBe(false);
    expect(shouldForceParent()).toBe(false);
  });
});
