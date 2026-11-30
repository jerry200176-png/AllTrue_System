<template>
  <PageShell data-testid="announcements-page">
    <PageHeader title="公告" context="發給家長看的公告，會出現在家長首頁。停用後家長就看不到。">
      <template #actions>
        <Button v-if="!formOpen" :class="control.page" data-testid="announcement-new" @click="openNew">新增公告</Button>
      </template>
    </PageHeader>

    <SectionCard v-if="formOpen" :title="editingId ? '編輯公告' : '新增公告'" data-testid="announcement-form">
      <form class="tw:flex tw:flex-col tw:gap-4 tw:px-5 tw:pb-5" novalidate @submit.prevent="submit">
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="ann-title">標題</Label>
          <Input id="ann-title" v-model="form.title" class="tw:h-12" :maxlength="TITLE_MAX" :aria-invalid="!!errors.title" />
          <p v-if="errors.title" class="tw:text-tpl-caption tw:text-destructive" role="alert">{{ errors.title }}</p>
        </div>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="ann-content">內容</Label>
          <Textarea id="ann-content" v-model="form.content" class="tw:min-h-32" :maxlength="CONTENT_MAX" :aria-invalid="!!errors.content" />
          <p v-if="errors.content" class="tw:text-tpl-caption tw:text-destructive" role="alert">{{ errors.content }}</p>
        </div>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="ann-campus">發給哪個分校</Label>
          <select id="ann-campus" v-model="form.campusId" :class="selectClass" @change="clearStudent">
            <option v-if="isSuperAdmin" value="">所有分校</option>
            <option v-else value="" disabled>請選擇分校</option>
            <option v-for="b in branches" :key="b.id" :value="String(b.id)">{{ b.name }}</option>
          </select>
          <p v-if="errors.campusId" class="tw:text-tpl-caption tw:text-destructive" role="alert">{{ errors.campusId }}</p>
        </div>
        <div class="tw:flex tw:flex-col tw:gap-2">
          <Label for="ann-student">只給一位學生的家長（可不填）</Label>
          <p v-if="form.studentId" class="tw:flex tw:items-center tw:gap-2 tw:text-tpl-body">
            <strong>{{ form.studentName }}</strong>
            <Button type="button" variant="outline" :class="control.row" @click="clearStudent">改成全分校</Button>
          </p>
          <template v-else>
            <Input id="ann-student" v-model="studentQuery" class="tw:h-12" placeholder="輸入學生姓名搜尋" @update:model-value="searchStudents" />
            <ul v-if="studentHits.length" class="tw:flex tw:list-none tw:flex-col tw:gap-1">
              <li v-for="s in studentHits" :key="s.id">
                <Button type="button" variant="outline" :class="[control.row, 'tw:w-full tw:justify-start']" @click="pickStudent(s)">{{ s.name }}</Button>
              </li>
            </ul>
          </template>
        </div>
        <Alert v-if="submitError" tone="danger" role="alert">{{ submitError }}</Alert>
        <div class="tw:flex tw:flex-wrap tw:gap-2">
          <Button type="submit" :class="control.page" :disabled="saving" data-testid="announcement-save">{{ saving ? '儲存中…' : '發布' }}</Button>
          <Button type="button" variant="outline" :class="control.page" :disabled="saving" @click="closeForm">取消</Button>
        </div>
      </form>
    </SectionCard>

    <SectionCard title="公告列表" :count="rows.length" :aria-busy="loading ? 'true' : 'false'">
      <div v-if="loading" class="tw:flex tw:flex-col tw:gap-3 tw:px-5 tw:pb-5" role="status">
        <span class="tw:sr-only">載入中</span>
        <Skeleton v-for="n in 3" :key="n" class="tw:h-18 tw:w-full" />
      </div>
      <div v-else-if="loadError" class="tw:px-5 tw:pb-5">
        <Alert tone="danger">{{ loadError }}</Alert>
        <Button variant="outline" :class="[control.row, 'tw:mt-3']" @click="load">再試一次</Button>
      </div>
      <p v-else-if="rows.length === 0" class="tw:px-5 tw:pb-5 tw:text-tpl-secondary" data-testid="announcement-empty">還沒有公告。按「新增公告」發第一則。</p>
      <ul v-else class="tw:m-0 tw:flex tw:list-none tw:flex-col tw:p-0">
        <li v-for="r in rows" :key="r.id" class="tw:flex tw:min-h-18 tw:flex-col tw:gap-2 tw:border-t tw:border-border tw:px-4 tw:py-3 tw:md:px-5" data-testid="announcement-row">
          <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
            <strong class="tw:min-w-0 tw:text-tpl-body tw:[overflow-wrap:anywhere]">{{ r.title }}</strong>
            <StatusBadge :tone="r.is_active ? 'success' : 'neutral'">{{ r.is_active ? '顯示中' : '已停用' }}</StatusBadge>
          </div>
          <p class="tw:text-tpl-caption tw:text-tpl-secondary tw:[overflow-wrap:anywhere]">
            {{ r.campus_name || (r.campus_id ? `分校 ${r.campus_id}` : '所有分校') }}<template v-if="r.student_id"> ・只給 {{ r.student_name || '一位學生' }}</template>
          </p>
          <p class="tw:line-clamp-2 tw:text-tpl-caption tw:text-pretty">{{ r.content }}</p>
          <div class="tw:flex tw:gap-2">
            <template v-if="r.is_active">
              <Button variant="outline" :class="control.row" @click="openEdit(r)">編輯</Button>
              <Button variant="outline" :class="control.row" :disabled="busyId === r.id" @click="setActive(r, false)">停用</Button>
            </template>
            <Button v-else variant="outline" :class="control.row" :disabled="busyId === r.id" @click="setActive(r, true)">重新啟用</Button>
          </div>
        </li>
      </ul>
    </SectionCard>
  </PageShell>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { Textarea } from '@/components/ui/textarea';
