// #6612 step 4: screens show the lesson counts the server sends; they do not add or subtract them.
// Same shape as FIT-19 in scripts/arch-fitness-check.mjs: count the places, the count may only go down.
// ponytail: name-based (…sessions / …lessons / …purchased / …remaining / …used on either side of + or -);
// a count held in another name is missed. A new screen needs a number: ask the server for it.
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

/** Lower this when places go away. Raising it means a screen started counting lessons by itself. */
const BASELINE = 30;

const NAME = String.raw`(?:[\w$]*(?:[sS]essions?|[lL]essons?|[pP]urchased|[rR]emaining|Used|_used)|\bused|\bpool(?:Total|Taught))\b(?:\.value)?`;
const TAIL = String.raw`(?:\([^()\n]*\))?(?: \?\? \d+)?\)*`; // call arguments, `?? 0`, closing brackets
const LEFT = new RegExp(String.raw`${NAME}${TAIL} [-+]=? [\w$(]`, 'g');
const RIGHT = new RegExp(String.raw`[\w$)\]] [-+]=? \(*(?:[\w$]+[(.]|\?\.)*${NAME}`, 'g');

const SORT = /\b\w+\.(\w+)(?: \?\? \w+)?\)? - \(?\w+\.\1\b/g; // a.x - b.x orders rows, it shows nothing

const SRC = fileURLToPath(new URL('..', import.meta.url));

const files = (dir) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
  const p = path.join(dir, e.name);
  if (e.isDirectory()) return e.name === '__tests__' ? [] : files(p);
  return /\.(js|ts|vue)$/.test(e.name) && !/\.(test|spec|generated)\./.test(e.name) ? [p] : [];
});

/** Line numbers that do arithmetic on a lesson count; comment lines do not count. */
export const lessonArithmeticLines = (source) => source
  .replace(/\/\*[\s\S]*?\*\/|<!--[\s\S]*?-->/g, (c) => c.replace(/[^\n]/g, ''))
  .split('\n')
  .flatMap((line, i) => {
    const code = line.replace(/(^|\s)\/\/.*$/, '').replace(SORT, '');
    return code.search(LEFT) >= 0 || code.search(RIGHT) >= 0 ? [i + 1] : [];
  });

test('the pattern sees lesson arithmetic and nothing else', () => {
  for (const code of [
    'const used = total - remaining;',
    'Math.max(0, purchased - usedSessions)',
    'getPurchasedSessions(c) - getUsedSessions(c)',
    'const left = total - (course.remaining_sessions ?? 0);',
    'x = (course.sessions_purchased ?? 0) - n;',
    'a = total - Number(course.remaining_sessions);',
    'sum += row.remaining_sessions;',
    'poolTotal - n',
  ]) assert.equal(lessonArithmeticLines(code).length, 1, code);
  for (const code of [
    "label + ' 堂'",
    "'剩 ' + remaining_sessions",
    '// used = total - remaining',
    '/* total - remaining */',
    'class="session-row tw:used"',
    'remainingSeconds - 1',
    'focused - 1',
    'count > sessions',
    'rows.sort((a, b) => a.expected_used - b.expected_used)',
  ]) assert.equal(lessonArithmeticLines(code).length, 0, code);
});

test('places in frontend/src that add or subtract lesson counts only go down', () => {
  const hits = files(SRC).flatMap((f) => lessonArithmeticLines(fs.readFileSync(f, 'utf8'))
    .map((n) => `${path.relative(SRC, f)}:${n}`));
  assert.ok(hits.length <= BASELINE, `${hits.length} > ${BASELINE}. Show the server's number instead of computing it (#6612):\n${hits.join('\n')}`);
});
