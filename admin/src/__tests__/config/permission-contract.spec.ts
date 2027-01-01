/**
 * Permission Contract, admin side: checks C2, C5, C6 and the static part of C7 (the backend side is
 * `tests/Feature/Permissions/PermissionContractTest.php` of ispa-cms).
 *
 * Both suites read the same two files of `ispa-cms/cms/Core/tests/Contract/`: the confirmed rules of each screen
 * (`permission-contract.json`) and the defined keys (`permission-catalog.json`). They are test input only; the admin
 * never reads them.
 *
 * Limits of C6, a static reading of the page source and of the components the entry names:
 * - it reads literal keys only. A key built at run time is reported as "not readable" and needs an exception;
 * - it proves that the page asks a key somewhere, not that a control is hidden, nor that the right control asks it;
 * - it does not follow imports: a child component that is not named in `screen.components` is not read;
 * - it sees `can()`, `rule()` and `canRecord()` only, not a permission checked in another way.
 *
 * C7 closes the gap for the declared controls: each one is either drawn with and without its key by
 * `permission-contract-controls.spec.ts`, or names the screen spec and the two tests that prove it, or is open to whoever
 * opened the screen (`"proof": "route"`). For a named spec this file only checks that the two tests exist.
 *
 * The checks are plain functions of (contract, facts), so the self-tests at the end also run them on wrong input. An
 * exception of the contract file excuses exactly one `where`, or one undefined `key`; an exception of C5 or C6 that no
 * longer matches a disagreement fails the spec.
 */
import fs from 'node:fs'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@/mixins', () => ({
    perm: (moduleName: string) => moduleName,
    rule: () => true,
}))

import { router } from '../../config/route'
import mainNav from '../../config/navigation'
import { settingGroups } from '@/config/setting-registry'

import { mountedControlsOf } from '../helpers/permission-contract-controls'
import {
    available, catalog, contract, contractPath, contractTitle, isAll, isAny, isResourceScreen, keysOf, openIssues, readSource, satisfied, staleExceptions,
    type Entry, type Issue, type Needs, type PageScreen, type Proof,
} from '../helpers/permission-contract'

/** One place that states who may open a screen: `rule` as the admin writes it, or undefined when the place is absent. */
type Door = { rule?: unknown; webmasterOnly?: boolean; resource?: string }
type Doors = { route?: Door; nav?: Door; registry?: Door }

// --- The contract and its vocabulary ---------------------------------------------------------------------------------

/** One spelling for equal rules: sorted, without repeats, a list of one is its only item. */
const canonical = (needs: Needs): string => {
    if (typeof needs === 'string') return needs
    const kind = isAll(needs) ? 'allOf' : 'anyOf'
    const items = [...new Set((isAll(needs) ? needs.allOf : (needs as { anyOf: Needs[] }).anyOf).map(canonical))].sort()
    return items.length === 1 ? items[0] : `${kind}(${items.join(', ')})`
}

/** A rule of a route, a menu entry or the registry in the vocabulary of the contract; null when it has no rule. */
const toNeeds = (rule: any): Needs | null => {
    if (!rule || (Array.isArray(rule) && rule.length === 0)) return null
    if (typeof rule === 'string') return rule
    if (Array.isArray(rule)) return { anyOf: rule.map((item) => toNeeds(item) as Needs) }
    if (rule.t === 'legacy') return `${rule.r}.${rule.a}`
    if (rule.t === 'action') return `${rule.m}.${rule.r}.${rule.a}`
    if (rule.t === 'allOf') return { allOf: rule.items.map(toNeeds) }
    if (rule.t === 'anyOf') return { anyOf: rule.items.map(toNeeds) }
    // Presets and module checks have no counterpart in the contract: they equal nothing.
    return `unknown rule ${JSON.stringify(rule)}`
}

// --- Checks: plain functions of (contract, facts) --------------------------------------------------------------------

