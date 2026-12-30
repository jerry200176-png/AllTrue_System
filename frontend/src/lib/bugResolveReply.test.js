import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
  RESOLVE_REPLY_OUTCOMES,
  RESOLVE_RETEST,
  resolveReplyAddition,
  RESOLVE_REPLY_PLACEHOLDER,
  buildResolveReplyTemplate,
  hasResolveReplyPlaceholder,
  insertResolveReplyAddition,
  isRetestInvitation,
  missingResolveReplyPhrases,
  resolveOutcomeLabels,
  shouldPrefillResolveReply,
} from './bugResolveReply.js';

const pageSource = readFileSync(resolve(__dirname, '../pages/BugReportsPage.vue'), 'utf8');
const serviceSource = readFileSync(
  resolve(__dirname, '../../../backend/app/Services/BugReportService.php'),
  'utf8',
);
const retestCases = JSON.parse(readFileSync(
  resolve(__dirname, '../../../backend/tests/Fixtures/inapp_retest_replies.json'),
  'utf8',
));

function backendOutcomes() {
  const match = serviceSource.match(/RESOLVE_REPLY_OUTCOMES\s*=\s*\[([^\]]*)\]/);
  expect(match, 'backend must define RESOLVE_REPLY_OUTCOMES').toBeTruthy();
  return Object.fromEntries([...match[1].matchAll(/'(\w+)'\s*=>\s*'([^']+)'/g)].map((m) => [m[1], m[2]]));
}

// Deliberately different from the fallback labels: proves the template follows the payload.
const SERVER = Object.freeze({ confirm: '已驗收OK', reopen: '還是壞的' });

