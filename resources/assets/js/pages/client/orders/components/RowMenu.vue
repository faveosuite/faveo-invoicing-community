<template>
    <!-- One ⋯ button per row with that row's actions. The menu is placed on the page (fixed),
         so a table that scrolls sideways can't clip it. Keyboard: focus moves into the menu,
         arrows move, Escape/Tab close it and return focus to the button. -->
    <span class="row-menu">
        <button ref="btn" type="button" class="btn btn-light btn-sm row-menu-btn" aria-haspopup="menu"
                :aria-expanded="open" :aria-controls="open ? menuId : undefined" :aria-label="label" @click.stop="toggle">
            <i class="fas fa-ellipsis-h" aria-hidden="true"></i>
        </button>
        <Teleport to="body">
            <ul v-if="open" ref="menu" :id="menuId" role="menu" :aria-label="label" class="dropdown-menu show row-menu-list"
                :style="pos" @click="close" @keydown="onMenuKey">
                <li v-for="item in items" :key="item.label" role="none">
                    <RouterLink v-if="item.to" :to="item.to" role="menuitem" class="dropdown-item"><i :class="item.icon" class="fa-fw me-2" aria-hidden="true"></i>{{ item.label }}</RouterLink>
                    <button v-else type="button" role="menuitem" class="dropdown-item" :class="{ 'text-danger': item.danger }" @click="item.action()">
                        <i :class="item.icon" class="fa-fw me-2" aria-hidden="true"></i>{{ item.label }}
                    </button>
                </li>
            </ul>
        </Teleport>
    </span>
</template>

<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, useId } from 'vue'
import { RouterLink } from 'vue-router'

defineProps({
    items: { type: Array, required: true }, // [{ label, icon, to } | { label, icon, action, danger }]
    label: { type: String, default: '' },
})

const open   = ref(false)
const btn    = ref(null)
const menu   = ref(null)
const pos    = ref({})
const menuId = `row-menu-${useId()}`
const close  = () => (open.value = false)

const menuItems = () => [...(menu.value?.querySelectorAll('[role="menuitem"]') ?? [])]

function onMenuKey(e) {
    const list = menuItems()
    const i = list.indexOf(document.activeElement)
    if (e.key === 'ArrowDown') { e.preventDefault(); list[(i + 1) % list.length]?.focus({ preventScroll: true }) }
    else if (e.key === 'ArrowUp') { e.preventDefault(); list[(i - 1 + list.length) % list.length]?.focus({ preventScroll: true }) }
    else if (e.key === 'Home') { e.preventDefault(); list[0]?.focus({ preventScroll: true }) }
    else if (e.key === 'End') { e.preventDefault(); list.at(-1)?.focus({ preventScroll: true }) }
    else if (e.key === 'Escape' || e.key === 'Tab') {
        // The menu lives at the end of <body>; hand focus back to the row so Tab carries on from there
        e.preventDefault()
        close()
        btn.value?.focus()
    }
}

function toggle() {
    if (open.value) return close()
    const r = btn.value.getBoundingClientRect()
    // Under the button, right edges lined up; above it when there's no room below.
    const below = window.innerHeight - r.bottom > 200
    pos.value = { position: 'fixed', right: `${window.innerWidth - r.right}px`, ...(below ? { top: `${r.bottom + 4}px` } : { bottom: `${window.innerHeight - r.top + 4}px` }) }
    open.value = true
    nextTick(() => menuItems()[0]?.focus({ preventScroll: true }))
}

onMounted(() => {
    document.addEventListener('click', close)
    window.addEventListener('scroll', close, true)
})
onBeforeUnmount(() => {
    document.removeEventListener('click', close)
    window.removeEventListener('scroll', close, true)
})
</script>
