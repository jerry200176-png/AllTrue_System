import { describe, expect, it, vi } from 'vitest';
import { installCspReports } from './cspReports';

function setup() {
  const target = new EventTarget();
  const Sentry = { captureMessage: vi.fn() };
  installCspReports(Sentry, target);
  const violate = (fields) => target.dispatchEvent(Object.assign(new Event('securitypolicyviolation'), { sourceFile: '', ...fields }));
  return { Sentry, violate };
}

describe('installCspReports', () => {
  it('reports each blocked source once, without the path or query', () => {
    const { Sentry, violate } = setup();
    violate({ effectiveDirective: 'connect-src', blockedURI: 'https://evil.example/students/249?token=abc' });
    violate({ effectiveDirective: 'connect-src', blockedURI: 'https://evil.example/other' });
    expect(Sentry.captureMessage).toHaveBeenCalledTimes(1);
    const [, options] = Sentry.captureMessage.mock.calls[0];
    expect(options.tags).toEqual({ csp_directive: 'connect-src', csp_blocked: 'https://evil.example' });
    expect(JSON.stringify(Sentry.captureMessage.mock.calls)).not.toMatch(/249|token/);
  });

  it('keeps keywords such as inline and ignores browser extensions', () => {
    const { Sentry, violate } = setup();
    violate({ effectiveDirective: 'script-src-elem', blockedURI: 'inline' });
    violate({ effectiveDirective: 'script-src-elem', blockedURI: 'chrome-extension://abc/x.js' });
    violate({ effectiveDirective: 'script-src-elem', blockedURI: 'inline', sourceFile: 'moz-extension://abc/x.js' });
    expect(Sentry.captureMessage).toHaveBeenCalledTimes(1);
    expect(Sentry.captureMessage.mock.calls[0][1].tags.csp_blocked).toBe('inline');
  });
});
