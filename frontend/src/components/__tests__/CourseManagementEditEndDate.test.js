import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';

describe('CourseManagement edit payload preserves EndDate for count courses (#6627)', () => {
  it('omits end_date for non-monthly courses instead of sending end_date: null', () => {
    const src = readFileSync(resolve(__dirname, '../../pages/CourseManagement.vue'), 'utf8');
    expect(src).not.toContain("end_date: form.payment_type === 'monthly' ? form.end_date || null : null");
    expect(src).toContain("...(form.payment_type === 'monthly' ? { end_date: form.end_date || null } : {})");
  });
});
