import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

/** Ant Design is gone from the admin: a selector or import that still names it silently matches nothing. */
describe('no Ant Design leftovers', () => {
    it('no source file names an antd class or package', () => {
        const root = join(process.cwd(), 'src')
        const hits = (readdirSync(root, { recursive: true }) as string[])
            .filter((file) => /\.(vue|js|ts|css|json)$/.test(file) && !file.includes('__tests__'))
            .filter((file) => /\.ant-[a-z]|\.anticon|ant-design-vue|@ant-design\/icons-vue/.test(readFileSync(join(root, file), 'utf8')))
        expect(hits).toEqual([])
    })
})
