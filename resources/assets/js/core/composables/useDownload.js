import { ref, reactive } from 'vue'
import { __ } from '@/plugins/i18n'

// Shared state for the download tray (DownloadTray.vue), Google-Drive style. Module-level so a
// download started on any page shows in the one tray. Each item moves through:
//   preparing – waiting for the server to start sending the file
//   started   – the browser is downloading it ("see your browser downloads")
//   failed    – server refused or the request broke; message shown, can retry
//   cancelled – the customer cancelled it
export const downloadTray = reactive({
    items:     [],
    open:      false,
    collapsed: false,
})

export const isActiveDownload = (item) => item.status === 'preparing'

// Longest the tray waits for a file to start arriving before calling it failed.
const START_TIMEOUT = 5 * 60 * 1000
const POLL = 300

let nextId = 0

// download_<id> is set by the file's response (DownloadStartedCookie): the file has started
// arriving. Its value is the file's name. Read once, then removed; null until it is set.
function startedCookie(id) {
    const prefix = `download_${id}=`
    const cookie = document.cookie.split('; ').find(c => c.startsWith(prefix))
    if (cookie === undefined) return null
    document.cookie = `download_${id}=; Max-Age=0; path=/`
    try { return decodeURIComponent(cookie.slice(prefix.length)) } catch { return '' }
}

// The file is downloaded by the browser itself (its own download bar, straight to disk): the
// link opens in a hidden frame. A file never loads a page in that frame, so a page loading
// there is an answer instead of the file: the server's JSON error, or the login page.
function run(item) {
    item.frame?.remove()
    clearInterval(item.timer)
    Object.assign(item, { status: 'preparing', startedAt: Date.now(), error: '' })

    const id  = `${Date.now().toString(36)}${crypto.getRandomValues(new Uint32Array(1))[0].toString(36)}`
    const url = new URL(item.url, globalThis.location.href)
    url.searchParams.set('dl', id)

    const frame = document.createElement('iframe')
    frame.hidden = true
    item.frame = frame

    return new Promise((resolve) => {
        const settle = (patch) => {
            clearInterval(item.timer)
            Object.assign(item, patch)
            resolve()
        }

        let name = null
        item.timer = setInterval(() => {
            if (item.status !== 'preparing') {
                settle({}) // cancelled
            } else if ((name = startedCookie(id)) !== null) {
                settle(name ? { status: 'started', name } : { status: 'started' })
                setTimeout(() => frame.remove(), 60000) // the browser owns the download by now
            } else if (Date.now() - item.startedAt > START_TIMEOUT) {
                frame.remove()
                settle({ status: 'failed', error: __('message.download_meta_failed') })
            }
        }, POLL)

        frame.addEventListener('load', () => {
            if (item.frame !== frame || item.status === 'cancelled') return

            let text = null
            let path = null
            try {
                text = frame.contentDocument?.body?.textContent ?? null
                path = frame.contentWindow?.location?.pathname ?? null
            } catch { /* another site's page */ }

            let json = null
            try { json = JSON.parse(text ?? '') } catch { /* not JSON */ }
            frame.remove()

            if (typeof json?.message === 'string' && json.message !== '') {
                settle({ status: 'failed', error: json.message })
            } else if (json === null && path !== null && path !== url.pathname) {
                // Sent to another page of this app, e.g. login after the session expired: open it.
                globalThis.location.assign(item.url)
                settle({ status: 'started' })
            } else {
                settle({ status: 'failed', error: __('message.download_meta_failed') })
            }
        })

        frame.src = url.href
        document.body.appendChild(frame)
    })
}

export function cancelDownload(item) {
    item.status = 'cancelled'
    item.frame?.remove()
}

export function retryDownload(item) {
    return run(item)
}

export function cancelAllDownloads() {
    downloadTray.items.filter(isActiveDownload).forEach(cancelDownload)
}

// Hides the tray and drops finished rows; downloads still running keep going and
// reopen the tray when the next one starts.
export function closeDownloadTray() {
    downloadTray.open  = false
    downloadTray.items = downloadTray.items.filter(isActiveDownload)
}

export function useDownload() {
    // Holds the URL currently downloading (not just a boolean) so a caller
    // rendering one button per row can tell which row's spinner to show.
    const downloadingUrl = ref(null)

    // name: shown until the server's own filename arrives with the response.
    const downloadFile = async (url, name = '') => {
        downloadingUrl.value = url
        downloadTray.items.unshift({ id: ++nextId, url, name: name || __('message.download_default_name') })
        Object.assign(downloadTray, { open: true, collapsed: false })

        try {
            await run(downloadTray.items[0])
        } finally {
            downloadingUrl.value = null
        }
    }

    return { downloadFile, downloadingUrl }
}
