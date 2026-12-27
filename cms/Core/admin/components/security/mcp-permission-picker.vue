<template>
    <fieldset class="m-0 flex min-w-0 flex-col gap-3 border-0 p-0" :data-testid="testId">
        <legend class="mb-1 block p-0 text-sm font-medium">{{ t('text.security_tokens.mcp.modules_label') }}</legend>
        <p class="m-0 text-xs text-ink-muted">{{ t('text.security_tokens.mcp.modules_some_hint') }}</p>
        <div class="flex flex-wrap gap-2">
            <i-button size="sm" :disabled="disabled" :data-testid="`${testId}-all-reads`" @click="pickReads">
                <template #icon><i-icon icon="check-all" class="size-3.5" /></template>
                {{ t('text.security_tokens.mcp.pick_reads') }}
            </i-button>
            <i-button v-if="value.scopes.length" size="sm" :disabled="disabled" :data-testid="`${testId}-clear`" @click="emitValue(new Set(), {})">
                <template #icon><i-icon icon="close" class="size-3.5" /></template>
                {{ t('text.security_tokens.mcp.pick_none') }}
            </i-button>
        </div>
        <div class="gap-3" :class="wide ? 'lg:columns-2' : ''">
            <div
                v-for="module in permissions"
                :key="module.key"
                role="group"
                :aria-label="module.name || module.key"
                class="mb-3 flex min-w-0 break-inside-avoid flex-col gap-2 rounded-lg border border-border p-3"
                :data-testid="`${testId}-module-${module.key}`"
            >
                <div class="text-sm font-semibold break-words">{{ module.name || module.key }}</div>
                <div v-for="scope in module.scopes" :key="scope.name" class="min-w-0">
                    <i-checkbox
                        class="m-0 break-words"
                        :modelValue="value.scopes.includes(scope.name)"
                        :disabled="disabled"
                        :data-testid="`${testId}-option-${scope.name}`"
                        @update:modelValue="(on) => toggle(scope.name, on)"
                    >
                        {{ mcpScopeLabel(scope, t) }}
                        <!-- Inside the label, so a tag that wraps lines up with the text and not with the tick box. -->
                        <i-tag v-if="scope.changes" color="orange" class="m-0 ml-1">{{ t('text.security_tokens.mcp.changes_tag') }}</i-tag>
                        <i-tag v-if="scope.private" class="m-0 ml-1">{{ t('text.security_tokens.mcp.private_tag') }}</i-tag>
                    </i-checkbox>
                    <p v-if="scope.hint" class="m-0 pl-6 text-xs text-ink-muted">{{ t(scope.hint) }}</p>
                </div>
                <!-- Which items (mailboxes) the ticked permissions of this module apply to; never "all of them". -->
                <div
                    v-if="module.items && uses(module)"
                    role="group"
                    :aria-label="t(module.items.label)"
                    class="flex min-w-0 flex-col gap-1 border-t border-border pt-2"
                    :data-testid="`${testId}-items-${module.key}`"
                >
                    <div class="text-sm font-medium">{{ t(module.items.label) }}</div>
                    <p v-if="module.items.hint" class="m-0 text-xs text-ink-muted">{{ t(module.items.hint) }}</p>
                    <div class="-m-1 flex max-h-60 flex-col gap-1 overflow-y-auto p-1">
                        <i-checkbox
                            v-for="option in module.items.options"
                            :key="option.id"
                            class="m-0 break-all"
                            :modelValue="(value.items[module.key] || []).includes(option.id)"
                            :disabled="disabled"
                            :data-testid="`${testId}-item-${option.id}`"
                            @update:modelValue="(on) => toggleItem(module, option.id, on)"
                        >
                            {{ option.name }}
                        </i-checkbox>
                    </div>
                    <p v-if="!module.items.options.length" class="m-0 text-xs text-ink-muted">{{ t('text.security_tokens.mcp.items_empty') }}</p>
                </div>
            </div>
        </div>
        <p v-if="error" class="m-0 text-xs text-red-600 dark:text-danger-ink" role="alert" :data-testid="`${testId}-error`">{{ t(error) }}</p>
    </fieldset>
</template>

<script setup>
/**
 * What a token may do: the permissions each module declares, and for modules that ask for it (mailboxes) the items they
 * apply to. The value is `{ scopes: string[], items: { [module]: id[] } }`. Ticking a permission ticks the ones it needs;
 * clearing one clears those that need it. The parent refuses an incomplete choice ({@link mcpPermissionError}).
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { mcpScopeLabel } from '@/libs/securityTokens'

const props = defineProps({
    modelValue: { type: Object, default: null },
    permissions: { type: Array, default: () => [] },
    disabled: { type: Boolean, default: false },
    /** Two columns on a large screen (the dialog stays with one). */
    wide: { type: Boolean, default: false },
    error: { type: String, default: '' },
    testId: { type: String, default: 'mcp-permissions' },
})
const emit = defineEmits(['update:modelValue'])
const { t } = useI18n()

const value = computed(() => ({ scopes: props.modelValue?.scopes || [], items: props.modelValue?.items || {} }))
const scopes = computed(() => props.permissions.flatMap((module) => module.scopes))
const uses = (module, picked = value.value.scopes) => module.scopes.some((scope) => picked.includes(scope.name))

/** Send the choice in the order the site lists it; items of a module without a ticked permission are dropped. */
const emitValue = (picked, items) => {
    const names = scopes.value.map((scope) => scope.name).filter((name) => picked.has(name))
    const kept = props.permissions.filter((module) => module.items && uses(module, names) && items[module.key]?.length)
    emit('update:modelValue', { scopes: names, items: Object.fromEntries(kept.map((module) => [module.key, items[module.key]])) })
}

const toggle = (name, on) => {
    const picked = new Set(value.value.scopes)
    const visit = (current) => {
        if (on) picked.add(current)
        else picked.delete(current)
        const next = on
            ? scopes.value.find((scope) => scope.name === current)?.requires || []
            : scopes.value.filter((scope) => picked.has(scope.name) && scope.requires?.includes(current)).map((scope) => scope.name)
        next.forEach(visit)
    }
    visit(name)
    emitValue(picked, value.value.items)
}

const toggleItem = (module, id, on) => {
    const ids = new Set(value.value.items[module.key] || [])
    if (on) ids.add(id)
    else ids.delete(id)
    const ordered = module.items.options.map((option) => option.id).filter((option) => ids.has(option))
    emitValue(new Set(value.value.scopes), { ...value.value.items, [module.key]: ordered })
}

/** Add every read permission that needs no further pick; private data (mail, tickets, orders) is always ticked by hand. */
const pickReads = () => {
    const picked = new Set(value.value.scopes)
    props.permissions.filter((module) => !module.items).forEach((module) => module.scopes.forEach((scope) => scope.changes || scope.private || picked.add(scope.name)))
    emitValue(picked, value.value.items)
}
</script>
