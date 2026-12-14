import { defineComponent, getCurrentInstance, h, type Component } from 'vue'

/**
 * Adapters for specs that stub Ant Design Vue components.
 *
 * A page that moved to iSPA Element renders `<i-switch>`, `<i-alert>` and `<i-empty>` with the element props. A
 * stub written for the Ant Design tag reads the Ant Design props, so each adapter wraps such a stub and feeds it
 * the element props under their old names. A spec then registers the same stub under both tags:
 *
 *   stubs: { 'a-switch': SwitchStub, 'i-switch': asElementSwitch(SwitchStub) }
 *
 * and keeps working for pages before and after their migration.
 */

type Stub = Component | Record<string, unknown> | boolean

// The wrapped stub carries the Ant Design tag as its name. Under `shallowMount` Vue Test Utils replaces every nested
// component it cannot resolve from `stubs`; with this name it resolves the spec's own `a-*` stub instead.
const usable = (stub: Stub, name: string): Component =>
    typeof stub === 'boolean' ? ({ name, template: '<div><slot /></div>' } as Component) : ({ ...(stub as object), name } as Component)

/** `<i-switch>` (modelValue, valueOn, valueOff, textOn, textOff) on a stub written for `<a-switch>`. */
export function asElementSwitch(stub: Stub): Component {
    const inner = usable(stub, 'a-switch')
    return defineComponent({
        name: 'ElementSwitchStub',
        inheritAttrs: false,
        props: {
            modelValue: { type: [Boolean, String, Number], default: null },
            valueOn: { type: [Boolean, String, Number], default: true },
            valueOff: { type: [Boolean, String, Number], default: false },
            textOn: { type: String, default: undefined },
            textOff: { type: String, default: undefined },
            disabled: { type: Boolean, default: undefined },
            loading: { type: Boolean, default: undefined },
            size: { type: String, default: undefined },
        },
        emits: ['update:modelValue', 'change'],
        setup(props, { emit, attrs, slots }) {
            // Ant Design emits both `update:checked` and `change` for one toggle; the element emits one update.
            let last: unknown
            let pending = false
            const update = (value: unknown) => {
                if (pending && value === last) return
                pending = true
                last = value
                queueMicrotask(() => {
                    pending = false
                })
                emit('update:modelValue', value)
                // The element switch then emits `change` with the event first: pages run their handlers from it.
                emit('change', new Event('click'), value)
            }
            return () =>
                h(
                    inner,
                    {
                        ...attrs,
                        checked: props.modelValue,
                        checkedValue: props.valueOn,
                        unCheckedValue: props.valueOff,
                        checkedChildren: props.textOn,
                        unCheckedChildren: props.textOff,
                        // Only when set: an unset boolean must not reach a stub's root as `disabled="false"`.
                        disabled: props.disabled || undefined,
                        loading: props.loading || undefined,
                        size: props.size,
                        'onUpdate:checked': update,
                        // A stub whose root is a native input lets the DOM `change` event through: that is not a value.
                        onChange: (value: unknown) => {
                            if (!(value instanceof Event)) update(value)
                        },
                    },
                    slots,
                )
        },
    })
}

/** `<i-segmented>` (modelValue) on a stub written for `<a-segmented>` (value, update:value). */
export function asElementSegmented(stub: Stub): Component {
    const inner = usable(stub, 'a-segmented')
    return defineComponent({
        name: 'ElementSegmentedStub',
        inheritAttrs: false,
        props: { modelValue: { type: [String, Number], default: undefined } },
        emits: ['update:modelValue', 'change'],
        setup(props, { emit, attrs, slots }) {
            return () =>
                h(
                    inner,
                    {
                        ...attrs,
                        value: props.modelValue,
                        'onUpdate:value': (value: unknown) => emit('update:modelValue', value),
                        // As in the switch adapter: a native `change` event that bubbles is not a value.
                        onChange: (value: unknown) => {
                            if (!(value instanceof Event)) emit('change', value)
                        },
                    },
                    slots,
                )
        },
    })
}

