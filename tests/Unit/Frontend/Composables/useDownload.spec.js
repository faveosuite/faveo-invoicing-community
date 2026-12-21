jest.mock('@/plugins/i18n', () => ({
    __: (key) => key,
}))

import {
    useDownload, downloadTray, cancelDownload, retryDownload, cancelAllDownloads, closeDownloadTray,
} from '@/core/composables/useDownload.js'

// The hidden frame the download opens in (not attached for real, so jsdom loads nothing).
let frames
const frame = () => frames[frames.length - 1]
const dlId = () => new URL(frame().src).searchParams.get('dl')

// What the server does when the file starts arriving (DownloadStartedCookie).
const fileStarts = (name = 'helpdesk-v1.zip') => {
    document.cookie = `download_${dlId()}=${encodeURIComponent(name)}; path=/`
    jest.advanceTimersByTime(300)
}

// A page loading in the frame instead of the file: the server's JSON error, or another page.
const pageLoads = ({ text = '', path = new URL(frame().src).pathname, crossOrigin = false } = {}) => {
    const f = frame()
    Object.defineProperty(f, 'contentDocument', {
        get: () => { if (crossOrigin) throw new Error('blocked'); return { body: { textContent: text } } },
    })
    Object.defineProperty(f, 'contentWindow', { get: () => (crossOrigin ? null : { location: { pathname: path } }) })
    f.dispatchEvent(new Event('load'))
}

describe('useDownload', () => {
    beforeEach(() => {
        jest.useFakeTimers()
        Object.assign(downloadTray, { items: [], open: false, collapsed: false })
        frames = []
        jest.spyOn(document.body, 'appendChild').mockImplementation(el => { frames.push(el); return el })
        delete window.location
        window.location = { href: 'http://localhost/orders', assign: jest.fn() }
    })

    afterEach(() => {
        jest.useRealTimers()
        jest.restoreAllMocks()
    })

    it('opens the link in a hidden frame and marks it started when the file arrives', async () => {
        const done = useDownload().downloadFile('/pdf?invoiceid=7', 'Invoice #7')

        const asked = new URL(frame().src)
        expect(frame().tagName).toBe('IFRAME')
        expect(frame().hidden).toBe(true)
        expect(asked.pathname).toBe('/pdf')
        expect(asked.searchParams.get('invoiceid')).toBe('7') // existing query kept
        expect(asked.searchParams.get('dl')).toMatch(/^[A-Za-z0-9]{8,40}$/)
        expect(downloadTray.open).toBe(true)
        expect(downloadTray.items[0]).toMatchObject({ name: 'Invoice #7', status: 'preparing' })

        fileStarts('invoice-7.pdf')
        await done

        expect(downloadTray.items[0]).toMatchObject({ name: 'invoice-7.pdf', status: 'started' })
        expect(document.cookie).not.toContain(`download_${dlId()}`) // read once, then removed
    })

    it('stays preparing until the file starts arriving', () => {
        useDownload().downloadFile('/download/1/v1.0.0', 'Helpdesk v1.0.0')

        jest.advanceTimersByTime(60000)

        expect(downloadTray.items[0].status).toBe('preparing')
    })

    it('keeps the caller name when the server sends none', async () => {
        const done = useDownload().downloadFile('/download/1', 'Helpdesk v1')
        fileStarts('')
        await done

        expect(downloadTray.items[0]).toMatchObject({ name: 'Helpdesk v1', status: 'started' })
    })

    it('shows the server message on a failed row', async () => {
        const done = useDownload().downloadFile('/download/1')
        pageLoads({ text: JSON.stringify({ success: false, message: 'Renew to download' }) })
        await done

        expect(downloadTray.items[0]).toMatchObject({ status: 'failed', error: 'Renew to download' })
        expect(window.location.assign).not.toHaveBeenCalled()
    })

    it('opens the page itself when sent elsewhere, e.g. login after the session expired', async () => {
        const done = useDownload().downloadFile('/download/1/v1.0.0')
        pageLoads({ text: '<html>Sign in</html>', path: '/login' })
        await done

        expect(window.location.assign).toHaveBeenCalledWith('/download/1/v1.0.0')
    })

    it('fails with the generic message on a page it cannot read', async () => {
        const done = useDownload().downloadFile('/download/1')
        pageLoads({ crossOrigin: true })
        await done

        expect(downloadTray.items[0]).toMatchObject({ status: 'failed', error: 'message.download_meta_failed' })
    })

    it('gives up after five minutes with no file', async () => {
        const done = useDownload().downloadFile('/download/1')
        jest.advanceTimersByTime(5 * 60 * 1000 + 300)
        await done

        expect(downloadTray.items[0]).toMatchObject({ status: 'failed', error: 'message.download_meta_failed' })
    })

    it('cancel removes the frame and the row stays cancelled', async () => {
        const done = useDownload().downloadFile('/download/1')
        const opened = frame()
        const remove = jest.spyOn(opened, 'remove')

        cancelDownload(downloadTray.items[0])
        jest.advanceTimersByTime(300)
        await done
        pageLoads({ text: '{"message":"late"}' }) // anything after cancel is ignored

        expect(remove).toHaveBeenCalled()
        expect(downloadTray.items[0].status).toBe('cancelled')
    })

    it('retry runs a failed row again in a new frame', async () => {
        const done = useDownload().downloadFile('/download/1')
        pageLoads({ text: '{"message":"Try later"}' })
        await done

        const again = retryDownload(downloadTray.items[0])
        expect(frames).toHaveLength(2)
        expect(downloadTray.items[0]).toMatchObject({ status: 'preparing', error: '' })
        fileStarts()
        await again

        expect(downloadTray.items[0].status).toBe('started')
    })

    it('cancel all stops only running rows; close drops finished rows', () => {
        downloadTray.items = [
            { id: 1, status: 'preparing' },
            { id: 2, status: 'started' },
        ]
        cancelAllDownloads()
        expect(downloadTray.items.map(i => i.status)).toEqual(['cancelled', 'started'])

        downloadTray.items.push({ id: 3, status: 'preparing' })
        closeDownloadTray()
        expect(downloadTray.open).toBe(false)
        expect(downloadTray.items.map(i => i.id)).toEqual([3])
    })

    it('tracks which URL is downloading for the button spinner', async () => {
        const { downloadFile, downloadingUrl } = useDownload()

        const done = downloadFile('/download/1')
        expect(downloadingUrl.value).toBe('/download/1')
        fileStarts()
        await done

        expect(downloadingUrl.value).toBeNull()
    })
})
