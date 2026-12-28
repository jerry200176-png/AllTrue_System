<template>
  <div ref="root" class="am" :class="{ 'am--sheet': sheet }" @click.stop>
    <button
      ref="trigger"
      type="button"
      class="small ghost am__trigger"
      :class="triggerClass"
      aria-haspopup="menu"
      :aria-expanded="open ? 'true' : 'false'"
      :aria-controls="open ? menuId : undefined"
      :aria-label="label"
      @click="toggle()"
      @keydown.down.prevent="openAt(0)"
      @keydown.up.prevent="openAt(-1)"
    >{{ triggerText }}</button>
    <!-- Teleported so table/card overflow never clips it; position is fixed to the trigger. -->
    <Teleport v-if="open" :to="teleportTo">
    <div v-if="sheet" class="am__scrim" aria-hidden="true" @click="close(true)" />
    <div
      :id="menuId"
      ref="menu"
      class="am__menu"
      :class="{ 'am__menu--sheet': sheet }"
      :style="sheet ? null : pos"
      role="menu"
      :aria-label="label"
      @keydown="onKey"
      @click.stop
    >
      <template v-for="(g, gi) in groups" :key="g.id">
        <hr v-if="gi > 0 && (g.label === '' || groups[gi - 1].label !== '')" class="am__sep" role="separator" />
        <p v-if="g.label" class="am__group" role="presentation">{{ g.label }}</p>
        <button
          v-for="item in g.items"
          :key="item.id"
          type="button"
          role="menuitem"
          tabindex="-1"
          class="am__item"
          :class="{ 'am__item--danger': item.danger }"
          :data-action="item.id"
          :aria-disabled="item.disabled ? 'true' : undefined"
          :aria-describedby="item.disabled && item.reason ? `${menuId}-${item.id}` : undefined"
          :title="item.title || undefined"
          @click="pick(item)"
        >{{ item.label }}{{ item.confirm ? '…' : '' }}<span v-if="item.disabled && item.reason" :id="`${menuId}-${item.id}`" class="am__reason">{{ item.reason }}</span></button>
      </template>
    </div>
    </Teleport>
  </div>
</template>

<script>
import { createSharedComposable, useMediaQuery } from '@vueuse/core';

const useMenuSheet = createSharedComposable(() => useMediaQuery('(max-width: 640px)'));
</script>

<script setup>
// Shared overflow menu (課程查找 redesign). WAI-ARIA menu button: Enter/Space/↓ open on the first item,
// ↑ on the last; ↑/↓/Home/End move, type-ahead jumps, Esc/Tab close; Esc returns focus to the trigger.
// ≤640px renders as a bottom sheet with 48px targets.
import { nextTick, onBeforeUnmount, onDeactivated, ref } from 'vue';

defineProps({
  groups: { type: Array, required: true },
  label: { type: String, default: '更多操作' },
  triggerText: { type: String, default: '⋯' },
  triggerClass: { type: String, default: '' }, // lets a page keep its own e2e/test hook on the button
});
const emit = defineEmits(['select']);

