<script setup>
/**
 * The actions of one record in a list: table row and phone card share it.
 *
 * At most two actions sit in the row (`inlineNames`, the same for every row so a button never changes place); the
 * others open from a menu with a text label, destructive ones last and apart, in the danger style
 * (`guidelines/admin-ui-conventions.md` section 3). A screen with two actions or fewer passes no `inlineNames` and
 * keeps them all in the row. An action that asks for confirmation is confirmed first (in place for a row button, in
 * a dialog for a menu entry, with the same text); one with input fields asks the list to open its form. A workflow
 * that still has a run on the record that has not ended shows that run instead of its start button, always in the row.
 * Emits `run(action)` for an action to carry out now and `start(action)` for one that may open a form first.
 * Keyboard: the menu library moves no focus by itself, so this component does. Opening the menu puts focus on its
 * first entry; Up, Down, Home and End move between entries, Enter (the library's own) or Space chooses, Escape or Tab
 * closes, and focus then returns to the menu button.
 */
import { computed, getCurrentInstance, nextTick, ref } from 'vue'
import { Modal } from '@ispa-tech/element-vue'
import { useI18n } from 'vue-i18n'
import { actionLabel, confirmText, hasFields, needsConfirm, variantOf } from '@/utils/resource/actions'
import ResourceRunStatus from './resource-run-status.vue'

const props = defineProps({
    /** Actions offered on this record (already filtered by their `visible` condition). */
    actions: { type: Array, required: true },
    record: { type: Object, required: true },
    /** An action of the list is being carried out: every button waits. */
    acting: { type: Boolean, default: false },
    /** `(action, record) => run|null`: the open workflow run behind an action. */
    runOf: { type: Function, default: () => null },
    /** Print an open run in full (phone cards) instead of the short state. */
    expanded: { type: Boolean, default: false },
    /** Names of the actions that stay in the row; null keeps every action in the row (no menu). */
    inlineNames: { type: Array, default: null },
    /** Name of the record, for the label of the menu button. */
    recordName: { type: String, default: '' },
})
const emit = defineEmits(['run', 'start'])
const { t } = useI18n()

const label = (action) => actionLabel(action, props.record, t)
/** Workflows with a run that has not ended: shown as a state, never as a button or a menu entry. */
const open = computed(() => props.actions.filter((action) => props.runOf(action, props.record)))
const startable = computed(() => props.actions.filter((action) => !open.value.includes(action)))
const inline = computed(() => (props.inlineNames ? startable.value.filter((action) => props.inlineNames.includes(action.name)) : startable.value))
/** Menu entries: everyday actions first, destructive ones last. */
const menu = computed(() => {
    const rest = startable.value.filter((action) => !inline.value.includes(action))
    return [...rest.filter((action) => !action.danger), ...rest.filter((action) => action.danger)]
})
/** A line parts the destructive entries from the others when the menu holds both. */
const dividerBefore = (index) => menu.value[index].danger && index > 0 && !menu.value[index - 1].danger

const more = ref(null)
/** The menu is rendered outside this component (the library moves it to the page body): found again by this mark. */
const menuId = `row-menu-${getCurrentInstance()?.uid ?? 0}`
const menuOpen = ref(false)
/** Focus goes back to the menu button once its entry was dealt with (keyboard and screen-reader users stay in place). */
const focusMore = () => (more.value?.$el ?? more.value)?.focus?.()
const entries = () => [...(document.querySelector(`[data-menu-id="${menuId}"]`)?.querySelectorAll('[role="menuitem"]') || [])]

/** The menu opened or closed: on opening, focus moves to its first entry once it is on screen. */
async function onOpenChange(open) {
    menuOpen.value = open
    if (!open) return
    await nextTick()
    // The overlay is rendered hidden, then placed and shown over the next frames: an entry takes focus only once it
    // is on screen, so wait for that (half a second at most).
    let frames = 0
    const focusFirst = () => {
        if (!menuOpen.value) return
        const first = entries()[0]
        first?.focus({ preventScroll: true })
        if (document.activeElement !== first && ++frames < 30) requestAnimationFrame(focusFirst)
    }
    requestAnimationFrame(focusFirst)
}

/** Close the menu and put focus back on its button. */
function closeMenu() {
    menuOpen.value = false
    focusMore()
}

/** Keys inside the open menu (see the component comment). */
function onMenuKey(event) {
    const items = entries()
    const at = items.indexOf(document.activeElement)
    const move = { ArrowDown: at + 1, ArrowUp: at - 1, Home: 0, End: items.length - 1 }[event.key]
    if (move !== undefined) {
        event.preventDefault()
        items[(move + items.length) % items.length]?.focus()
    } else if (event.key === ' ') {
        // Enter is the menu library's own; Space is added so both keys of a menu entry work.
        event.preventDefault()
        items[at]?.click()
    } else if (event.key === 'Escape' || event.key === 'Tab') {
        event.preventDefault()
        closeMenu()
    }
}

/** A menu entry was chosen: confirm when the action asks for it, with the text the row button uses. */
function choose(action) {
    menuOpen.value = false
    if (!needsConfirm(action) || hasFields(action)) {
        emit('start', action)
        focusMore()
        return
    }
    Modal.confirm({
        title: confirmText(action, props.record, t),
        content: props.recordName || undefined,
        okText: label(action),
        okButtonProps: action.danger ? { danger: true } : undefined,
        cancelText: t('text.resource.cancel'),
        onOk: () => emit('run', action),
        afterClose: focusMore,
    })
}
</script>

<template>
    <div class="flex flex-wrap items-center gap-1" data-test="row-actions">
        <resource-run-status
            v-for="action in open"
            :key="`run-${action.name}`"
            :run="runOf(action, record)"
            :name="label(action)"
            :expanded="expanded"
            :data-run-action="action.name"
        />
        <template v-for="action in inline" :key="action.name">
            <i-popconfirm
                v-if="needsConfirm(action) && !hasFields(action)"
                :title="confirmText(action, record, t)"
                :ok-text="label(action)"
                :cancel-text="t('text.resource.cancel')"
                @confirm="emit('run', action)"
            >
                <i-button size="sm" :data-action="action.name" :variant="variantOf(action)" :disabled="acting">{{ label(action) }}</i-button>
            </i-popconfirm>
            <i-button v-else size="sm" :data-action="action.name" :variant="variantOf(action)" :disabled="acting" @click="emit('start', action)">
                {{ label(action) }}
            </i-button>
        </template>
        <i-dropdown v-if="menu.length" :modelValue="menuOpen" :trigger="['click']" placement="bottomRight" :disabled="acting" @open-change="onOpenChange">
            <i-button
                ref="more"
                size="sm"
                data-test="row-more"
                aria-haspopup="menu"
                :aria-expanded="menuOpen ? 'true' : 'false'"
                :disabled="acting"
                :aria-label="recordName ? t('text.resource.more_actions_for', { name: recordName }) : t('text.resource.more_actions')"
            >
                {{ t('text.resource.more_actions') }}
                <i-icon class="size-3" icon="chevron-down" aria-hidden="true" />
            </i-button>
            <template #overlay>
                <i-menu data-test="row-menu" :data-menu-id="menuId" :selectable="false" @keydown="onMenuKey">
                    <template v-for="(action, index) in menu" :key="action.name">
                        <i-menu-divider v-if="dividerBefore(index)" />
                        <i-menu-item :danger="Boolean(action.danger)" :data-action="action.name" @click="choose(action)">{{ label(action) }}</i-menu-item>
                    </template>
                </i-menu>
            </template>
        </i-dropdown>
    </div>
</template>
