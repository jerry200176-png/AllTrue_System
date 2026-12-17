import { computed, onScopeDispose, ref, watch } from 'vue';
import { submitParentFeedback } from '../api';

function blank() {
  return { category: '', rating: 0, content: '', submitting: false, success: false, error: '' };
}

// Keep the draft when navigating between tabs. The server records a suggestion
// against the signed-in student, regardless of the selected dashboard filter.
export function useParentSuggestion({
  token, dashboard, appliedCampusScope, switchingStudent, switchingCampus, crossCampusActionsEnabled,
}) {
  const draft = ref(blank());
  const switching = computed(() => switchingStudent.value || switchingCampus.value);
  const student = computed(() => dashboard.value?.student);
  const canSubmit = computed(() => {
    const form = draft.value;
    return !!token.value && !!student.value?.id && crossCampusActionsEnabled.value && !switching.value
      && !form.submitting && !form.success && !!form.category
      && form.content.trim().length >= 10 && form.content.length <= 500;
  });

  let dismiss;
  function clear() {
    clearTimeout(dismiss);
    draft.value = blank();
  }
  // Use the applied filter so a failed campus change keeps the original draft.
  // Rotating the object also distinguishes A → B → A with the same student ID.
  watch([token, appliedCampusScope, () => student.value?.id, () => student.value?.campus_id,
    () => dashboard.value?.identity_group_id, crossCampusActionsEnabled], clear, { flush: 'sync' });
  onScopeDispose(clear);

  async function submit() {
    if (!canSubmit.value) return;
    const form = draft.value;
    form.submitting = true;
    form.error = '';
    try {
      await submitParentFeedback(token.value, {
        category: form.category,
        content: form.content.trim(),
        rating: form.rating || null,
      });
      if (form !== draft.value) return;
      Object.assign(form, blank(), { success: true });
      dismiss = setTimeout(() => { form.success = false; }, 5000);
    } catch (error) {
      if (form === draft.value) form.error = error?.message || '剛剛沒有送出，請再試一次';
    } finally {
      form.submitting = false;
    }
  }

  return { draft, switching, canSubmit, submit };
}
