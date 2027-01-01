import fs from 'node:fs'
import path from 'node:path'

/**
 * The permission contract of the admin screens as the specs read it: the files of
 * `ispa-cms/cms/Core/tests/Contract/`, their types and the meaning of a `needs` value.
 */
export type Needs = string | { allOf: Needs[] } | { anyOf: Needs[] }
export type PageScreen = { route: string; page: string; components?: string[]; nav?: boolean; registry?: boolean }
/** A schema-driven screen: no page source of its own. Without a route it is part of another screen. */
export type ResourceScreen = { resource: string; route?: string; nav?: boolean; registry?: boolean }
export type Screen = PageScreen | ResourceScreen
export const isResourceScreen = (screen?: Screen): screen is ResourceScreen => Boolean(screen && 'resource' in screen)
/**
 * Where it is proven that a control is drawn with its key and not without it: a screen spec with the titles of the two
 * tests, or "route" when whoever opened the screen holds the key already (C5). Without a proof the control must be
 * mounted by `permission-contract-controls.spec.ts`.
 */
export type Proof = 'route' | { spec: string; absent: string; present: string }
export type Control = { name: string; needs: Needs; proof?: Proof }
export type Entry = {
    id: string
    screen?: Screen
    opens_with?: Needs
    webmasterOnly?: boolean
    controls?: Control[]
    reads?: string[]
    api?: { method: string; uri: string; needs?: Needs }[]
}
export type Exception = { key?: string; where?: string }
export type Issue = { where: string; detail: string; key?: string }

export const isAll = (needs: Needs): needs is { allOf: Needs[] } => typeof needs === 'object' && Array.isArray((needs as any).allOf)
export const isAny = (needs: Needs): needs is { anyOf: Needs[] } => typeof needs === 'object' && Array.isArray((needs as any).anyOf)

/** Every key named by a `needs` value. */
export const keysOf = (needs: Needs): string[] => {
    if (typeof needs === 'string') return [needs]
    if (isAll(needs)) return needs.allOf.flatMap(keysOf)
    if (isAny(needs)) return needs.anyOf.flatMap(keysOf)
    throw new Error(`Not a permission rule: ${JSON.stringify(needs)}`)
}

export const satisfied = (needs: Needs, keys: string[]): boolean => {
    if (typeof needs === 'string') return keys.includes(needs)
    return isAll(needs) ? needs.allOf.every((item) => satisfied(item, keys)) : (needs as { anyOf: Needs[] }).anyOf.some((item) => satisfied(item, keys))
}

/** The smallest sets of keys that satisfy a `needs` value. */
export const minimalSets = (needs: Needs): string[][] => {
    if (typeof needs === 'string') return [[needs]]
    if (isAny(needs)) return needs.anyOf.flatMap(minimalSets)
    return needs.allOf.map(minimalSets).reduce((sets, options) => sets.flatMap((set) => options.map((option) => [...new Set([...set, ...option])])), [[]] as string[][])
}

/** The disagreements no exception excuses, as readable lines. */
export const openIssues = (issues: Issue[], exceptions: Exception[]): string[] =>
    issues
        .filter((issue) => !exceptions.some((item) => (item.where && item.where === issue.where) || (item.key && item.key === issue.key)))
        .map((issue) => `${issue.where}: ${issue.detail}`)

/** The exceptions of one check that excuse nothing any more. */
export const staleExceptions = (issues: Issue[], exceptions: Exception[], check: string): string[] =>
    exceptions.flatMap((item) => (item.where?.startsWith(`${check} `) && !issues.some((issue) => issue.where === item.where) ? [item.where] : []))

export const adminRoot = path.resolve(__dirname, '../../..')
export const cmsRoot = path.resolve(adminRoot, '../ispa-cms')
export const contractDir = path.join(cmsRoot, 'cms/Core/tests/Contract')
export const available = fs.existsSync(contractDir)

const readJson = (name: string) => JSON.parse(fs.readFileSync(path.join(contractDir, name), 'utf8'))
export const contract: { contracts: Entry[]; exceptions: Exception[] } = available
    ? readJson('permission-contract.json')
    : { contracts: [], exceptions: [] }
export const catalog: string[] = available ? readJson('permission-catalog.json') : []

/** A path of the contract: `base-admin/...` belongs to the admin shell, any other to ispa-cms. */
export const contractPath = (file: string) =>
    file.startsWith('base-admin/') ? path.join(adminRoot, file.slice('base-admin/'.length)) : path.join(cmsRoot, file)
export const readSource = (file: string) => fs.readFileSync(contractPath(file), 'utf8')

export const contractTitle = (name: string) =>
    name + (available ? '' : ` (skipped: ${contractDir} does not exist, check out ispa-cms next to base-admin)`)
