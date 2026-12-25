import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

const source = readFileSync(resolve(__dirname, '../../pages/SmartCalendar.vue'), 'utf8');

// #6612: the retired create/edit form worked out purchased - used and sent it to the server as the balance.
// Applies to single contracts and shared-plan members alike: a browser is never the source of a balance.
describe('smart calendar never sends a lesson balance', () => {
  it('has no payload that carries remaining_sessions or sessions_used', () => {
    expect(source).not.toMatch(/payload\.(remaining_sessions|sessions_used)\s*=/);
  });

  it('creates courses only through the shared scheduler, not the retired student-classes insert', () => {
    expect(source).toContain('@success="handleUniversalSchedulerSuccess"');
    expect(source).not.toMatch(/from\('student-classes'\)\s*\.(insert|update)\(/);
  });
});