// A page that moved to the element tags writes element sizes; a stub written for the Ant Design tag, and the spec
// around it, still read Ant Design's names.
const ANTD_SIZE: Record<string, string> = { xs: 'small', base: 'middle', lg: 'large' }
const antdSize = (size: unknown) => (typeof size === 'string' ? (ANTD_SIZE[size] ?? size) : size)

/**
 * An element field (`modelValue`) on a stub written for the Ant Design field it replaced (`value`, or `checked`
 * for a checkbox): `<i-input>`, `<i-textarea>`, `<i-input-number>`, `<i-select>`, `<i-auto-complete>`,
 * `<i-checkbox>`, `<i-checkbox-group>` and `<i-radio-group>`. Every other attribute and listener (`@change`,
 * `@search`, `placeholder`, `data-testid`) reaches the stub as it is.
 */
export function asElementField(stub: Stub, antdTag: string, valueProp: string = antdTag === 'a-checkbox' ? 'checked' : 'value'): Component {
    const inner = usable(stub, antdTag)
    // The adapter declares the stub's own props, so a spec that finds the field by its element still reads them
    // (`findComponent('[data-testid="level"]').props('options')`).
    const declared = (inner as { props?: string[] | Record<string, unknown> }).props
    const names = (Array.isArray(declared) ? declared : Object.keys(declared ?? {})).filter((name) => name !== valueProp && name !== 'modelValue')
    return defineComponent({
        name: 'ElementFieldStub',
        inheritAttrs: false,
        props: { modelValue: { type: null, default: undefined }, ...Object.fromEntries(names.map((name) => [name, { type: null, default: undefined }])) },
        emits: ['update:modelValue'],
        setup(props, { emit, attrs, slots }) {
            // A spec that drives the field with the Ant Design event (`vm.$emit('update:value', x)`) reaches v-model.
            const instance = getCurrentInstance() as unknown as { emit: (event: string, ...args: unknown[]) => void }
            const original = instance.emit
            instance.emit = (event, ...args) => original(event === `update:${valueProp}` ? 'update:modelValue' : event, ...args)
            return () => {
                const { modelValue, ...own } = props as Record<string, unknown>
                // Only the props the page set go down: an unset one must not override the stub's default.
                const passed: Record<string, unknown> = Object.fromEntries(Object.entries({ ...attrs, ...own }).filter(([, value]) => value !== undefined))
                if ('size' in passed) passed.size = antdSize(passed.size)
                return h(inner, { ...passed, [valueProp]: modelValue, [`onUpdate:${valueProp}`]: (value: unknown) => emit('update:modelValue', value) }, slots)
            }
        },
    })
}

/**
 * `<i-button>` (variant, nativeType, element sizes) on a stub written for `<a-button>` (type, htmlType, Ant Design
 * sizes). Every other attribute and listener reaches the stub as it is.
 */
export function asElementButton(stub: Stub): Component {
    const inner = usable(stub, 'a-button')
    const declared = (inner as { props?: string[] | Record<string, unknown> }).props
    const names = (Array.isArray(declared) ? declared : Object.keys(declared ?? {})).filter((name) => !['type', 'htmlType', 'variant', 'nativeType', 'size'].includes(name))
    return defineComponent({
        name: 'ElementButtonStub',
        inheritAttrs: false,
        props: {
            variant: { type: String, default: undefined },
            nativeType: { type: String, default: undefined },
            size: { type: String, default: undefined },
            ...Object.fromEntries(names.map((name) => [name, { type: null, default: undefined }])),
        },
        setup(props, { attrs, slots }) {
            return () => {
                const { variant, nativeType, size, ...own } = props as Record<string, unknown>
                const passed = Object.fromEntries(Object.entries({ ...attrs, ...own }).filter(([, value]) => value !== undefined))
                return h(inner, { ...passed, type: variant, htmlType: nativeType, size: antdSize(size) }, slots)
            }
        },
    })
}

/** The kind of a found button, whichever package renders it: Ant Design's `type` or the element `variant`. */
export const buttonKind = (found: { props: (name?: string) => any }): string | undefined => found.props('type') ?? found.props('variant')

