export const severityRank = { high: 3, medium: 2, low: 1, info: 0 };

export const severityLabel = (severity) => {
  const map = {
    high: '高',
    medium: '中',
    low: '低',
    info: '資訊',
  };
  return map[severity] || '資訊';
};

export const formatDateTime = (value) => {
  if (!value) return '-';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return String(value);
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  const hh = String(date.getHours()).padStart(2, '0');
  const mm = String(date.getMinutes()).padStart(2, '0');
  return `${y}-${m}-${d} ${hh}:${mm}`;
};

export const payloadOf = (item) => {
  if (!item) return {};
  if (item.Payload && typeof item.Payload === 'object') return item.Payload;
  if (typeof item.Payload === 'string') {
    try {
      return JSON.parse(item.Payload);
    } catch {
      return {};
    }
  }
  return {};
};

export const byPriority = (a, b) => {
  const aRead = a.read_at ? 1 : 0;
  const bRead = b.read_at ? 1 : 0;
  if (aRead !== bRead) return aRead - bRead;

  const aSla = String(payloadOf(a).overdue_tier || '');
  const bSla = String(payloadOf(b).overdue_tier || '');
  const slaRank = { '急件': 3, '高': 2, '中': 1 };
  const as = slaRank[aSla] ?? 0;
  const bs = slaRank[bSla] ?? 0;
  if (as !== bs) return bs - as;

  const aSeverity = severityRank[a.Severity] ?? 0;
  const bSeverity = severityRank[b.Severity] ?? 0;
  if (aSeverity !== bSeverity) return bSeverity - aSeverity;

  const aOccurred = new Date(a.OccurredAt || a.created_at || 0).getTime();
  const bOccurred = new Date(b.OccurredAt || b.created_at || 0).getTime();
  return bOccurred - aOccurred;
};
