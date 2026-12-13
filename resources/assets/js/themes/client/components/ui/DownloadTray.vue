<template>
    <!-- Bottom-start corner: the end corner is taken by third-party chat widgets -->
    <section v-if="downloadTray.open && downloadTray.items.length" :aria-label="headerTitle"
             class="fixed bottom-0 start-4 z-[1039] w-[calc(100%-2rem)] overflow-hidden rounded-t-lg border border-b-0 border-solid border-rule bg-surface shadow-xl sm:w-96">
        <div class="flex items-center gap-2 border-0 border-b border-solid border-rule-soft px-4 py-2.5">
            <span class="grow truncate text-sm font-semibold text-ink-1" aria-live="polite">{{ headerTitle }}</span>
            <button type="button" class="tray-btn" v-tooltip="downloadTray.collapsed ? __('message.expand') : __('message.minimize')"
                    :aria-label="downloadTray.collapsed ? __('message.expand') : __('message.minimize')"
                    @click="downloadTray.collapsed = !downloadTray.collapsed">
                <mat-icon :icon="downloadTray.collapsed ? 'fa-solid fa-chevron-up' : 'fa-solid fa-chevron-down'" />
            </button>
            <button type="button" class="tray-btn" :aria-label="__('message.close')" v-tooltip="__('message.close')" @click="closeDownloadTray">
                <mat-icon icon="fa-solid fa-xmark" />
            </button>
        </div>

        <template v-if="!downloadTray.collapsed">
            <div v-if="active.length" class="flex items-center justify-between gap-3 bg-brand-soft px-4 py-2 text-xs text-ink-2">
                <span>{{ __('message.download_tray_hint') }}</span>
                <a href="#" class="shrink-0 font-medium text-portal-header no-underline" @click.prevent="cancelAllDownloads">{{ __('message.download_cancel_all') }}</a>
            </div>
            <ul class="m-0 list-none p-0">
                <li v-for="item in downloadTray.items" :key="item.id" class="flex items-center gap-3 border-0 border-t border-solid border-rule-soft px-4 py-3 first:border-t-0">
                    <mat-icon :icon="iconFor(item.name)" class="w-5 shrink-0 text-center text-lg" />
                    <div class="min-w-0 grow">
                        <div class="truncate text-sm font-medium text-ink-1">{{ item.name }}</div>
                        <div v-if="isActiveDownload(item)" class="my-1 h-2 overflow-hidden rounded-full bg-rule-soft" role="progressbar"
                             :aria-label="item.name" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="percent(item) ?? undefined">
                            <div class="h-full rounded-full bg-portal-header transition-[width]"
                                 :class="{ 'w-full animate-pulse': percent(item) === null }"
                                 :style="percent(item) === null ? undefined : { width: percent(item) + '%' }"></div>
                        </div>
                        <div class="truncate text-xs" :class="item.status === 'failed' ? 'text-state-bad-ink' : 'text-ink-3'">{{ meta(item) }}</div>
                    </div>
                    <button v-if="isActiveDownload(item)" type="button" class="tray-btn" :aria-label="__('message.cancel')"
                            v-tooltip="__('message.cancel')" @click="cancelDownload(item)">
                        <mat-icon icon="fa-solid fa-xmark" />
                    </button>
                    <mat-icon v-else-if="item.status === 'started'" icon="fa-solid fa-circle-check" class="text-lg text-state-ok-ink" />
                    <button v-else-if="item.status === 'failed'" type="button" class="client-btn-alt client-btn-sm shrink-0" @click="retryDownload(item)">
                        <mat-icon icon="fa-solid fa-rotate-right" />{{ __('message.retry') }}
                    </button>
                </li>
            </ul>
        </template>
    </section>
</template>

<script setup>
import {
    downloadTray, isActiveDownload, cancelDownload, retryDownload, cancelAllDownloads, closeDownloadTray,
} from '@/core/composables/useDownload'
import { useDownloadTray } from '@/core/composables/useDownloadTray'

const { active, headerTitle, percent, meta } = useDownloadTray()

function iconFor(name) {
    const ext = (name ?? '').split('.').pop().toLowerCase()
    if (['zip', 'tar', 'gz', 'rar'].includes(ext)) return 'fa-solid fa-file-zipper text-state-warn-ink'
    if (ext === 'pdf') return 'fa-solid fa-file-pdf text-state-bad-ink'
    return 'fa-solid fa-file text-portal-header'
}
</script>

<style scoped>
.tray-btn {
    display: inline-flex; flex: none; align-items: center; justify-content: center; width: 1.75rem; height: 1.75rem;
    border: 0; border-radius: .375rem; background: transparent; color: var(--color-ink-3); cursor: pointer;
}
.tray-btn:hover { background: var(--color-hover); color: var(--color-ink-1); }
</style>