import { PageHeader, PageShell, SectionCard, StatusBadge, control } from '@/components/ui/page';
import { branches } from '../lib/useBranches';
import {
  CONTENT_MAX, TITLE_MAX, activateAnnouncement, createAnnouncement, deactivateAnnouncement, fetchAnnouncements,
  searchAnnouncementStudents, updateAnnouncement, validateAnnouncement,
} from '../lib/announcementsApi';

const props = defineProps({ userRole: { type: String, default: 'director' } });
const isSuperAdmin = computed(() => props.userRole === 'super_admin');

const rows = ref([]);
const loading = ref(false);
const loadError = ref('');
const formOpen = ref(false);
const editingId = ref(null);
const saving = ref(false);
const busyId = ref(null);
const submitError = ref('');
const errors = ref({});
const form = reactive({ title: '', content: '', campusId: '', studentId: '', studentName: '' });
const studentQuery = ref('');
const studentHits = ref([]);
const selectClass = 'tw:h-12 tw:w-full tw:rounded-md tw:border tw:border-input tw:bg-background tw:px-3 tw:text-[length:var(--tpl-text-body)] tw:text-foreground tw:outline-none tw:focus-visible:border-ring tw:focus-visible:ring-[3px] tw:focus-visible:ring-ring/50';

async function load() {
  loading.value = true;
  loadError.value = '';
  try {
    rows.value = (await fetchAnnouncements()).data || [];
  } catch (e) {
    loadError.value = e.message || '無法載入公告。';
  } finally {
    loading.value = false;
  }
}

let searchSeq = 0;
function resetForm(r = null) {
  Object.assign(form, {
    title: r?.title || '', content: r?.content || '',
    campusId: r?.campus_id ? String(r.campus_id) : (!isSuperAdmin.value && branches.value.length === 1 ? String(branches.value[0].id) : ''),
    studentId: r?.student_id || '', studentName: r?.student_name || '',
  });
  searchSeq++;
  studentQuery.value = '';
  studentHits.value = [];
  errors.value = {};
  submitError.value = '';
}
function openNew() { editingId.value = null; resetForm(); formOpen.value = true; }
function openEdit(r) { editingId.value = r.id; resetForm(r); formOpen.value = true; }
function closeForm() { formOpen.value = false; editingId.value = null; }

function clearStudent() { searchSeq++; form.studentId = ''; form.studentName = ''; studentHits.value = []; } // searchSeq++: drop a search still in flight
function pickStudent(s) {
  form.studentId = s.id; form.studentName = s.name; form.campusId = String(s.campus_id);
  studentQuery.value = ''; studentHits.value = [];
}
async function searchStudents(value) {
  const q = String(value ?? '').trim(); // the typed value itself: the v-model ref is not updated yet when this runs
  const seq = ++searchSeq;
  if (!q) { studentHits.value = []; return; }
  try {
    const hits = (await searchAnnouncementStudents(q, form.campusId)).data || [];
    if (seq === searchSeq) studentHits.value = hits;
  } catch { if (seq === searchSeq) studentHits.value = []; }
}

async function submit() {
  if (saving.value) return;
  errors.value = validateAnnouncement(form, { canAllCampuses: isSuperAdmin.value });
  if (Object.keys(errors.value).length) return;
  saving.value = true;
  submitError.value = '';
  try {
    if (editingId.value) await updateAnnouncement(editingId.value, form);
    else await createAnnouncement(form);
    closeForm();
    await load();
  } catch (e) {
    submitError.value = `${e.message || '儲存失敗'} 沒有變更任何資料。`;
  } finally {
    saving.value = false;
  }
}

async function setActive(r, on) {
  busyId.value = r.id;
  try {
    await (on ? activateAnnouncement(r.id) : deactivateAnnouncement(r.id));
    await load();
  } catch (e) {
    loadError.value = e.message || (on ? '重新啟用失敗。' : '停用失敗。');
  } finally {
    busyId.value = null;
  }
}

onMounted(load);
</script>
