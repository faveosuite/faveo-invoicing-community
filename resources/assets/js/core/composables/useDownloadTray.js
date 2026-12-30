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

    function meta(item) {
        switch (item.status) {
            case 'preparing':   return __('message.download_meta_preparing', { time: elapsed(item) })
            case 'started':     return __('message.download_meta_ready')
            case 'failed':      return item.error
            default:            return __('message.download_meta_cancelled')
        }
    }

    return { active, headerTitle, meta }
}