/** `<i-alert>` (variant, dismissible, slots title and default) on a stub written for `<a-alert>`. */
export function asElementAlert(stub: Stub): Component {
    const inner = usable(stub, 'a-alert')
    return defineComponent({
        name: 'ElementAlertStub',
        inheritAttrs: false,
        props: {
            variant: { type: String, default: undefined },
            type: { type: String, default: undefined },
            message: { type: String, default: undefined },
            description: { type: String, default: undefined },
            showIcon: { type: Boolean, default: undefined },
            dismissible: { type: Boolean, default: undefined },
        },
        emits: ['close'],
        setup(props, { emit, attrs, slots }) {
            return () => {
                const { title, default: body, ...rest } = slots
                return h(
                    inner,
                    {
                        ...attrs,
                        type: props.variant ?? props.type,
                        message: props.message,
                        description: props.description,
                        showIcon: props.showIcon,
                        closable: props.dismissible,
                        onClose: (...args: unknown[]) => emit('close', ...args),
                    },
                    { ...rest, ...(title ? { message: title } : {}), ...(body ? { description: body } : {}) },
                )
            }
        },
    })
}

/** `<i-empty>` (its `title` as the one message, the `action` slot) on a stub written for `<a-empty>` (`description`, default slot). */
export function asElementEmpty(stub: Stub): Component {
    const inner = usable(stub, 'a-empty')
    return defineComponent({
        name: 'ElementEmptyStub',
        inheritAttrs: false,
        props: { title: { type: String, default: undefined }, description: { type: String, default: undefined } },
        setup(props, { attrs, slots }) {
            return () => {
                const { action, ...rest } = slots
                return h(inner, { ...attrs, description: props.description ?? props.title }, { ...rest, ...(action ? { default: action } : {}) })
            }
        },
    })
}

// --- Assertions that hold for a page before and after its migration (real mounts) ---------------------------------

const ALERT_TONES: Record<string, string> = { info: 'info', success: 'success', warning: 'warning', error: 'danger' }

/** CSS selector for an alert of one kind, as Ant Design or as the element component renders it. */
export const alertSelector = (kind: 'info' | 'success' | 'warning' | 'error', inside = ''): string =>
    [`.ant-alert-${kind}`, `.i-alert.bg-${ALERT_TONES[kind]}-soft`].map((selector) => `${selector}${inside ? ` ${inside}` : ''}`).join(', ')

/** CSS selector for any alert, with an optional descendant (`anyAlertSelector('button')`). */
export const anyAlertSelector = (inside = ''): string => ['.ant-alert', '.i-alert'].map((selector) => `${selector}${inside ? ` ${inside}` : ''}`).join(', ')

// The palette classes of `i-tag` for the Ant Design colour names the specs look at.
const TAG_PALETTE: Record<string, string> = { green: 'bg-green-50', gold: 'bg-yellow-50', orange: 'bg-amber-50', red: 'bg-red-50' }

/** True when a tag element shows this Ant Design colour, in either markup. */
export const tagHasColor = (tag: Element | null | undefined, color: string): boolean =>
    Boolean(tag && (tag.classList.contains(`ant-tag-${color}`) || (TAG_PALETTE[color] !== undefined && tag.classList.contains(TAG_PALETTE[color]))))

type Found = { exists: () => boolean; props: (name?: string) => any; vm: any }
type Mounted = { findAllComponents: (selector: { name: string }) => Found[] }

const MODEL_OF_ANTD = new Set(['value', 'checked'])

/**
 * A found component that a spec drives the Ant Design way, whichever package renders it. On an element component
 * `vm.$emit('update:value', x)` and `vm.$emit('update:checked', x)` reach its v-model, and `props('value')` and
 * `props('checked')` read it. An Ant Design component, a stub, or an empty wrapper is handed back as it is.
 */