/** C2: every key a contract names is defined. */
const checkKeys = (entry: Entry, catalog: string[]): Issue[] => {
    const rules: [string, Needs][] = [
        ...(entry.opens_with ? [['opens_with', entry.opens_with] as [string, Needs]] : []),
        ...(entry.controls || []).map((control): [string, Needs] => [`control ${control.name}`, control.needs]),
        ...(entry.reads || []).map((key): [string, Needs] => [`reads ${key}`, key]),
        ...(entry.api || []).filter((api) => api.needs).map((api): [string, Needs] => [`api ${api.method} ${api.uri}`, api.needs as Needs]),
    ]
    return rules.flatMap(([place, needs]) =>
        [...new Set(keysOf(needs))]
            .filter((key) => !catalog.includes(key))
            .map((key) => ({ where: `C2 ${entry.id} ${place}: ${key}`, detail: 'the key is not defined', key }))
    )
}

/** C5: the route, its menu entry and its Settings hub entry open with the rule of the contract. */
const checkDoors = (entry: Entry, doors: Doors): Issue[] => {
    if (!entry.screen || (isResourceScreen(entry.screen) && !entry.screen.route)) return []
    const issues: Issue[] = []
    if (isResourceScreen(entry.screen) && doors.route && doors.route.resource !== entry.screen.resource) {
        issues.push({ where: `C5 ${entry.id} resource`, detail: `the route shows ${doors.route.resource ?? 'no resource'}, the contract says ${entry.screen.resource}` })
    }
    const expected = entry.opens_with ? canonical(entry.opens_with) : 'no rule'
    const declared: Record<keyof Doors, boolean> = { route: true, nav: entry.screen.nav === true, registry: entry.screen.registry === true }

    for (const place of ['route', 'nav', 'registry'] as const) {
        const door = doors[place]
        const where = `C5 ${entry.id} ${place}`
        if (Boolean(door) !== declared[place]) {
            issues.push({ where, detail: door ? 'exists, but the contract says it does not' : 'does not exist' })
            continue
        }
        if (!door) continue
        const needs = toNeeds(door.rule)
        const actual = needs ? canonical(needs) : 'no rule'
        if (actual !== expected) issues.push({ where, detail: `opens with ${actual}, the contract says ${expected}` })
        if (Boolean(door.webmasterOnly) !== Boolean(entry.webmasterOnly)) {
            issues.push({ where, detail: `Webmaster only: ${Boolean(door.webmasterOnly)}, the contract says ${Boolean(entry.webmasterOnly)}` })
        }
    }
    return issues
}

/** The keys every account that opened the screen holds: the route has asked them already. */
const heldKeys = (needs?: Needs): string[] => {
    if (!needs || typeof needs === 'string') return needs ? [needs] : []
    return isAll(needs) ? needs.allOf.flatMap(heldKeys) : []
}

/**
 * C6: the page asks defined, declared keys only, and asks every key its controls and optional reads need. A key of the
 * opening rule may be asked again by the page but does not have to be: the route asks it (C5).
 */
const checkPage = (entry: Entry, asked: { keys: string[]; unreadable: string[] }, catalog: string[]): Issue[] => {
    const needed = [...new Set([...(entry.controls || []).flatMap((control) => keysOf(control.needs)), ...(entry.reads || [])])]
    const declared = [...needed, ...(entry.opens_with ? keysOf(entry.opens_with) : [])]
    const held = heldKeys(entry.opens_with)
    return [
        ...asked.keys
            .filter((key) => !catalog.includes(key))
            .map((key) => ({ where: `C6 ${entry.id} asks undefined ${key}`, detail: 'the page asks a key that is not defined', key })),
        ...asked.keys
            .filter((key) => !declared.includes(key))
            .map((key) => ({ where: `C6 ${entry.id} asks undeclared ${key}`, detail: 'no control, read or opening rule declares it' })),
        ...needed
            .filter((key) => !held.includes(key) && !asked.keys.includes(key))
            .map((key) => ({ where: `C6 ${entry.id} never asks ${key}`, detail: 'the contract declares it, the page never asks it' })),
        ...asked.unreadable.map((call) => ({ where: `C6 ${entry.id} not readable: ${call}`, detail: 'the key is built at run time' })),
    ]
}

