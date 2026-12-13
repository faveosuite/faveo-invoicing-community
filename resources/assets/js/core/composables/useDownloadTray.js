import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { downloadTray, isActiveDownload } from '@/core/composables/useDownload'
import { __ } from '@/plugins/i18n'

// The download tray's state and wording, shared by the admin and client trays (each draws its own markup).
export function useDownloadTray() {
    const active  = computed(() => downloadTray.items.filter(isActiveDownload))
    const started = computed(() => downloadTray.items.filter(i => i.status === 'started'))
    const failed  = computed(() => downloadTray.items.filter(i => i.status === 'failed'))

    // One/other keys: __() has no plural rules, and "1 downloads" reads badly.
    const plural = (key, count) => __(`message.${key}_${count === 1 ? 'one' : 'other'}`, { count })

    const headerTitle = computed(() => {
        if (active.value.length) return plural('download_tray_preparing', active.value.length)
        if (failed.value.length) return __('message.download_tray_ready_failed', { ready: started.value.length, failed: failed.value.length })
        if (started.value.length) return plural('download_tray_ready', started.value.length)
        return __('message.download_tray_cancelled')
    })

    // Ticks once a second only while something is preparing, for its running timer.
    const now = ref(Date.now())
    let timer = null
    watch(() => downloadTray.items.some(i => i.status === 'preparing'), (preparing) => {
        clearInterval(timer)
        if (preparing) timer = setInterval(() => { now.value = Date.now() }, 1000)
    }, { immediate: true })
    onBeforeUnmount(() => clearInterval(timer))

    function elapsed(item) {
        const secs = Math.max(0, Math.floor((now.value - item.startedAt) / 1000))
        return `${Math.floor(secs / 60)}:${String(secs % 60).padStart(2, '0')}`
    }

    // Null when the server didn't send a size — the bar then just moves, no made-up %.
    function percent(item) {
        if (item.status !== 'downloading' || !item.total) return null
        return Math.min(100, Math.round(item.loaded / item.total * 100))
    }

    // KB under 1 MB (a PDF would read "0 of 0 MB"), one decimal under 10 MB.
    function size(bytes) {
        if (bytes < 1048576) return `${Math.max(1, Math.round(bytes / 1024))} KB`
        const mb = bytes / 1048576
        return `${mb < 10 ? mb.toFixed(1) : Math.round(mb)} MB`
    }

    function meta(item) {
        switch (item.status) {
            case 'preparing':   return __('message.download_meta_preparing', { time: elapsed(item) })
            case 'downloading': return percent(item) === null
                ? __('message.download_meta_downloading_unknown')
                : __('message.download_meta_progress', { percent: percent(item), loaded: size(item.loaded), total: size(item.total) })
            case 'started':     return __('message.download_meta_ready')
            case 'failed':      return item.error
            default:            return __('message.download_meta_cancelled')
        }
    }

    return { active, headerTitle, percent, meta }
}