const menuId = `am-${Math.random().toString(36).slice(2, 9)}`;
const root = ref(null);
const trigger = ref(null);
const menu = ref(null);
const open = ref(false);
// A modal dialog (Reka Sheet / Dialog) traps focus and blocks pointer events outside its content, so a menu opened from inside one
// is teleported into that dialog instead of body. The menu is position:fixed, so the dialog must not be transformed while it is open.
const teleportTo = ref('body');
const pos = ref({});
let placed = { top: 0, left: 0 }; // trigger position when the menu was placed; the menu is fixed, so it only needs closing once the trigger has moved
// Below the trigger, right-aligned; flips above when the viewport bottom is too close.
function place() {
  const r = trigger.value?.getBoundingClientRect();
  if (!r) return;
  placed = { top: r.top, left: r.left };
  const below = window.innerHeight - r.bottom;
  pos.value = {
    right: `${Math.max(8, window.innerWidth - r.right)}px`,
    ...(below < 280 && r.top > below ? { bottom: `${window.innerHeight - r.top + 4}px` } : { top: `${r.bottom + 4}px` }),
  };
}
// The real menu height is only known once it is rendered. A menu that fits where `place()` put it is left alone; one that runs past the viewport
// edge goes to the side with more room (above when it does not fit below) and is capped to that room, so it scrolls inside itself instead of running off screen.
function fit() {
  const r = trigger.value?.getBoundingClientRect();
  const el = menu.value;
  if (!r || !el || sheet.value) return;
  const m = el.getBoundingClientRect();
  if (m.top >= 0 && m.bottom <= window.innerHeight) return;
  const gap = 4;
  const margin = 8;
  const need = el.scrollHeight + (el.offsetHeight - el.clientHeight); // content + the real border (and padding stays inside scrollHeight)
  const below = window.innerHeight - r.bottom - gap - margin;
  const above = r.top - gap - margin;
  const up = need > below && above > below;
  const room = up ? above : below;
  pos.value = {
    right: `${Math.max(8, window.innerWidth - r.right)}px`,
    ...(up ? { bottom: `${window.innerHeight - r.top + gap}px` } : { top: `${r.bottom + gap}px` }),
    maxHeight: `${Math.max(0, Math.min(need, room, window.innerHeight * 0.7))}px`,
  };
}
// Focus an item without scrolling the page, and scroll the (possibly capped) menu itself so the item is visible.
function focusItem(el) {
  if (!el) return;
  el.focus({ preventScroll: true });
  const box = menu.value;
  if (!box) return;
  if (el.offsetTop < box.scrollTop) box.scrollTop = el.offsetTop;
  else if (el.offsetTop + el.offsetHeight > box.scrollTop + box.clientHeight) box.scrollTop = el.offsetTop + el.offsetHeight - box.clientHeight;
}
const sheet = useMenuSheet();

// aria-disabled items stay focusable (WAI-ARIA) so their title explains why; pick() ignores them.
const items = () => [...(menu.value?.querySelectorAll('[role="menuitem"]') || [])];

async function openAt(index) {
  const dlg = trigger.value?.closest('[role="dialog"]');
  // a transformed dialog (centred Dialog) would become the containing block of the fixed menu, so only untransformed ones host it
  teleportTo.value = dlg && ['', 'none'].includes(getComputedStyle(dlg).transform) ? dlg : 'body';
  place();
  if (!open.value) listenOutside();
  open.value = true;
  await nextTick();
  fit();
  await nextTick(); // let the capped max-height reach the DOM before focusItem() measures clientHeight
  const list = items();
  // preventScroll: focusing a fixed-position item must not scroll the page, or the scroll listener below closes the menu at once.
  focusItem(list[index < 0 ? list.length - 1 : index]);
}
function close(returnFocus = false) {
  if (!open.value) return;
  open.value = false;
  stopListeningOutside();
  if (returnFocus) trigger.value?.focus();
}
function toggle() { open.value ? close(true) : openAt(0); }
function pick(item) {
  if (item.disabled) return;
  close(true);
  emit('select', item.id);
}
function move(step) {
  const list = items();
  const i = list.indexOf(document.activeElement);
  focusItem(list[(i + step + list.length) % list.length]);
}
function onKey(e) {
  const list = items();
  if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
  else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
  else if (e.key === 'Home') { e.preventDefault(); focusItem(list[0]); }
  else if (e.key === 'End') { e.preventDefault(); focusItem(list[list.length - 1]); }
  else if (e.key === 'Escape') { e.preventDefault(); close(true); }
  else if (e.key === 'Tab') close(false);
  else if (e.key.length === 1 && /\S/.test(e.key)) {
    const i = list.indexOf(document.activeElement);
    const next = [...list.slice(i + 1), ...list.slice(0, i + 1)].find((el) => el.textContent.trim().startsWith(e.key));
    focusItem(next);
  }
}
function onOutside(e) {
  if (open.value && !root.value?.contains(e.target) && !menu.value?.contains(e.target)) close(false);
}
// Close when the page scrolls the trigger away from the placed menu. A scroll event delivered late (the scroll that
// brought the trigger into view, one frame before the click) or one inside the menu moves nothing, so it must not close it.
const onViewportChange = (e) => {
  if (!open.value || sheet.value || (e?.target instanceof Node && menu.value?.contains(e.target))) return;
  const r = trigger.value?.getBoundingClientRect();
  if (e?.type === 'scroll' && r && Math.abs(r.top - placed.top) < 1 && Math.abs(r.left - placed.left) < 1) return;
  close(false);
};

