import { describe, expect, it } from 'vitest';
import {
  editabilityActionDescription,
  editabilityActionLabel,
  editabilityFieldLabel,
  editabilityNextStepForError,
  editabilityNextStepLabel,
  editabilityReasonSummary,
} from '../../../lib/courseEditability';

describe('course editability copy', () => {
  it('turns protected state codes into an actionable director instruction', () => {
    const reason = {
      message: '已有扣堂紀錄。',
      next_step: 'contract_adjustment',
    };

    expect(editabilityReasonSummary(reason)).toBe('已有扣堂紀錄。');
    expect(editabilityActionLabel('contract_adjustment')).toBe('合約／堂次調整');
    expect(editabilityNextStepForError({ code: 'billing_contract_locked', locked_fields: ['SessionCount'] })).toBe('contract_adjustment');
    expect(editabilityFieldLabel('sessions_purchased')).toBe('購買堂數');
    expect(editabilityNextStepForError({ code: 'payment_record_locked' })).toBe('void_payment');
    expect(editabilityNextStepLabel('unknown')).toBe('');
    expect(editabilityActionDescription('transfer_sessions')).toContain('評量紀錄');
  });
});
