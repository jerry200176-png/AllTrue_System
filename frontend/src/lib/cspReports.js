const EXTENSION = /^(chrome|moz|safari-web|ms-browser)-extension/;
const FINGERPRINT = 'csp-report-only';

// Origin or keyword only ("inline", "eval", "blob"): a full URL can carry a student id or a token.
function originOf(uri) {
  try {
    const url = new URL(uri);
    return /^https?:$/.test(url.protocol) ? url.origin : url.protocol.replace(':', '');
  } catch {
    return uri || 'unknown';
  }
}

// Sentry adds the page URL, referrer and recent requests to every event; a CSP report needs none of them.
export function stripCspReport(event) {
  if (event.fingerprint?.[0] !== FINGERPRINT) return event;
  delete event.request;
  delete event.breadcrumbs;
  return event;
}

// Report-Only CSP (#6195): send each distinct "would be blocked" source once per page load, as one Sentry issue.
export function installCspReports(Sentry, target = document) {
  const seen = new Set();
  target.addEventListener('securitypolicyviolation', (event) => {
    if (EXTENSION.test(event.blockedURI || '') || EXTENSION.test(event.sourceFile || '')) return;
    const directive = event.effectiveDirective;
    const blocked = originOf(event.blockedURI);
    const key = `${directive} ${blocked}`;
    if (seen.has(key)) return;
    seen.add(key);
    Sentry.captureMessage('CSP report-only violation', {
      level: 'info',
      fingerprint: [FINGERPRINT],
      tags: { csp_directive: directive, csp_blocked: blocked },
    });
  });
}
