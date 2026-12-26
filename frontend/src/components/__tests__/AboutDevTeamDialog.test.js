import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { ABOUT_DEV_TEAM } from '../AboutDevTeamDialog.vue';

describe('關於開發團隊', () => {
  const all = ABOUT_DEV_TEAM.map((r) => r.label + r.text).join('\n');

  it('names the advisers as advisers and makes no endorsement, patent or certification claim', () => {
    expect(all).toContain('技術顧問');
    expect(all).toContain('劉宇陽 副教授（臺北市立大學');
    expect(all).not.toMatch(/背書|專利|認證|保證|Fable|Astra/);
  });

  it('is reachable from the sign-in page', () => {
    const login = readFileSync(resolve(__dirname, '../../pages/Login.vue'), 'utf8');
    expect(login).toContain('data-testid="about-dev-team-open"');
    expect(login).toContain('<AboutDevTeamDialog v-model:open="aboutOpen" />');
  });
});
