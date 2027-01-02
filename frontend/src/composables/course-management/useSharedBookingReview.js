import { computed, onActivated, onDeactivated, ref, shallowRef, watch } from 'vue';
import { bookingReviewLinks, sharedCourses } from '../../lib/sharedBookingReview.js';

// A deep link or a filtered table can contain just one class. The regular
// student-scoped index keeps its server-side role and campus filters.
export function useSharedBookingReview({ scope, sessionRows, today, getToken, request, navigation }) {
  const current = computed(scope);
  const extra = shallowRef(null);
  const state = ref('');
  const hidden = ref(false);
  onDeactivated(() => { hidden.value = true; });
  onActivated(() => { hidden.value = false; });
  watch([current, hidden], async ([context, inactive], _, onCleanup) => {
    extra.value = null;
    state.value = '';
    if (!context || inactive) return;
    // A filtered list can hide the third subject just as easily as the second.
    if (!sharedCourses(context).length) return;

    const controller = new AbortController();
    const { signal } = controller;
    const timer = setTimeout(() => {
      controller.abort();
      state.value = 'failed';
    }, 7000);
    onCleanup(() => { clearTimeout(timer); controller.abort(); });
    state.value = 'loading';
    try {
      const token = await getToken();
      if (signal.aborted || current.value !== context) return;
      if (!token) throw new Error();
      const query = new URLSearchParams({
        campus_id: String(context.branchId),
        student_id: String(context.source.student_id ?? context.source.StudentID),
        page_by: 'student', per_page: '1',
      });
      const res = await request('/api/v1/student-classes?' + query, {
        credentials: 'include', headers: { Accept: 'application/json' }, signal,
      }, token);
      if (!res.ok) throw new Error();
      const page = await res.json();
      if (signal.aborted || current.value !== context) return;
      if (!Array.isArray(page?.data) || Number(page.last_page) !== 1) throw new Error();
      const members = sharedCourses({ ...context, courses: page.data });
      if (!members.length || new Set(members.map(c => Number(c.id))).size !== members.length) throw new Error();
      extra.value = { context, members: members.map(c => ({ ...c, id: Number(c.id), data_source: 'laravel' })) };
      state.value = '';
    } catch {
      if (!signal.aborted && current.value === context) state.value = 'failed';
    } finally {
      clearTimeout(timer);
    }
  }, { immediate: true });

  const all = computed(() => {
    const context = current.value;
    if (!context || hidden.value) return null;
    if (extra.value?.context !== context) return context;
    return { ...context, courses: extra.value.members };
  });
  const links = computed(() => all.value
    ? bookingReviewLinks({ ...all.value, rows: sessionRows(), today: today() }) : []);
  function find(id) {
    // Recheck at click time, including non-reactive list source and page visibility.
    const live = scope();
    if (!live || !all.value || live.courses !== current.value?.courses || live.source !== all.value.source
      || live.branchId !== all.value.branchId || !sharedCourses(live).length) return;
    return sharedCourses(all.value).find(c => Number(c.id) === id);
  }
  function open(id) {
    const course = find(id);
    if (!course) return;
    // The student lookup can contain siblings outside the original table.
    // Decide before closing the modal invalidates the current lookup.
    const { narrowed, managerOpen, deferRestore, close, openManager, openList } = navigation;
    const useDialog = managerOpen() || narrowed.value || !current.value.courses.some(c => c.id === id);
    if (narrowed.value) {
      // Restoring the original filters here would immediately close the sibling drawer.
      deferRestore();
      narrowed.value = false;
    }
    close();
    return useDialog ? openManager(course) : openList(course);
  }
  return { links, state, find, open };
}
