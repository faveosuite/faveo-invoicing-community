// Organisations are staff-only: nothing in the client panel may reference them.
const fs = require('fs')
const path = require('path')

const root = path.resolve(__dirname, '../../../../../../resources/assets/js')

function files(dir) {
    if (!fs.existsSync(dir)) return []
    return fs.readdirSync(dir, { withFileTypes: true }).flatMap(entry => {
        const full = path.join(dir, entry.name)
        if (entry.isDirectory()) return files(full)
        return /\.(vue|js)$/.test(entry.name) ? [full] : []
    })
}

describe('client panel has no organisation references', () => {
    const clientFiles = [
        ...files(path.join(root, 'pages/client')),
        ...files(path.join(root, 'themes/porto')),
        ...fs.readdirSync(path.join(root, 'routes')).filter(n => n.startsWith('client')).flatMap(n => {
            const full = path.join(root, 'routes', n)
            return fs.statSync(full).isDirectory() ? files(full) : [full]
        }),
    ]

    it('finds client files to check', () => {
        expect(clientFiles.length).toBeGreaterThan(10)
    })

    it.each(clientFiles.map(f => [path.relative(root, f), f]))('%s', (_name, file) => {
        // autocomplete="organization" is the HTML autofill hint for a company field.
        const source = fs.readFileSync(file, 'utf8').replace(/autocomplete="organization"/g, '')
        expect(source).not.toMatch(/organi[sz]ation/i)
    })
})

describe('staff-only organisation widgets stay out of shared code', () => {
    // Shared components and composables are used by the client panel too.
    const shared = [...files(path.join(root, 'components')), ...files(path.join(root, 'core')), ...files(path.join(root, 'helpers'))]
    const widgets = ['OrganizationChips', 'ClientOrganizations', 'UserOrganizationsCard', 'GlobalSearch', 'admin-search', '/organizations']

    it.each(shared.map(f => [path.relative(root, f), f]))('%s', (_name, file) => {
        const source = fs.readFileSync(file, 'utf8')
        widgets.forEach(widget => expect(source).not.toContain(widget))
    })

    it('mounts the admin search box only in the admin navbar', () => {
        const users = [...files(path.join(root, 'themes')), ...files(path.join(root, 'pages'))]
            .filter(f => /import GlobalSearch/.test(fs.readFileSync(f, 'utf8')))
            .map(f => path.relative(root, f))
        expect(users).toEqual([path.join('themes', 'adminlte', 'components', 'common', 'Navbar.vue')])
    })
})
