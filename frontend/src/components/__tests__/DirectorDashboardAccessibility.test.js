import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = dirname(fileURLToPath(import.meta.url));
const source = readFileSync(resolve(__dirname, '../../pages/DirectorDashboard.vue'), 'utf8');

describe('DirectorDashboard view switcher accessibility', () => {
  it('connects each view tab to its controlled panel', () => {
    expect(source).toContain('<TabsList aria-label="總覽檢視模式"');
    expect(source).toContain('<TabsTrigger value="focus"');
    expect(source).toContain('<TabsTrigger value="full"');
  });

  it('exposes both dashboard views as labelled tab panels', () => {
    expect(source).toMatch(/<TabsContent\s+as="section"\s+value="focus"/);
    expect(source).toMatch(/<TabsContent\s+as="section"\s+value="full"/);
  });

  it('keeps no-candidate leave cases actionable', () => {
    const waiveButton = source.split('\n').find((line) => line.includes('核准不補課'));
    expect(waiveButton).toBeDefined();
    expect(waiveButton).not.toContain('v-if=');
  });

  it('connects makeup candidate date tabs to the active candidate panel', () => {
    expect(source).toContain(':id="`director-candidate-date-${workflow.id}-${date}`"');
    expect(source).toContain(':aria-controls="`director-candidate-panel-${workflow.id}`"');
    expect(source).toContain('role="tabpanel"');
    expect(source).toContain(':aria-labelledby="`director-candidate-date-${workflow.id}-${selectedWorkflowCandidateDates[workflow.id]}`"');
    expect(source).toContain('tabindex="0"');
    expect(source).toContain('role="radiogroup"');
  });
});