/** Whether a spec has a test with exactly this title that runs. */
const hasTest = (source: string, title: string): boolean =>
    ["'", '"', '`'].some((quote) => source.includes(`(${quote}${title}${quote}`)) && !/\bit\.(skip|todo|fails)\b|\bdescribe\.skip\(/.test(source)

/**
 * C7, static part: every control has a proof. `mounted` are the controls `permission-contract-controls.spec.ts` draws;
 * `readSpec` gives the source of a spec, or null when it does not exist.
 */
const checkProofs = (entry: Entry, mounted: string[], readSpec: (file: string) => string | null): Issue[] => {
    const issues: Issue[] = []
    const without: string[] = []
    for (const { name, needs, proof } of entry.controls || []) {
        const where = `C7 ${entry.id} control ${name}: proof`
        if (!proof) {
            if (!mounted.includes(name)) without.push(name)
        } else if (proof === 'route') {
            if (!satisfied(needs, heldKeys(entry.opens_with))) issues.push({ where, detail: 'the opening rule does not include its key' })
        } else {
            const source = readSpec(proof.spec)
            const missing = [proof.absent, proof.present].filter((title) => !title || !source || !hasTest(source, title))
            if (missing.length > 0) issues.push({ where, detail: `${proof.spec} has no running test ${missing.map((title) => `"${title}"`).join(', ')}` })
        }
    }
    if (without.length > 0) issues.push({ where: `C7 ${entry.id}: controls without proof`, detail: without.join(', ') })
    return issues
}

/** The exceptions that lack a reason, a scope or a basis, or that name no place. */
const incompleteExceptions = (exceptions: any[]): string[] =>
    exceptions
        .filter((item) => ['reason', 'scope', 'basis'].some((field) => !String(item[field] ?? '').trim()) || Boolean(item.key) === Boolean(item.where))
        .map((item) => JSON.stringify(item))

// --- Reading a page --------------------------------------------------------------------------------------------------

/** The arguments of a call whose bracket opens at `start`, split at the top level. */
const readArguments = (source: string, start: number): string[] => {
    const parts = ['']
    let depth = 0
    let quote = ''
    for (let i = start; i < source.length; i++) {
        const char = source[i]
        if (quote) {
            if (char === quote && source[i - 1] !== '\\') quote = ''
        } else if (`'"\``.includes(char)) {
            quote = char
        } else if ('([{'.includes(char)) {
            depth++
            if (depth === 1) continue
        } else if (')]}'.includes(char)) {
            depth--
            if (depth === 0) break
        } else if (char === ',' && depth === 1) {
            parts.push('')
            continue
        }
        parts[parts.length - 1] += char
    }
    return parts.map((part) => part.trim().replace(/\s+/g, ' ')).filter(Boolean)
}

const literal = (text: string): string | null => /^(['"])([\w.-]+)\1$/.exec(text)?.[2] ?? null

/** Both keys of a call that chooses between two written keys: `rule(id ? 'menu.update' : 'menu.create')`. */
const literalChoice = (text: string): string[] | null => {
    const match = /^[^?]+\? (['"])([\w-]+(?:\.[\w-]+)+)\1 : (['"])([\w-]+(?:\.[\w-]+)+)\3$/.exec(text)
    return match && [match[2], match[4]]
}

/**
 * The permission keys a page asks in `can()`, `rule()` and `canRecord()` calls, and the calls whose key is not written
 * out in the call.
 */
const readAskedKeys = (source: string): { keys: string[]; unreadable: string[] } => {
    const code = source
        .replace(/<!--[\s\S]*?-->/g, '')
        .replace(/\/\*[\s\S]*?\*\//g, '')
        .replace(/(^|\s)\/\/.*$/gm, '$1')
    const keys = new Set<string>()
    const unreadable = new Set<string>()

    for (const match of code.matchAll(/(?<![\w.$])(can|rule|canRecord)\(/g)) {
        const args = readArguments(code, match.index + match[0].length - 1)
        // canRecord(keys, record, options): only the first argument names permissions.
        const named = match[1] === 'canRecord' ? args.slice(0, 1) : args
        const list = named.length === 1 && named[0].startsWith('[') ? readArguments(named[0], 0) : null
        const choice = named.length === 1 ? literalChoice(named[0]) : null
        if (choice) {
            choice.forEach((key) => keys.add(key))
            continue
        }
        const values = (list || named).map(literal)
        const found = list || values.length === 1 ? values : [values.includes(null) ? null : values.join('.')]
        if (found.length > 0 && found.every((key) => key?.includes('.'))) found.forEach((key) => keys.add(key as string))
        else unreadable.add(`${match[1]}(${args.join(', ')})`)
    }
    return { keys: [...keys].sort(), unreadable: [...unreadable] }
}

// --- The contract against the real admin -----------------------------------------------------------------------------

const findRoute = (routes: any[], name: string): any => {
    for (const route of routes) {
        if (route?.name === name && !route.redirect) return route
        const child = findRoute(route?.children || [], name)
        if (child) return child
    }
    return undefined
}
/** Menu entries without children: a group may carry the name of its first screen, with a rule of its own. */
const navLeaves = (items: any[] = []): any[] => items.flatMap((item) => (item.children?.length ? navLeaves(item.children) : [item]))

const doorsOf = (name: string): Doors => {
    const route = findRoute(router.options.routes as any[], name)
    const nav = navLeaves(mainNav as any[]).find((item) => item.name === name)
    const hub: any = settingGroups.flatMap((group: any) => group.entries).find((item: any) => item.name === name)
    return {
        route: route && { rule: route.meta?.rule, webmasterOnly: route.meta?.webmasterOnly, resource: route.meta?.resource },
        nav: nav && { rule: nav.rule, webmasterOnly: nav.webmasterOnly },
        registry: hub && { rule: hub.rule, webmasterOnly: hub.webmasterOnly },
    }
}

const readSpec = (file: string) => (fs.existsSync(contractPath(file)) ? readSource(file) : null)

describe.skipIf(!available)(contractTitle('Permission contract'), () => {
    const screens = contract.contracts.filter((entry) => entry.screen)
    // A resource screen has no page source: PermissionContractResourceTest (ispa-cms) checks its schema instead.
    const pages = screens.filter((entry) => !isResourceScreen(entry.screen))
    const routed = screens.filter((entry) => entry.screen!.route)
    const pageIssues = (entry: Entry) => {
        const screen = entry.screen as PageScreen
        const files = [screen.page, ...(screen.components || [])]
        return checkPage(entry, readAskedKeys(files.map(readSource).join('\n')), catalog)
    }

    it('states the grounds of every exception', () => {
        expect(incompleteExceptions(contract.exceptions)).toEqual([])
    })

    it('C2: names only defined keys', () => {
        expect(catalog.length).toBeGreaterThan(0)
        expect(openIssues(contract.contracts.flatMap((entry) => checkKeys(entry, catalog)), contract.exceptions)).toEqual([])
    })

    it.each(routed.map((entry) => [entry.id, entry] as const))('C5: route, menu and hub open %s with its rule', (_id, entry) => {
        expect(openIssues(checkDoors(entry, doorsOf(entry.screen!.route!)), contract.exceptions)).toEqual([])
    })

    it.each(pages.map((entry) => [entry.id, entry] as const))('C6: the page of %s asks exactly its declared keys', (_id, entry) => {
        expect(openIssues(pageIssues(entry), contract.exceptions)).toEqual([])
    })

    it.each(screens.map((entry) => [entry.id, entry] as const))('C7: every control of %s has a proof', (_id, entry) => {
        const issues = checkProofs(entry, mountedControlsOf(entry.id), readSpec)

        expect(openIssues(issues, contract.exceptions)).toEqual([])
        expect(staleExceptions(issues, contract.exceptions, `C7 ${entry.id}:`)).toEqual([])
    })

    it('has no C5 or C6 exception that excuses nothing', () => {
        const doorIssues = routed.flatMap((entry) => checkDoors(entry, doorsOf(entry.screen!.route!)))

        expect(staleExceptions(doorIssues, contract.exceptions, 'C5')).toEqual([])
        expect(staleExceptions(pages.flatMap(pageIssues), contract.exceptions, 'C6')).toEqual([])
    })
})

// --- Self-tests: each check fails on wrong input ---------------------------------------------------------------------

describe('Permission contract self-tests', () => {
    const catalog = ['post.viewAny', 'post.create', 'post.update', 'post.ads', 'category.viewAny']
    const entry: Entry = {
        id: 'x',
        screen: { route: 'x', page: 'x.vue', nav: true },
        opens_with: 'post.viewAny',
        controls: [{ name: 'create', needs: 'post.create' }],
        reads: ['category.viewAny'],
    }
    const good = { keys: ['category.viewAny', 'post.create'], unreadable: [] }
    const places = (issues: Issue[]) => issues.map((issue) => issue.where)

    it('C2 finds an undefined key, and only its own exception excuses it', () => {
        const issues = checkKeys({ ...entry, controls: [{ name: 'c', needs: { anyOf: ['post.nope', { allOf: ['post.create'] }] } }] }, catalog)

        expect(checkKeys(entry, catalog)).toEqual([])
        expect(places(issues)).toEqual(['C2 x control c: post.nope'])
        expect(openIssues(issues, [{ key: 'post.other' }, { where: 'C2 y' }])).toHaveLength(1)
        expect(openIssues(issues, [{ key: 'post.nope' }])).toEqual([])
    })

    it('C5 accepts equal rules however they are written', () => {
        const both: Entry = { ...entry, opens_with: { allOf: ['post.viewAny', 'post.ads'] } }
        const spec = { t: 'allOf', items: [{ t: 'legacy', r: 'post', a: 'ads' }, { t: 'legacy', r: 'post', a: 'viewAny' }] }

        expect(checkDoors(entry, { route: { rule: 'post.viewAny' }, nav: { rule: ['post.viewAny'] } })).toEqual([])
        expect(checkDoors(both, { route: { rule: spec }, nav: { rule: spec } })).toEqual([])
    })

    it.each([
        ['a route with another key', { route: { rule: 'post.create' }, nav: { rule: 'post.viewAny' } }, ['C5 x route']],
        ['a route without a rule', { route: { rule: '' }, nav: { rule: 'post.viewAny' } }, ['C5 x route']],
        ['a menu entry with one more key', { route: { rule: 'post.viewAny' }, nav: { rule: ['post.viewAny', 'post.create'] } }, ['C5 x nav']],
        ['a missing menu entry', { route: { rule: 'post.viewAny' } }, ['C5 x nav']],
        ['an undeclared hub entry', { route: { rule: 'post.viewAny' }, nav: { rule: 'post.viewAny' }, registry: { rule: 'post.viewAny' } }, ['C5 x registry']],
        ['a Webmaster-only route', { route: { rule: 'post.viewAny', webmasterOnly: true }, nav: { rule: 'post.viewAny' } }, ['C5 x route']],
    ])('C5 finds %s', (_name, doors, expected) => {
        expect(places(checkDoors(entry, doors as Doors))).toEqual(expected)
    })

    it('C5 compares the resource and the rule of a resource screen, and nothing when it has no route', () => {
        const screen: Entry = { ...entry, screen: { route: 'x', resource: 'a/items', nav: true, registry: false } }
        const nav = { rule: 'post.viewAny' }

        expect(checkDoors(screen, { route: { rule: 'post.viewAny', resource: 'a/items' }, nav })).toEqual([])
        expect(places(checkDoors(screen, { route: { rule: 'post.create', resource: 'a/items' }, nav }))).toEqual(['C5 x route'])
        expect(places(checkDoors(screen, { route: { rule: 'post.viewAny', resource: 'a/others' }, nav }))).toEqual(['C5 x resource'])
        expect(places(checkDoors(screen, { route: { rule: 'post.viewAny' }, nav }))).toEqual(['C5 x resource'])
        expect(checkDoors({ ...entry, screen: { resource: 'a/items' } }, {})).toEqual([])
    })

    it('C5 finds an allOf treated as anyOf', () => {
        const both: Entry = { ...entry, opens_with: { allOf: ['post.viewAny', 'post.ads'] } }
        const any = { rule: ['post.viewAny', 'post.ads'] }

        expect(places(checkDoors(both, { route: any, nav: any }))).toEqual(['C5 x route', 'C5 x nav'])
    })

    it.each([
        ['a key no control declares', { ...good, keys: [...good.keys, 'post.update'] }, ['C6 x asks undeclared post.update']],
        ['a declared key the page never asks', { ...good, keys: ['category.viewAny'] }, ['C6 x never asks post.create']],
        ['an undefined key', { ...good, keys: [...good.keys, 'post.nope'] }, ['C6 x asks undefined post.nope', 'C6 x asks undeclared post.nope']],
        ['a call it cannot read', { ...good, unreadable: ['can(group, action)'] }, ['C6 x not readable: can(group, action)']],
    ])('C6 finds %s', (_name, asked, expected) => {
        expect(checkPage(entry, good, catalog)).toEqual([])
        expect(places(checkPage(entry, asked, catalog))).toEqual(expected)
    })

    it('C6 does not count a key of an anyOf opening rule as asked by the route', () => {
        const either: Entry = { ...entry, opens_with: { anyOf: ['post.create', 'post.update'] } }

        expect(places(checkPage(either, { ...good, keys: ['category.viewAny'] }, catalog))).toEqual(['C6 x never asks post.create'])
    })

    it('C7 finds a control without proof, a wrong route proof and a named test that does not exist or does not run', () => {
        const spec = `it('hides it', () => {}); it.each([1])("shows it", () => {})`
        const check = (proof?: Proof, mounted: string[] = [], source: string | null = spec) =>
            places(checkProofs({ ...entry, controls: [{ name: 'create', needs: 'post.create', proof }] }, mounted, () => source))
        const named = { spec: 'a.spec.ts', absent: 'hides it', present: 'shows it' }

        expect(check()).toEqual(['C7 x: controls without proof'])
        expect(check(undefined, ['create'])).toEqual([])
        expect(check(named)).toEqual([])
        expect(check({ ...named, present: 'shows' })).toEqual(['C7 x control create: proof'])
        expect(check({ ...named, absent: '' })).toEqual(['C7 x control create: proof'])
        expect(check(named, [], null)).toEqual(['C7 x control create: proof'])
        expect(check(named, [], spec.replace('it(', 'it.skip('))).toEqual(['C7 x control create: proof'])
        expect(check('route')).toEqual(['C7 x control create: proof'])
        expect(places(checkProofs({ ...entry, controls: [{ name: 'c', needs: 'post.viewAny', proof: 'route' }] }, [], () => null))).toEqual([])
    })

    it('reads every written form of a permission call and reports the others', () => {
        const source = `
            <!-- can('no.comment') --> <a v-if="can('a', 'one') && !rule('a.two')" />
            // rule('no.line')
            /* rule('no.block') */
            const x = rule(['a.three', 'a.four']) || canRecord(['a.five', 'a.six'], row, { owner: isDraft })
            canRecord('a.seven', row, { owner: true }); can('m', 'r', 'act'); can(
                'a',
                'eight'
            )
            can(group, 'one'); rule(spec); can('a', x ? 'one' : 'two'); can('module')
            rule(form.id > 0 ? 'b.update' : 'b.create'); rule(x ? 'b.other' : key)
            form.rule('no.method'); scan('no.word'); const url = 'https://host/path'; rule('a.nine')
        `

        expect(readAskedKeys(source)).toEqual({
            keys: ['a.eight', 'a.five', 'a.four', 'a.nine', 'a.one', 'a.seven', 'a.six', 'a.three', 'a.two', 'b.create', 'b.update', 'm.r.act'],
            unreadable: ['can(group, \'one\')', 'rule(spec)', 'can(\'a\', x ? \'one\' : \'two\')', 'can(\'module\')', 'rule(x ? \'b.other\' : key)'],
        })
    })

    it('finds an incomplete exception and one that excuses nothing', () => {
        const whole = { key: 'a.b', reason: 'r', scope: 's', basis: 'b' }

        expect(incompleteExceptions([whole])).toEqual([])
        expect(incompleteExceptions([{ ...whole, basis: '' }, { ...whole, key: undefined }])).toHaveLength(2)
        expect(staleExceptions([], [{ where: 'C6 x asks undeclared a.b' }, { where: 'C4 y' }], 'C6')).toEqual(['C6 x asks undeclared a.b'])
    })
})
