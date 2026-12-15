// Read once when an operation needs both the account and the request header from the same session.
export function readStoredSession(serialized) {
  try {
    const raw = serialized === undefined ? localStorage.getItem('alltrue_session') : serialized;
    return JSON.parse(raw || 'null');
  } catch {
    return null;
  }
}

export function getSessionUserId(candidate) {
  const id = candidate?.user?.id;
  if (typeof id !== 'string' && typeof id !== 'number') return null;
  const normalized = String(id).trim();
  return normalized || null;
}

export function isLocallyCorruptSession(candidate) {
  return candidate != null && getSessionUserId(candidate) == null;
}

export function shouldClearLocalIdentity({ event, session, responseStatus }) {
  return isLocallyCorruptSession(session)
    || event === 'SIGNED_OUT'
    || responseStatus === 401;
}

export function isCurrentAuthRevision(expected, current) {
  return expected === current;
}
