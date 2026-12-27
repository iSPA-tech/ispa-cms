/**
 * Plain stand-ins for the shared admin components the SocialHub screens use, so a spec reads the same markup the
 * owner sees: a button is a button (or a link when it has `href` or `to`), a menu is always open.
 */
import { IBadgeCount, ITabPanel, ITabs } from '@ispa-tech/element-vue'
import { config } from '@vue/test-utils'
import { defineComponent, h } from 'vue'

// The real Element tabs. Registered, not stubbed: test-utils copies a stub, and i-tabs then no longer knows its panels.
Object.assign(config.global.components, { 'i-tabs': ITabs, 'i-tab-panel': ITabPanel, 'i-badge-count': IBadgeCount })

const pass = (tag: string) => defineComponent({ setup: (_, { slots }) => () => h(tag, slots.default?.()) })

const IButton = defineComponent({
    inheritAttrs: false,
    props: { disabled: Boolean, loading: Boolean, nativeType: { type: String, default: 'button' }, href: { type: String, default: '' }, as: { type: String, default: '' }, to: { type: [String, Object], default: null } },
    emits: ['click'],
    setup(props, { attrs, slots, emit }) {
        return () => {
            const children = [slots.icon?.(), slots.default?.()]
            if (props.href || props.to) return h('a', { ...attrs, href: props.href || '#' }, children)
            return h('button', { ...attrs, type: props.nativeType, disabled: props.disabled || props.loading || undefined, onClick: (event: Event) => emit('click', event) }, children)
        }
    },
})

const IAlert = defineComponent({
    props: { message: { type: String, default: '' }, title: { type: String, default: '' }, description: { type: String, default: '' } },
    setup: (props, { slots }) => () => h('div', [props.title, props.message, props.description, slots.default?.(), slots.action?.()]),
})

const IMenuItem = defineComponent({
    emits: ['click'],
    setup: (_, { slots, emit }) => () => h('button', { type: 'button', role: 'menuitem', onClick: () => emit('click', {}) }, [slots.icon?.(), slots.default?.()]),
})

export const socialHubStubs = {
    breadcrumbs: defineComponent({
        props: { items: { type: Array, default: () => [] } },
        setup: (props, { slots }) => () =>
            h('header', [(props.items as { text?: string }[]).map((item) => item.text).join(' '), slots.badge?.(), slots.description?.(), slots.default?.()]),
    }),
    'i-box': pass('div'),
    'i-button': IButton,
    'i-icon': defineComponent({ props: { icon: { type: String, default: '' } }, setup: (props) => () => h('i', { 'data-icon': props.icon }) }),
    'i-tag': pass('span'),
    // A plain checkbox with the switch role: `setValue(true)` turns it on.
    'i-switch': defineComponent({
        inheritAttrs: false,
        props: { modelValue: { type: Boolean, default: false }, disabled: Boolean },
        emits: ['update:modelValue'],
        setup: (props, { attrs, emit }) => () =>
            h('input', {
                ...attrs,
                type: 'checkbox',
                role: 'switch',
                checked: props.modelValue,
                disabled: props.disabled || undefined,
                onChange: (event: Event) => emit('update:modelValue', (event.target as HTMLInputElement).checked),
            }),
    }),
    // Only what a screen hands over; a spec answers with `$emit('update:modelValue', …)`.
    'i-select': defineComponent({
        props: { modelValue: { type: [String, Array], default: null }, options: { type: Array, default: () => [] }, mode: { type: String, default: '' }, placeholder: { type: String, default: '' }, disabled: Boolean },
        emits: ['update:modelValue'],
        setup: () => () => h('div'),
    }),
    'i-alert': IAlert,
    'i-dropdown': defineComponent({ setup: (_, { slots }) => () => h('div', [slots.default?.(), slots.overlay?.()]) }),
    'i-menu': pass('div'),
    'i-menu-item': IMenuItem,
    'router-link': defineComponent({ props: { to: { type: [String, Object], default: null } }, setup: (_, { slots }) => () => h('a', slots.default?.()) }),
}