export function asAntdField<T extends Found>(found: T): T {
    if (!found || !found.exists() || !('modelValue' in (found.props() ?? {}))) return found
    const vm = new Proxy(found.vm, {
        get(target, key) {
            if (key !== '$emit') return Reflect.get(target, key)
            return (event: string, ...args: unknown[]) => target.$emit(event.startsWith('update:') && MODEL_OF_ANTD.has(event.slice(7)) ? 'update:modelValue' : event, ...args)
        },
    })
    return new Proxy(found, {
        get(target, key) {
            if (key === 'vm') return vm
            if (key === 'props') return (name?: string) => (name && MODEL_OF_ANTD.has(name) ? target.props('modelValue') : target.props(name))
            const value = Reflect.get(target, key)
            return typeof value === 'function' ? value.bind(target) : value
        },
    })
}

type Kind =
    | 'Popconfirm' | 'Tooltip' | 'Switch'
    | 'Select' | 'Input' | 'InputSearch' | 'InputPassword' | 'InputNumber' | 'Textarea' | 'AutoComplete' | 'Checkbox' | 'CheckboxGroup' | 'Radio' | 'RadioGroup' | 'RadioButton' | 'Button'

// Ant Design's search and password inputs are element inputs of that type.
const INPUT_TYPE: Partial<Record<Kind, string>> = { InputSearch: 'search', InputPassword: 'password' }

/**
 * The components of one kind in a mounted tree, whichever package renders them: `componentsOf(wrapper, 'Select')`.
 * Each can be driven the Ant Design way (see asAntdField).
 */
export const componentsOf = (wrapper: Mounted, kind: Kind) => {
    const type = INPUT_TYPE[kind]
    const element = type ? wrapper.findAllComponents({ name: 'IInput' }).filter((item) => item.props('type') === type) : wrapper.findAllComponents({ name: `I${kind}` })
    return [...wrapper.findAllComponents({ name: `A${kind}` }), ...element].map(asAntdField)
}

const KINDS: Kind[] = ['Select', 'Input', 'InputNumber', 'Textarea', 'AutoComplete', 'Checkbox', 'CheckboxGroup', 'Radio', 'RadioGroup', 'RadioButton', 'Button', 'Switch']

/**
 * The field component at an element, found by a CSS selector: `componentAt(wrapper, '[data-testid="level"]')`.
 * An Ant Design field carries a test id on its root; an element field puts it on its native input, inside the
 * root. This finds the field either way (the innermost one that holds the element), ready to be driven the Ant
 * Design way. When nothing matches, the empty wrapper of `findComponent(selector)` comes back.
 */
export function componentAt(wrapper: Mounted & { find: (selector: string) => { exists: () => boolean; element: Element }; findComponent: (selector: string) => Found }, selector: string): Found {
    const direct = wrapper.findComponent(selector)
    if (direct.exists()) return asAntdField(direct)
    const target = wrapper.find(selector)
    if (!target.exists()) return direct
    const holders = KINDS.flatMap((kind) => componentsOf(wrapper, kind)).filter((item) => (item as unknown as { element: Element }).element.contains(target.element))
    // The innermost holder: the one no other holder sits inside.
    const inner = holders.find((item) => !holders.some((other) => other !== item && (item as unknown as { element: Element }).element.contains((other as unknown as { element: Element }).element) && (item as unknown as { element: Element }).element !== (other as unknown as { element: Element }).element))
    return inner ?? direct
}

/** Whether a mounted switch is on: Ant Design holds it in `checked`, the element component in `modelValue`. */
export const switchIsOn = (item: { props: (name?: string) => any }): boolean => {
    const props = item.props()
    return 'modelValue' in props ? props.modelValue === (props.valueOn ?? true) : props.checked === true
}

/** The element to click for a switch found by a test id: the element component puts the id on its wrapper. */
export const switchControl = (found: Element | null): Element | null => found?.querySelector('button[role="switch"]') ?? found

/**
 * Both tags of one control for a spec stub object: the Ant Design stub as written, and the same stub behind the
 * element's `modelValue`. Spread it into `stubs`: `...withElement('a-rate', RateStub)`.
 */
export function withElement(antdTag: string, stub: Stub, valueProp?: string): Record<string, Component> {
    return {
        [antdTag]: usable(stub, antdTag),
        [antdTag.replace(/^a-/, 'i-')]: asElementField(stub, antdTag, valueProp),
    }
}
