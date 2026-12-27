import assert from 'node:assert/strict';
import { humanizeApiErrorMessage } from './humanizeApiErrorMessage.js';

assert.equal(humanizeApiErrorMessage('Forbidden'), '沒有權限執行此操作');
assert.equal(humanizeApiErrorMessage('Account disabled'), '此帳號已停用，請聯絡主任');
assert.equal(humanizeApiErrorMessage('Invalid payment_method'), '繳費方式無效');
assert.equal(humanizeApiErrorMessage('branch_id required'), '請指定分校');
assert.equal(humanizeApiErrorMessage('Not found'), '找不到資料');
assert.equal(humanizeApiErrorMessage('Director confirmation is required first'), '請先由主任確認');
assert.equal(humanizeApiErrorMessage('Teacher scheduling conflict detected'), '老師此時段已有課');
assert.equal(humanizeApiErrorMessage('Unauthenticated.'), '請重新登入');
assert.equal(humanizeApiErrorMessage('Swipe already matched'), '這筆刷卡已經對應過了');
assert.equal(humanizeApiErrorMessage('Schedule is not in scheduled status'), '這堂課目前的狀態不能取消');
assert.equal(humanizeApiErrorMessage('Request failed (500)'), '操作失敗，請稍後再試');
assert.equal(humanizeApiErrorMessage(''), '操作失敗，請稍後再試');
assert.equal(humanizeApiErrorMessage('帳單已作廢'), '帳單已作廢');
assert.equal(humanizeApiErrorMessage('Something weird happened'), 'Something weird happened');

console.log('humanizeApiErrorMessage.test.js: ok');
