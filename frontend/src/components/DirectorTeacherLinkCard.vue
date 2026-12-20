<template>
  <section v-if="state?.available" class="tw:mt-6 tw:grid tw:gap-3 tw:border-t tw:border-border tw:pt-5" data-testid="teacher-link">
    <h3 class="tw:text-base tw:font-semibold">我也是老師</h3>

    <template v-if="state.linked">
      <p>已和老師帳號「{{ state.linked.name }}（{{ state.linked.account }}）」合併。用老師帳號登入，點畫面上方的身分按鈕就能切換主任、老師。</p>
      <div v-if="undoing" class="tw:flex tw:flex-wrap tw:items-center tw:gap-3">
        <p>分開後，老師帳號就不能做主任的事。紀錄都會留著。</p>
        <Button type="button" variant="destructive" class="tw:h-11" :disabled="busy" @click="send('DELETE')">確定分開</Button>
        <Button type="button" variant="outline" class="tw:h-11" :disabled="busy" @click="undoing = false">先不要</Button>
      </div>
      <Button v-else type="button" variant="outline" class="tw:h-11 tw:justify-self-start" @click="undoing = true">分開兩個帳號</Button>
    </template>

    <template v-else-if="!open">
      <p>你有兩個帳號，一個主任、一個老師？合併後只要登入一次。</p>
      <Button type="button" class="tw:h-11 tw:justify-self-start" @click="open = true">合併我的老師帳號</Button>
    </template>

    <p v-else-if="!state.teachers.length" role="status">你的分校目前沒有可以合併的老師帳號。</p>

    <form v-else class="tw:grid tw:max-w-md tw:gap-4" @submit.prevent="send('POST')">
      <div class="tw:grid tw:gap-2">
        <Label for="tl-teacher">我的老師帳號</Label>
        <Select v-model="teacherId">
          <SelectTrigger id="tl-teacher" class="tw:h-11 tw:w-full"><SelectValue placeholder="請選擇" /></SelectTrigger>
          <SelectContent>
            <SelectItem v-for="t in state.teachers" :key="t.id" :value="String(t.id)">{{ t.name }}（{{ t.account }}）</SelectItem>
          </SelectContent>
        </Select>
      </div>
      <div class="tw:grid tw:gap-2">
        <Label for="tl-teacher-pw">老師帳號的密碼</Label>
        <Input id="tl-teacher-pw" v-model="teacherPassword" type="password" autocomplete="off" class="tw:h-11" required />
      </div>
      <div class="tw:grid tw:gap-2">
        <Label for="tl-own-pw">現在這個主任帳號的密碼</Label>
        <Input id="tl-own-pw" v-model="password" type="password" autocomplete="current-password" class="tw:h-11" required />
      </div>
      <p class="tw:text-sm tw:text-muted-foreground">合併後，老師帳號會在其他裝置登出一次。原本的主任帳號還能用，也可以隨時分開。</p>
      <div class="tw:flex tw:gap-3">
        <Button type="submit" class="tw:h-11" :disabled="busy || !teacherId || !teacherPassword || !password">{{ busy ? '合併中…' : '合併' }}</Button>
        <Button type="button" variant="outline" class="tw:h-11" :disabled="busy" @click="reset">取消</Button>
      </div>
    </form>

    <p v-if="error" role="alert" class="tw:text-destructive">{{ error }}</p>
    <p v-else-if="done" role="status">{{ done }}</p>
  </section>
</template>

<script setup>
// #2908: a director who also teaches joins their own two accounts (both passwords), or undoes it.
import { onMounted, ref } from 'vue';
import { Button } from './ui/button';
import { Input } from './ui/input';
import { Label } from './ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from './ui/select';
import { teacherLink } from '../lib/profileService.js';

const props = defineProps({ token: { type: String, default: '' } });
const state = ref(null);
const open = ref(false);
const undoing = ref(false);
const busy = ref(false);
const error = ref('');
const done = ref('');
const teacherId = ref('');
const teacherPassword = ref('');
const password = ref('');

function reset() {
  open.value = undoing.value = false;
  teacherId.value = teacherPassword.value = password.value = error.value = '';
}

async function load() {
  state.value = await teacherLink(props.token);
}

async function send(method) {
  if (busy.value) return;
  busy.value = true;
  error.value = done.value = '';
  try {
    const result = await teacherLink(props.token, method, method === 'POST'
      ? { teacher_id: Number(teacherId.value), teacher_password: teacherPassword.value, password: password.value } : undefined);
    reset();
    done.value = result.message;
    // Undone from the teacher account: the director role is gone, so the page has to start again as a teacher.
    await load().catch(() => (method === 'DELETE' ? window.location.reload() : null));
  } catch (e) {
    error.value = /[\u4e00-\u9fff]/.test(e?.message || '') ? e.message : '沒有完成，請再試一次。';
  } finally {
    busy.value = false;
  }
}

// No entry is shown when it cannot be used; the rest of the profile page does not depend on it.
onMounted(() => load().catch(() => {}));
</script>