describe('resolve reply template (GitHub #3750)', () => {
  it('fallback button labels match the backend constant', () => {
    expect({ ...RESOLVE_REPLY_OUTCOMES }).toEqual(backendOutcomes());
  });

  it('builds the template from the server-sent outcomes, not the local fallback', () => {
    const template = buildResolveReplyTemplate(SERVER);
    expect(template).toContain(SERVER.confirm);
    expect(template).toContain(SERVER.reopen);
    expect(template).not.toContain(RESOLVE_REPLY_OUTCOMES.confirm);
    expect(missingResolveReplyPhrases(template, SERVER)).toEqual([]);
  });

  it('does not prefill when the backend did not send outcomes', () => {
    expect(buildResolveReplyTemplate(undefined)).toBe('');
    expect(shouldPrefillResolveReply('resolved', '', undefined)).toBe(false);
    expect(shouldPrefillResolveReply('resolved', '', { confirm: 'x' })).toBe(false);
  });

  it('keeps the retest rule aligned with the server and only appends missing outcomes to an explicit invitation', () => {
    const retestSource = readFileSync(resolve(__dirname, '../../../backend/app/Operations/Inapp/InappRetestReply.php'), 'utf8');
    expect(serviceSource).toContain('RETEST_REQUEST_PATTERN = InappRetestReply::RETEST_REQUEST_PATTERN;');
    const serverPattern = retestSource.match(/RETEST_REQUEST_PATTERN = '([^']+)'/)?.[1];
    const clientPattern = String(RESOLVE_RETEST).replaceAll('Script=Han', 'Han');
    expect(serverPattern).toBe(clientPattern);
    const clientSource = readFileSync(resolve(__dirname, 'bugResolveReply.js'), 'utf8');
    for (const name of ['RETEST_ACTION_END', 'RETEST_CHOICE', 'RETEST_FOLLOWUP', 'LEGACY_RETEST_START']) {
      const pattern = clientSource.split('const ' + name + ' = ')[1].split('\n')[0].slice(0, -1);
      expect(retestSource).toContain("const " + name + " = '" + pattern + "';");
    }
    for (const draft of ['已完成。', SERVER.confirm + SERVER.reopen, '我會再來處理。']) {
      expect(resolveReplyAddition(draft, SERVER)).toBe('');
    }
    for (const draft of ['麻煩您再試。', '請重試一次。' + SERVER.reopen]) {
      const extra = resolveReplyAddition(draft, SERVER);
      expect(extra).not.toBe('');
      const completed = insertResolveReplyAddition(draft, extra);
      expect(resolveReplyAddition(completed, SERVER)).toBe('');
      expect(missingResolveReplyPhrases(completed, SERVER)).toEqual([]);
      expect(RESOLVE_RETEST.test(completed)).toBe(true);
    }
    expect(resolveReplyAddition('   ', SERVER)).toBe('');
    expect(resolveReplyAddition('已回覆', undefined)).toBe('');
    expect(resolveReplyAddition(RESOLVE_REPLY_PLACEHOLDER, SERVER)).toBe('');
    expect(resolveReplyAddition(buildResolveReplyTemplate(SERVER).replace(RESOLVE_REPLY_PLACEHOLDER, '已更新'), SERVER)).toBe('');
  });

  it.each([
    ['\n\n詳情：https://github.com/example/team/issues/123', '\n'],
    ['\r\n  追蹤: https://github.com/acme-dev/a.b_c/issues/007.\t', '\r\n'],
    ['詳　情 ：　https://github.com/example/team/issues/123。', '\n'],
    ['  https://github.com/example/team/issues/123', '\n'],
    ['\n\t' + '　'.repeat(4096) + 'https://github.com/example/team/issues/123', '\n'],
  ])('preserves the original issue footer and adds just the missing option (case %#)', (footer, newline) => {
    const body = '📌 已修好並上線。請再試一次。正常請按「已驗收OK」。';
    const draft = body + footer;
    const completed = insertResolveReplyAddition(draft, resolveReplyAddition(draft, SERVER));
    const separator = footer.startsWith(newline) ? '' : newline;
    expect(completed).toBe(body + newline + '仍有問題請按「還是壞的」。' + separator + footer);
    expect(isRetestInvitation(completed, SERVER)).toBe(true);
    expect(resolveReplyAddition(completed, SERVER)).toBe('');
  });

  it.each(['\n請先等工程師通知。', '?x=1', '\nhttps://github.com/example/team/issues/456'])(
    'leaves an invalid issue footer untouched (case %#)', suffix => {
      const draft = '請再試一次。\n詳情：https://github.com/example/team/issues/123' + suffix;
      expect(insertResolveReplyAddition(draft, resolveReplyAddition(draft, SERVER))).toBe(draft);
    },
  );

  it.each(retestCases)('requires a positive invitation and never inserts one for %s', (_name, body, asksForRetest, blocked = false) => {
    expect(isRetestInvitation(body, RESOLVE_REPLY_OUTCOMES)).toBe(asksForRetest);
    if (blocked) {
      // Keep any correction AFTER the buttons when testing the incomplete draft.
      const withoutButtons = body.replace(/(?:正常請按|結果可選)[^。]*問題仍存在」?。/u, '');
      expect(withoutButtons).not.toContain(RESOLVE_REPLY_OUTCOMES.confirm);
      expect(resolveReplyAddition(withoutButtons, RESOLVE_REPLY_OUTCOMES)).toBe('');
    }
    expect(resolveReplyAddition(body, RESOLVE_REPLY_OUTCOMES)).toBe('');
  });

  it('validates the former editor with the actual server buttons, including regex punctuation', () => {
    const labels = { confirm: '已驗收 (OK)', reopen: '重開 +' };
    const body = '已修好並上線：修正課表。請重新整理頁面後確認；若已正常，請按「已驗收 (OK)」；若仍有問題，請按「重開 +」並簡述，我們會再追。';
    expect(isRetestInvitation(body, labels)).toBe(true);
    expect(isRetestInvitation(body, SERVER)).toBe(false);
    expect(isRetestInvitation(body, undefined)).toBe(false);
    expect(isRetestInvitation(body.replace('重開 +', '重開  '), labels)).toBe(false);
    expect(isRetestInvitation(body.replace('修正課表', '修正課表但功能已關閉'), labels)).toBe(false);
  });

  it('ignores button labels supplied by the running backend even when they contain retest words', () => {
    const labels = { confirm: '確認 (OK)', reopen: '重試？' };
    expect(resolveReplyAddition('請按「確認 (OK)」，不行請按「重試？」。', labels)).toBe('');
    expect(isRetestInvitation('請重新整理後按「確認 (OK)」。', labels)).toBe(true);
    expect(isRetestInvitation('請重新整理後按「重試？」。', labels)).toBe(false);
  });

  it('reports which outcome a reply is missing', () => {
    expect(missingResolveReplyPhrases(`請按「${SERVER.confirm}」`, SERVER)).toEqual([SERVER.reopen]);
    expect(missingResolveReplyPhrases('', SERVER)).toEqual([SERVER.confirm, SERVER.reopen]);
  });

  it('pre-fills only for resolved and never over staff text', () => {
    expect(shouldPrefillResolveReply('resolved', '', SERVER)).toBe(true);
    expect(shouldPrefillResolveReply('resolved', '   ', SERVER)).toBe(true);
    expect(shouldPrefillResolveReply('resolved', '已寫好的回覆', SERVER)).toBe(false);
    expect(shouldPrefillResolveReply('in_progress', '', SERVER)).toBe(false);
    expect(shouldPrefillResolveReply('closed', '', SERVER)).toBe(false);
  });

  it('button labels follow the server outcomes and fall back otherwise', () => {
    expect(resolveOutcomeLabels(SERVER)).toBe(SERVER);
    expect(resolveOutcomeLabels(null)).toBe(RESOLVE_REPLY_OUTCOMES);
  });

  it('the untouched template cannot be sent as a public reply (#3959)', () => {
    const template = buildResolveReplyTemplate(SERVER);
    expect(hasResolveReplyPlaceholder(template)).toBe(true);
    expect(hasResolveReplyPlaceholder(template.replace(RESOLVE_REPLY_PLACEHOLDER, '修正了收款登記'))).toBe(false);
    expect(hasResolveReplyPlaceholder(null)).toBe(false);
    // Same text as BugReportService::RESOLVE_REPLY_PLACEHOLDER, which refuses the resolve on the backend.
    const service = readFileSync(resolve(__dirname, '../../../backend/app/Services/BugReportService.php'), 'utf8');
    expect(service).toContain(`RESOLVE_REPLY_PLACEHOLDER = '${RESOLVE_REPLY_PLACEHOLDER}'`);
    expect(pageSource).toContain(':disabled="!canPostComment"');
    expect(pageSource).toContain('if (!scope.bug || !canPostComment.value) return;');
    expect(pageSource).toContain('!commentIsInternal.value && hasResolveReplyPlaceholder(newComment.value)');
  });

  it('BugReportsPage wires the server outcomes and keeps the resolve form after a reply', () => {
    expect(pageSource).toMatch(
      /watch\(newStatus, \(next\) => \{\s+const serverOutcomes = detail\.value\?\.resolve_reply_outcomes;\s+if \(!shouldPrefillResolveReply\(next, newComment\.value, serverOutcomes\)\) return;\s+newComment\.value = buildResolveReplyTemplate\(serverOutcomes\);\s+commentIsInternal\.value = false;/,
    );
    expect(pageSource).toContain('resolveOutcomeLabels(detail.value?.resolve_reply_outcomes)');
    expect(pageSource).toContain('{{ outcomeLabels.reopen }}');
    expect(pageSource).toContain('{{ outcomeLabels.confirm }}');
    const addComment = pageSource.slice(
      pageSource.indexOf('async function doAddComment('),
      pageSource.indexOf('function isUpdatingCommentVisibility('),
    );
    expect(addComment).toContain('await selectBug(scope.bug, null, { keepActionForm: true, keepDraft: true });');
  });
});
