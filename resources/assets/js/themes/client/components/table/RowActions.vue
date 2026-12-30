<template>
    <!-- A table row's actions, start-aligned like every other column: "⋯" first (in every row, at the same
         spot, its dots under the heading's first letter via -ms-3), then the one to do now as a small
         labelled button (Renew, Pay now), which never shifts the "⋯". -->
    <div class="inline-flex items-center gap-2 whitespace-nowrap align-middle" @click.stop>

        <!-- the menu panel: no arrow, 8px corners (the library's popper, styled through its own classes) -->
        <VDropdown v-if="list.length" placement="bottom-end" :distance="4"
                   popper-class="[&_.v-popper\_\_arrow-container]:hidden [&_.v-popper\_\_inner]:rounded-lg!">
            <button type="button" :class="[iconBtn, '-ms-3']" aria-haspopup="menu" v-tooltip="__('message.more_actions')" :aria-label="withName(__('message.more_actions'))">
                <mat-icon icon="fas fa-ellipsis-v" />
            </button>
            <template #popper="{ hide }">
                <div role="menu" class="min-w-[150px] p-2">
                    <template v-for="(item, i) in list" :key="item.label">
                        <!-- the destructive one sits apart, at the bottom -->
                        <hr v-if="item.danger && i > 0" class="my-1.5 border-0 border-t border-solid border-rule-soft">
                        <component :is="item.to ? RouterLink : 'button'" v-bind="item.to ? { to: item.to } : { type: 'button' }" role="menuitem"
                                   :class="[row, item.danger ? 'text-state-bad hover:bg-state-bad-bg' : 'text-ink-2 hover:bg-hover hover:text-ink-1']"
                                   @click="hide(); item.onClick?.()">
                            <mat-icon v-if="item.icon" :icon="item.icon" class="w-4 text-center" />{{ item.label }}
                        </component>
                    </template>
                </div>
            </template>
        </VDropdown>
        <component v-if="primary" :is="primary.to ? RouterLink : 'button'" v-bind="primary.to ? { to: primary.to } : { type: 'button' }"
                   class="client-btn-alt client-btn-sm whitespace-nowrap no-underline" :aria-label="withName(primary.label)" @click="primary.onClick?.()">
            <mat-icon v-if="primary.icon" :icon="primary.icon" />{{ primary.label }}
        </component>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { Dropdown as VDropdown, vTooltip } from 'floating-vue'
import { __ } from '@/plugins/i18n'

// primary: { label, icon?, to? | onClick? }; items: [{ label, icon?, to? | onClick?, danger? }], falsy entries skipped.
// name: what the row is ("Helpdesk #1042"), added to the screen-reader names since every row repeats the same labels.
const props = defineProps({
    primary: { type: Object, default: null },
    items:   { type: Array, default: () => [] },
    name:    { type: String, default: '' },
})

// danger last, so it lands under the divider
const list = computed(() => props.items.filter(Boolean).sort((a, b) => !!a.danger - !!b.danger))
const withName = label => props.name ? `${label} – ${props.name}` : label

// 28px, 4px corners, grey while its menu is open (floating-vue marks the wrapper .v-popper--shown)
const iconBtn = 'inline-flex size-7 cursor-pointer items-center justify-center rounded-[4px] border-0 bg-transparent text-sm text-ink-3 no-underline transition-colors hover:bg-hover hover:text-ink-1 in-[.v-popper--shown]:bg-hover in-[.v-popper--shown]:text-ink-1 focus-visible:outline-2 focus-visible:outline-portal-header'
const row = 'flex w-full cursor-pointer items-center gap-2.5 rounded-[6px] border-0 bg-transparent px-3 py-2 text-start text-[13px] whitespace-nowrap no-underline'
</script>
