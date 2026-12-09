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