function listenOutside() {
  document.addEventListener('mousedown', onOutside);
  document.addEventListener('focusin', onOutside);
  window.addEventListener('resize', onViewportChange);
  window.addEventListener('scroll', onViewportChange, true);
}

function stopListeningOutside() {
  document.removeEventListener('mousedown', onOutside);
  document.removeEventListener('focusin', onOutside);
  window.removeEventListener('resize', onViewportChange);
  window.removeEventListener('scroll', onViewportChange, true);
}
onBeforeUnmount(() => close(false));
// The menu teleports to body; a kept-alive page leaving must take it along (Codex P2 on #4894).
onDeactivated(() => close(false));
defineExpose({ openAt, close });
</script>

<style scoped>
.am { position: relative; display: inline-block; }
.am__trigger { min-width: 40px; min-height: 40px; }
.am__trigger:focus-visible, .am__item:focus-visible { outline: 2px solid var(--primary); outline-offset: 2px; }
.am__menu {
  position: fixed; z-index: calc(var(--ds-z-modal) + 1); min-width: 220px; max-height: 70vh; overflow-y: auto;
  padding: 6px; background: var(--ds-surface); color: var(--ds-text-primary);
  border: var(--ds-border-width) solid var(--ds-border); border-radius: var(--ds-radius-lg);
  box-shadow: 0 8px 24px rgb(0 0 0 / 14%);
}
.am__group { margin: 6px 10px 2px; font-size: 12px; color: var(--ds-text-secondary); }
.am__sep { border: 0; border-top: var(--ds-border-width) solid var(--ds-border); margin: 6px 0; }
.am__item {
  display: block; width: 100%; min-height: 40px; padding: 8px 10px; text-align: left;
  background: none; border: 0; border-radius: var(--ds-radius-md); color: inherit; font: inherit; cursor: pointer;
}
.am__item:hover, .am__item:focus-visible { background: var(--ds-surface-subtle); }
.am__item[aria-disabled='true'] { color: var(--ds-text-secondary); opacity: 0.7; cursor: not-allowed; }
.am__item[aria-disabled='true']:hover { background: none; }
.am__reason { display: block; margin-top: 2px; font-size: 12px; color: var(--ds-text-secondary); }
.am__item--danger { color: var(--danger); }
.am__scrim { position: fixed; inset: 0; z-index: var(--ds-z-modal); background: rgb(0 0 0 / 35%); }
.am__menu--sheet {
  position: fixed; left: 0; right: 0; top: auto; bottom: 0; min-width: 0; max-height: 80vh;
  border-radius: var(--ds-radius-lg) var(--ds-radius-lg) 0 0; padding-bottom: calc(8px + env(safe-area-inset-bottom));
}
.am__menu--sheet .am__item { min-height: 48px; }
@media (prefers-reduced-motion: no-preference) { .am__menu--sheet { animation: am-up 160ms ease-out; } }
@keyframes am-up { from { transform: translateY(16px); opacity: 0; } to { transform: none; opacity: 1; } }
</style>
