import assert from 'node:assert/strict';
import test from 'node:test';
import { installCspReports, stripCspReport } from './cspReports.js';

function setup() {
  const target = new EventTarget();
  const calls = [];
  installCspReports({ captureMessage: (...args) => calls.push(args) }, target);
  const violate = (fields) => target.dispatchEvent(Object.assign(new Event('securitypolicyviolation'), { sourceFile: '', ...fields }));
  const blocked = () => calls.map(([, options]) => options.tags.csp_blocked);
  return { calls, violate, blocked };
}

test('reports each blocked source once, without the path or query', () => {
  const { calls, violate } = setup();
  violate({ effectiveDirective: 'connect-src', blockedURI: 'https://evil.example/students/249?token=abc' });
  violate({ effectiveDirective: 'connect-src', blockedURI: 'https://evil.example/other' });
  assert.equal(calls.length, 1);
  assert.deepEqual(calls[0][1].tags, { csp_directive: 'connect-src', csp_blocked: 'https://evil.example' });
  assert.doesNotMatch(JSON.stringify(calls), /249|token/);
});

test('names blob and data sources by scheme and an empty source as unknown', () => {
  const { violate, blocked } = setup();
  for (const blockedURI of ['blob:https://app.example/uuid', 'data', '']) violate({ effectiveDirective: 'img-src', blockedURI });
  assert.deepEqual(blocked(), ['blob', 'data', 'unknown']);
});

test('keeps keywords such as inline and ignores browser extensions', () => {
  const { violate, blocked } = setup();
  violate({ effectiveDirective: 'script-src-elem', blockedURI: 'inline' });
  violate({ effectiveDirective: 'script-src-elem', blockedURI: 'chrome-extension://abc/x.js' });
  violate({ effectiveDirective: 'script-src-attr', blockedURI: 'inline', sourceFile: 'moz-extension://abc/x.js' });
  assert.deepEqual(blocked(), ['inline']);
});

test('drops the page URL and breadcrumbs from CSP events only', () => {
  const extra = { request: { url: 'https://app.example/?token=abc' }, breadcrumbs: [{ data: 'x' }] };
  assert.deepEqual(stripCspReport({ message: 'm', fingerprint: ['csp-report-only'], ...extra }), { message: 'm', fingerprint: ['csp-report-only'] });
  const other = { message: 'boom', ...extra };
  assert.equal(stripCspReport(other), other);
});
