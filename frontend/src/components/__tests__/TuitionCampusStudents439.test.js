import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { expect, it } from 'vitest';

// Run the page's actual loader with synthetic adapters, without mounting the whole page.
const source = readFileSync(resolve(__dirname, '../../pages/TuitionCollectionPage.vue'), 'utf8');
const body = source.slice(source.indexOf('let campusStudentsSeq'), source.indexOf('// ↑/↓ in the drawer'));

const makeLoader = Function('props', 'campusStudents', 'authedFetch', 'currentVisit', `${body}; return loadCampusStudents;`);

it('in-app439 a slow reply for the previous campus cannot refill the charge picker', async () => {
  const pending = {};
  const props = { branchId: 5 };
  const campusStudents = { value: [{ id: 99, name: '舊的' }] };
  const authedFetch = (url) => new Promise((done) => { pending[new URLSearchParams(url.split('?')[1]).get('branch_id')] = done; });
  const load = makeLoader(props, campusStudents, authedFetch, () => true);
  const reply = (rows) => ({ json: async () => ({ data: rows }) });

  const first = load();
  expect(campusStudents.value).toEqual([]);
  props.branchId = 6;
  const second = load();
  pending['6'](reply([{ id: 2, name: '六號學生', enable: 1 }]));
  await second;
  pending['5'](reply([{ id: 1, name: '五號學生', enable: 1 }])); // campus 5 answers last
  await first;
  expect(campusStudents.value).toEqual([{ id: 2, name: '六號學生' }]);
});

it('in-app439 ignores a reply after the visit ends, even without a second load', async () => {
  let current = true;
  let requests = 0;
  const campusStudents = { value: [] };
  const load = makeLoader({ branchId: 5 }, campusStudents, async () => {
    requests++;
    return { json: async () => {
      current = false;
      return { data: [{ id: 1, name: '合成學生', enable: 1 }] };
    } };
  }, () => current);

  await load();
  expect(campusStudents.value).toEqual([]);
  await load();
  expect(requests).toBe(1);
});
