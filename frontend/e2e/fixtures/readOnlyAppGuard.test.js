// @vitest-environment node
import { describe, it, expect } from 'vitest';
import { createEnvelope, serializeEnvelope } from '@sentry/core';
import {
  appOriginOf,
  isAppOriginUrl,
  classifyAppRequest,
  classifySentryEnvelope,
  installReadOnlyAppGuard,
  isKnownPostRead,
  isKnownBlockedStatefulRead,
  unexpectedCreateEntryRequests,
} from './readOnlyAppGuard.js';

const APP = appOriginOf('https://app.example.test/some/path?x=1');

describe('readOnlyAppGuard', () => {
  it('derives the app origin only from http(s) base URLs', () => {
    expect(APP).toBe('https://app.example.test');
    expect(appOriginOf('https://APP.example.test:443/')).toBe('https://app.example.test');
    expect(appOriginOf('')).toBe('');
    expect(appOriginOf(undefined)).toBe('');
    expect(appOriginOf('not a url')).toBe('');
    expect(appOriginOf('about:blank')).toBe('');
  });

  it('matches the exact app origin only', () => {
    expect(isAppOriginUrl(APP, 'https://app.example.test/api/v1/x')).toBe(true);
    expect(isAppOriginUrl(APP, new URL('https://app.example.test/login'))).toBe(true);
    expect(isAppOriginUrl(APP, 'http://app.example.test/api/v1/x')).toBe(false);
    expect(isAppOriginUrl(APP, 'https://app.example.test:8443/api/v1/x')).toBe(false);
    expect(isAppOriginUrl(APP, 'https://evil.app.example.test/api/v1/x')).toBe(false);
    expect(isAppOriginUrl(APP, 'https://app.example.test.evil.com/api/v1/x')).toBe(false);
    expect(isAppOriginUrl('', 'https://app.example.test/api/v1/x')).toBe(false);
  });

  it('(a) blocks writes to the app origin, API or not', () => {
    for (const method of ['POST', 'PUT', 'PATCH', 'DELETE', 'post']) {
      expect(classifyAppRequest(APP, method, 'https://app.example.test/api/v1/schedules/1')).toBe('block');
    }
    expect(classifyAppRequest(APP, 'POST', 'https://app.example.test/login')).toBe('block');
    expect(classifyAppRequest(APP, 'PUT', 'https://app.example.test/api/v1/adoption/events')).toBe('block');
  });

  it('allows reads and stubs adoption telemetry on the app origin', () => {
    for (const method of ['GET', 'HEAD', 'OPTIONS']) {
      expect(classifyAppRequest(APP, method, 'https://app.example.test/api/v1/schedules')).toBe('allow');
    }
    expect(classifyAppRequest(APP, 'POST', 'https://app.example.test/api/v1/adoption/events')).toBe('stub-telemetry');
  });

  it('blocks report reads that clear unread state, including the admin alias and a cast detail id', () => {
    const paths = [
      '/api/v1/bugs?status=logged&branch_id=1', '/api/v1/bugs/', '/api/v1/admin/bug-reports?branch_id=1',
      '/api/v1/bugs/17%252Fnote', '/api/v1/%62ugs/17%252fnote',
      '/api/v1/bugs/17%5Cnote', '/api/v1/bugs/17%5cnote/', '/api/v1/%62ugs/17%255cnote',
      '/index.php/api/v1/bugs', '/index.php/api/v1/admin/bug-reports', '/index.php/api/v1/bugs/17',
      '/index.php/api/v1/bugs/17%5Cnote', '/index.php//api/v1/bugs/17/',
      '/api/v1/bugs/17', '/api/v1/bugs/17/', '/api/v1/bugs/17extra', '/api/v1/%62ugs/%31%37',
      '/api//v1/bugs//17', '/api/v1/skip%2f..%2fbugs', '/api%2Fv1%2Fadmin%2Fbug-reports',
    ];
    for (const method of ['GET', 'HEAD', 'get']) {
      for (const path of paths) expect(classifyAppRequest(APP, method, APP + path), path).toBe('block');
    }
    for (const path of ['/api/v1/bugs/unread-badge?branch_id=1', '/api/v1/bugs/open-on-page?page_key=students',
      '/index.php/api/v1/bugs/unread-badge', '/index.php/api/v1/bugs/open-on-page',
      '/api/v1/triage/bug-reports/17', '/api/v1/bugs-other', '/api/v1/admin/bug-reports-other']) {
      expect(classifyAppRequest(APP, 'GET', APP + path), path).toBe('allow');
    }
    expect(classifyAppRequest(APP, 'OPTIONS', APP + '/api/v1/bugs')).toBe('allow');
    expect(classifyAppRequest(APP, 'GET', 'https://other.example.test/api/v1/bugs')).toBe('allow');
    const detail = { method: 'HEAD', origin: APP, path: '/api/v1/bugs/17' };
    const write = { method: 'POST', origin: APP, path: '/api/v1/bugs/mark-inbox-seen' };
    expect(isKnownBlockedStatefulRead(APP, detail)).toBe(true);
    expect(unexpectedCreateEntryRequests(APP, [detail, write])).toEqual([write]);
  });

  it('blocks known class-session materializers before allowing GET/HEAD, including routed path spellings (#528)', () => {
    const paths = [
      '/api/v1/class-sessions', '/api/v1/class-sessions?branch_id=1', '/api/v1/class-sessions///',
      '/api/v1/class-sessions/projection?start=2026-09-01&end=2026-09-30',
      '/api/v1/class-sessions/projection/', '/api/v1/%63lass-sessions',
      '/api/v1/class%2dsessions/%70rojection%2f', '/api%2Fv1%2Fclass-sessions',
      '/api//v1//class-sessions//projection/', '/api/v1/unused%2f..%2fclass-sessions',
      '/api/v1/%2563lass-sessions',
    ];
    for (const method of ['GET', 'HEAD', 'get']) {
      for (const path of paths) expect(classifyAppRequest(APP, method, APP + path), path).toBe('block');
    }
    for (const path of ['/api/v1/learning-records?branch_id=1', '/api/v1/class-sessions/7/recovery',
      '/api/v1/class-sessions-other', '/api/v1/class-sessions/projection-other']) {
      expect(classifyAppRequest(APP, 'GET', APP + path), path).toBe('allow');
    }
    expect(classifyAppRequest(APP, 'GET', 'https://other.example.test/api/v1/class-sessions')).toBe('allow');
    expect(classifyAppRequest(APP, 'OPTIONS', APP + '/api/v1/class-sessions')).toBe('allow');
    expect(isKnownPostRead(APP, { method: 'GET', origin: APP, path: '/api/v1/class-sessions' })).toBe(false);
  });

  it('(b) blocks Sentry and other third-party HTTP writes before redirects', () => {
    expect(classifyAppRequest(APP, 'POST', 'https://o123.ingest.sentry.io/api/456/envelope/')).toBe('block');
    expect(classifyAppRequest(APP, 'POST', 'https://o123.ingest.us.sentry.io/api/456/envelope/')).toBe('block');
    expect(classifyAppRequest(APP, 'POST', 'https://www.google-analytics.com/g/collect')).toBe('block');
    expect(classifyAppRequest(APP, 'DELETE', 'https://cdn.example.com/api/v1/x')).toBe('block');
    expect(classifyAppRequest(APP, 'POST', 'https://other.example.test/api/v1/adoption/events')).toBe('block');
    expect(classifyAppRequest('', 'POST', 'https://other.example.test/api/v1/x')).toBe('block');
    for (const method of ['GET', 'HEAD', 'OPTIONS']) {
      expect(classifyAppRequest(APP, method, 'https://other.example.test/read')).toBe('allow');
    }
    expect(classifyAppRequest(APP, 'POST', 'data:text/plain,synthetic')).toBe('ignore');
    expect(classifyAppRequest(APP, 'POST', 'not a url')).toBe('ignore');
  });

  it('classifies only a single transaction envelope from its framing and payload type', () => {
    const transaction = Buffer.from('{"event_id":"1"}\n{"type":"transaction"}\n{"type":"transaction","transaction":"safe"}\n');
    expect(classifySentryEnvelope(transaction)).toBe('transaction');
    expect(classifySentryEnvelope(Buffer.from('{"event_id":"1"}\n{"type":"event"}\n{"exception":{"values":[]}}\n'))).toBe('error');
    expect(classifySentryEnvelope(Buffer.from('{}\n{"type":"transaction"}\n{"type":"error","exception":{}}\n'))).toBe('error');
    expect(classifySentryEnvelope(Buffer.from('{}\n{"type":"transaction"}\n{"type":"transaction"}\n{"type":"event"}\n{}\n'))).toBe('mixed');
    expect(classifySentryEnvelope(Buffer.from('{}\n{"type":"attachment"}\n{}\n'))).toBe('unknown');
    expect(classifySentryEnvelope(Buffer.from('{}\n{"type":"transaction"}\n'))).toBe('malformed');
    for (const level of ['error', 'fatal']) {
      const payload = Buffer.from(JSON.stringify({ type: 'transaction', level, transaction: 'private' }));
      expect(classifySentryEnvelope(Buffer.concat([
        Buffer.from(`{}\n{"type":"transaction","length":${payload.length}}\n`), payload, Buffer.from('\n'),
      ]))).toBe('error');
    }
    const unicode = Buffer.from(JSON.stringify({ type: 'transaction', transaction: '課程測試' }));
    const sdkEnvelope = createEnvelope({}, [[{ type: 'transaction', length: unicode.length }, unicode]]);
    const serializedBySdk = Buffer.from(serializeEnvelope(sdkEnvelope));
    expect(serializedBySdk.at(-1)).not.toBe(10);
    expect(classifySentryEnvelope(serializedBySdk)).toBe('transaction');
    expect(classifySentryEnvelope(Buffer.concat([
      Buffer.from(`{}\n{"type":"transaction","length":${unicode.length}}\n`), unicode, Buffer.from('\n'),
    ]))).toBe('transaction');
    expect(classifySentryEnvelope(Buffer.concat([
      Buffer.from(`{}\n{"type":"transaction","length":${unicode.length - 1}}\n`), unicode, Buffer.from('\n'),
    ]))).toBe('malformed');
    expect(classifySentryEnvelope(Buffer.concat([
      Buffer.from(`{}\n{"type":"transaction","length":${unicode.length}}\n`), unicode, Buffer.from('x'),
    ]))).toBe('malformed');
    expect(classifySentryEnvelope(Buffer.from('{}\r\n{"type":"transaction"}\r\n{"type":"transaction"}'))).toBe('transaction');
    expect(classifySentryEnvelope(Buffer.from(`{}\n{"type":"transaction","length":${unicode.length}}\n${unicode.toString('utf8')}`))).toBe('transaction');
    expect(classifySentryEnvelope(Buffer.from('{}\n{"type":"transaction"}\n{}\nnoise'))).toBe('malformed');
    expect(classifySentryEnvelope(Buffer.alloc(1024 * 1024 + 1))).toBe('oversize');
  });

  it('accepts only the exact official HTTPS numeric Sentry envelope endpoint when opted in', () => {
    const allowed = 'https://o123.ingest.us.sentry.io/api/456/envelope/';
    expect(classifyAppRequest(APP, 'POST', allowed, { allowTransactionTelemetry: true })).toBe('inspect-telemetry');
    for (const url of [
      'http://o123.ingest.us.sentry.io/api/456/envelope/',
      'https://o123.ingest.us.sentry.io.evil.test/api/456/envelope/',
      'https://o123.ingest.us.sentry.io@evil.test/api/456/envelope/',
      'https://key@o123.ingest.us.sentry.io/api/456/envelope/',
      'https://o123.ingest.us.sentry.io/api/456/envelope/extra',
      'https://o123.ingest.us.sentry.io/api/x/envelope/',
      'https://o123.ingest.us.sentry.io:4443/api/456/envelope/',
    ]) expect(classifyAppRequest(APP, 'POST', url, { allowTransactionTelemetry: true })).toBe('block');
    expect(classifyAppRequest(APP, 'PUT', allowed, { allowTransactionTelemetry: true })).toBe('block');
    expect(classifyAppRequest(APP, 'POST', allowed)).toBe('block');
  });

  it('knows a POST read only by exact method, app origin and path', () => {
    const read = { method: 'POST', origin: APP, path: '/api/v1/student-classes/session-dates' };
    expect(isKnownPostRead(APP, read)).toBe(true);
    expect(isKnownPostRead(APP, { ...read, method: 'PUT' })).toBe(false);
    expect(isKnownPostRead(APP, { ...read, origin: 'https://other.example.test' })).toBe(false);
    expect(isKnownPostRead(APP, { ...read, path: '/api/v1/student-classes/session-dates/1' })).toBe(false);
    expect(isKnownPostRead('', read)).toBe(false);
  });

  it('create-entry counts blocked stateful reads but still rejects business write methods', () => {
    const known = { method: 'GET', origin: APP, path: '/api/v1/%63lass-sessions/' };
    const projection = { method: 'HEAD', origin: APP, path: '/api/v1/class-sessions/projection' };
    const postRead = { method: 'POST', origin: APP, path: '/api/v1/student-classes/session-dates' };
    expect(isKnownBlockedStatefulRead(APP, known)).toBe(true);
    expect(isKnownBlockedStatefulRead(APP, projection)).toBe(true);
    expect(isKnownBlockedStatefulRead(APP, { ...known, origin: 'https://other.example.test' })).toBe(false);
    expect(isKnownBlockedStatefulRead(APP, undefined)).toBe(false);
    expect(unexpectedCreateEntryRequests(APP, [known, projection, postRead])).toEqual([]);
    for (const method of ['POST', 'PUT', 'PATCH', 'DELETE']) {
      const write = { method, origin: APP, path: '/api/v1/student-classes' };
      expect(isKnownBlockedStatefulRead(APP, { ...known, method })).toBe(false);
      expect(unexpectedCreateEntryRequests(APP, [write])).toEqual([write]);
    }
  });

  it('records blocked HTTP writes from every origin', async () => {
    let predicate;
    let handler;
    const context = { route: async (p, h) => { predicate = p; handler = h; } };
    const blocked = await installReadOnlyAppGuard(context, APP);

    expect(predicate(new URL('https://o123.ingest.sentry.io/api/456/envelope/'))).toBe(true);
    expect(predicate(new URL('https://app.example.test/api/v1/schedules'))).toBe(true);
    expect(predicate(new URL('data:text/plain,synthetic'))).toBe(false);

    const calls = [];
    const route = (method, url) => ({
      request: () => ({ method: () => method, url: () => url }),
      abort: async (reason) => calls.push(['abort', reason]),
      fulfill: async (opts) => calls.push(['fulfill', opts.status]),
      continue: async () => calls.push(['continue']),
    });
    await handler(route('GET', 'https://app.example.test/api/v1/schedules'));
    await handler(route('POST', 'https://app.example.test/api/v1/adoption/events'));
    await handler(route('PATCH', 'https://app.example.test/api/v1/schedules/9'));
    await handler(route('POST', 'https://app.example.test/api/v1/student-classes/session-dates?branch_id=1'));

    expect(calls).toEqual([['continue'], ['fulfill', 204], ['abort', 'blockedbyclient'], ['abort', 'blockedbyclient']]);
    expect(blocked).toEqual([
      { method: 'PATCH', origin: APP, path: '/api/v1/schedules/9' },
      { method: 'POST', origin: APP, path: '/api/v1/student-classes/session-dates' },
    ]);
    // A known POST read is still aborted; only a spec that opts in may count it.
    expect(blocked.map((entry) => isKnownPostRead(APP, entry))).toEqual([false, true]);
    // This is the afterEach assertion the acceptance spec uses; a write fails it.
    expect(() => expect(blocked).toEqual([])).toThrow();
  });

  it('fulfills only transaction envelopes locally and blocks every other envelope', async () => {
    let handler;
    const context = { route: async (_predicate, registered) => { handler = registered; } };
    const blocked = await installReadOnlyAppGuard(context, APP, { allowTransactionTelemetry: true });
    const calls = [];
    const route = (body) => ({
      request: () => ({ method: () => 'POST', url: () => 'https://o123.ingest.sentry.io/api/456/envelope/', postDataBuffer: () => body }),
      abort: async () => calls.push('abort'),
      fulfill: async ({ status }) => calls.push(`fulfill:${status}`),
      continue: async () => calls.push('continue'),
    });
    await handler(route(Buffer.from('{}\n{"type":"transaction"}\n{"type":"transaction"}\n')));
    await handler(route(Buffer.from('{}\n{"type":"event"}\n{"exception":{}}\n')));
    expect(calls).toEqual(['fulfill:204', 'abort']);
    expect(blocked.telemetryCounts).toMatchObject({ transaction: 1, error: 1 });
    expect(blocked).toEqual([{ method: 'POST', origin: 'https://o123.ingest.sentry.io', path: '/api/456/envelope/' }]);
  });
});
