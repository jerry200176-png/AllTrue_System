import { describe, it, expect } from 'vitest';
import {
  nextTrueFitStage,
  nextTrueFitStageCta,
  seedDiagnosisFromObservation,
  seedRemediationFromDiagnosis,
  seedMasteryFromRemediation,
  TRUEFIT_LOOP_STAGES,
  deriveSessionStagePresence,
  suggestedSessionStage,
  stagePresenceFromPayload,
  formatSessionProgressStrip,
  canContinueFromStage,
  shouldApplyContinuumSeed,
} from '../../lib/truefitLoop.js';

describe('truefitLoop continuum', () => {
  it('orders the same-session learning loop', () => {
    expect(TRUEFIT_LOOP_STAGES).toEqual([
      'prep',
      'observe',
      'diagnose',
      'remediate',
      'mastery',
    ]);
    expect(nextTrueFitStage('prep')).toBe('observe');
    expect(nextTrueFitStage('observe')).toBe('diagnose');
    expect(nextTrueFitStage('diagnose')).toBe('remediate');
    expect(nextTrueFitStage('remediate')).toBe('mastery');
    expect(nextTrueFitStage('mastery')).toBeNull();
    expect(nextTrueFitStageCta('prep')).toBe('進入課堂觀察');
    expect(nextTrueFitStageCta('mastery')).toBe('返回今日課程');
  });

  it('seeds diagnosis from observation hypotheses', () => {
    const seed = seedDiagnosisFromObservation({
      student_moves: ['把分母相加'],
      misconception_hypotheses: [{
        label: '分母相加',
        what_student_seemed_to_believe: '分數加減把分母相加',
        what_to_check_next: '給同分母對照題',
      }],
      struggle_signals: [],
    });
    expect(seed.primary_misconception.label).toBe('分母相加');
    expect(seed.recommended_checks).toContain('給同分母對照題');
    expect(seed.supporting_signals).toContain('把分母相加');
  });

  it('seeds remediation and mastery from prior stage payloads', () => {
    const rem = seedRemediationFromDiagnosis({
      teacher_decision: 'accepted',
      primary_misconception: {
        label: '分母相加',
        statement: 'x',
        why_it_fits_observation: 'y',
        linked_brief_objective: '通分',
      },
      recommended_checks: ['對照題'],
    });
    expect(rem.target_misconception_label).toBe('分母相加');
    expect(rem.material_anchors).toContain('通分');

    const mas = seedMasteryFromRemediation({
      teacher_decision: 'accepted',
      target_misconception_label: '分母相加',
      success_criteria: ['能正確通分'],
    });
    expect(mas.target_misconception_label).toBe('分母相加');
    expect(mas.retrieval_prompt).toBe('能正確通分');
  });

  it.each(['pending', 'rejected', 'edited', undefined])('does not carry a %s decision forward', (decision) => {
    const diagnosis = { teacher_decision: decision, primary_misconception: { label: '分母相加' } };
    const remediation = { teacher_decision: decision, target_misconception_label: '分母相加' };
    expect(seedRemediationFromDiagnosis(diagnosis)).toBeNull();
    expect(seedMasteryFromRemediation(remediation)).toBeNull();
  });

  it('returns null for null or partial prior payloads (fail closed)', () => {
    expect(seedDiagnosisFromObservation(null)).toBeNull();
    expect(seedDiagnosisFromObservation({})).toBeNull();
    expect(seedDiagnosisFromObservation({
      misconception_hypotheses: [{ label: '', what_student_seemed_to_believe: '' }],
      struggle_signals: [],
    })).toBeNull();
    expect(seedRemediationFromDiagnosis(null)).toBeNull();
    expect(seedRemediationFromDiagnosis({ primary_misconception: { label: '' } })).toBeNull();
    expect(seedMasteryFromRemediation(null)).toBeNull();
    expect(seedMasteryFromRemediation({ target_misconception_label: '  ' })).toBeNull();
  });

  it('distinguishes empty, saved and unconfirmed progress from individual reads', () => {
    expect(stagePresenceFromPayload({ data: null })).toBe('empty');
    expect(stagePresenceFromPayload({ data: { id: 12 } })).toBe('saved');
    expect(Object.values(deriveSessionStagePresence({}))).toEqual(Array(5).fill('unknown'));
    const presence = deriveSessionStagePresence({
      observe: { data: { id: 7, observation: {} } },
      diagnose: { data: null },
    });
    expect(presence.prep).toBe('unknown');
    expect(presence.observe).toBe('saved');
    expect(presence.diagnose).toBe('empty');
    expect(formatSessionProgressStrip(presence)).toContain('觀察·已存');
    expect(formatSessionProgressStrip(presence)).toContain('診斷·尚未');
  });

  it('suggests only an uninterrupted sequence in all 243 combinations', () => {
    const allowed = new Map([
      ['eeeee', 'prep'], ['seeee', 'observe'], ['sseee', 'diagnose'],
      ['sssee', 'remediate'], ['sssse', 'mastery'],
    ]);
    const accepted = { teacher_decision: 'accepted' };
    const payloads = {
      diagnose: { data: { ...accepted, diagnosis: accepted } },
      remediate: { data: { ...accepted, remediation: accepted } },
    };
    const states = ['saved', 'empty', 'unknown'];
    for (let code = 0; code < 243; code++) {
      const row = TRUEFIT_LOOP_STAGES.map((key, i) => [key, states[Math.floor(code / (3 ** i)) % 3]]);
      const pattern = row.map(([, value]) => value[0]).join('');
      expect(suggestedSessionStage(Object.fromEntries(row), payloads), pattern).toBe(allowed.get(pattern) ?? null);
    }
  });

  it('gates continuum CTAs and seed overwrite fail-closed', () => {
    expect(canContinueFromStage({ stage: 'prep', hasBrief: false })).toBe(false);
    expect(canContinueFromStage({ stage: 'prep', hasBrief: true })).toBe(true);
    expect(canContinueFromStage({ stage: 'observe', savedRecordId: null })).toBe(false);
    expect(canContinueFromStage({ stage: 'observe', savedRecordId: 9 })).toBe(true);
    expect(canContinueFromStage({ stage: 'mastery', savedRecordId: 3 })).toBe(true);
    expect(shouldApplyContinuumSeed({ savedRecordId: 1, seed: { a: 1 } })).toBe(false);
    expect(shouldApplyContinuumSeed({ savedRecordId: null, seed: null })).toBe(false);
    expect(shouldApplyContinuumSeed({ savedRecordId: null, seed: { a: 1 } })).toBe(true);
  });
});
