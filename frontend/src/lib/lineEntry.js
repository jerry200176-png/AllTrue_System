/**
 * Should this visit be sent to the parent portal? (#6584)
 * LINE's built-in browser defaults to the parent portal because a bare LIFF link carries nothing else to tell by.
 * It must not override a visit that says where it is going: the public admissions form, an explicit staff visit
 * (`staff=1`), or a device where staff are already signed in.
 */
export function shouldForceParent({ search = '', hash = '', userAgent = '', hasStaffSession = false } = {}) {
  const params = new URLSearchParams(search);
  if (hash === '#/parent' || params.get('parent') === '1') return false; // already there
  if (params.has('liff.state') || params.has('liff.id') || hash.includes('liff.state')) return true;
  if (!/Line/i.test(userAgent)) return false;
  if (isBindPath(hash)) return false;
  const admissions = hash.split('?')[0] === '#/admissions' || params.get('admissions') === '1';
  return !admissions && params.get('staff') !== '1' && !hasStaffSession;
}

/** #1442: the form behind 「綁定孩子」 in a campus's LINE chat, /#/bind?campus=<id>. */
export const isBindPath = (hash) => hash.split('?')[0] === '#/bind';
