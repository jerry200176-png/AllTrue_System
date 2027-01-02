import { readFileSync } from 'node:fs';
// @vitest-environment node
import { wcagContrast } from 'culori';
import { describe, expect, it } from 'vitest';

// WCAG AA text-contrast guard for design tokens. Values are read from styles.css, not hardcoded.
const css = readFileSync('src/styles.css', 'utf8');

function tokens(selector, inherited = {}) {
  const start = css.indexOf(`${selector} {`);
  const body = css.slice(start, css.indexOf('\n}', start));
  const own = Object.fromEntries([...body.matchAll(/--([\w-]+):\s*(#[0-9a-fA-F]{3,8}\b|var\(--[\w-]+\))/g)].map((m) => [m[1], m[2]]));
  const all = { ...inherited, ...own };
  // Resolve one-level aliases such as `--ds-warning-text: var(--ds-warning)`.
  const resolved = Object.entries(all).map(([k, v]) => [k, v.startsWith('var(') ? all[v.slice(6, -1)] : v]);
  return Object.fromEntries(resolved.filter(([, v]) => typeof v === 'string' && v.startsWith('#')));
}

const light = tokens(':root');
const themes = { light, dark: tokens('[data-theme="dark"]', light) };
// [foreground token, background token]
const TEXT_PAIRS = [
  ['ds-ink', 'ds-canvas'],
  ['ds-ink', 'ds-canvas-soft'],
  ['ds-ink-secondary', 'ds-canvas'],
  ['ds-ink-mute', 'ds-canvas'],
  ['ds-ink-mute', 'ds-canvas-soft'],
  ['ds-ink-mute', 'ds-surface-2'],
  ['ds-primary-text', 'ds-canvas'],
  ['ds-primary-text', 'ds-canvas-soft'],
  ['ds-info', 'ds-canvas'],
  ['ds-info', 'ds-canvas-soft'],
  ['ds-on-brand', 'ds-primary-soft'],
  // #3931: status text on its own wash (badges, inline alerts)
  ['ds-success-text', 'ds-success-wash'],
  ['ds-warning-text', 'ds-warning-wash'],
  ['ds-danger-text', 'ds-danger-wash'],
];

describe('design token text contrast >= 4.5 (WCAG AA)', () => {
  for (const [theme, t] of Object.entries(themes)) {
    for (const [fg, bg] of TEXT_PAIRS) {
      it(`${theme}: ${fg} on ${bg}`, () => {
        expect(t[fg], `${fg} missing`).toBeTruthy();
        expect(t[bg], `${bg} missing`).toBeTruthy();
        expect(wcagContrast(t[fg], t[bg])).toBeGreaterThanOrEqual(4.5);
      });
    }
  }
});

it('light: ds-info on ds-info-wash (status pills) >= 4.5', () => {
  expect(wcagContrast(themes.light['ds-info'], themes.light['ds-info-wash'])).toBeGreaterThanOrEqual(4.5);
});

// Structural guard: any rule painting the warm soft fill must also set the on-brand foreground
// (orange or inherited text on that fill fails AA in both themes).
it('warm soft fills always set color: var(--ds-on-brand)', async () => {
  const { globSync } = await import('node:fs');
  const files = [...globSync('src/**/*.vue'), 'src/styles.css'];
  const bad = [];
  for (const f of files) {
    for (const m of readFileSync(f, 'utf8').matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
      if (/background(-color)?\s*:\s*var\(--(primary-light|ds-primary-soft)\b/.test(m[2])
        && !/(^|[;\s])color\s*:\s*var\(--ds-on-brand\)/.test(m[2])) bad.push(`${f}: ${m[1].trim().slice(-60)}`);
    }
  }
  expect(bad).toEqual([]);
});

// #6993: without Tailwind preflight, native <button> falls back to browser black text (`rgb(0,0,0)`)
// on dark-mode surfaces unless `:where(button[data-slot])` sets `color: var(--ui-foreground)` at zero specificity
// (avoiding `!important` `tw:text-foreground` on outline/ghost variants, which would clobber semantic `.action-btn.*` colors).
it('ui.css sets button[data-slot] text color to var(--ui-foreground) at zero specificity without clobbering outline/ghost semantic colors (#6993)', () => {
  const buttonSrc = readFileSync('src/components/ui/button/index.js', 'utf8');
  const uiCss = readFileSync('src/ui.css', 'utf8');
  const resetBlock = uiCss.match(/:where\(button\[data-slot\]\)\s*\{([^}]*)\}/)?.[1] || '';
  expect(resetBlock).toMatch(/(^|[;\s])color\s*:\s*var\(--ui-foreground\)\s*;/);
  const variantBlock = buttonSrc.match(/variant:\s*\{([\s\S]*?)\n\s*\},\s*\n\s*size:/)?.[1] || '';
  expect(variantBlock).toBeTruthy();
  for (const name of ['outline', 'ghost']) {
    const m = variantBlock.match(new RegExp(`${name}:\\s*(?:'([^']+)'|"([^"]+)")`));
    const classes = m?.[1] || m?.[2] || '';
    expect(classes, `button variant "${name}" missing`).toBeTruthy();
    expect(classes, `button variant "${name}" must not force !important tw:text-foreground`).not.toMatch(/(?:^|\s)tw:text-foreground(?:\s|$)/);
  }
});
