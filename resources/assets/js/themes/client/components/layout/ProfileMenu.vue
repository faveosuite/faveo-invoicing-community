<template>
    <!-- Signed-in menu: avatar + first name, menu with who-am-I header -->
    <div ref="wrap" class="relative shrink-0">
        <button type="button" class="profile-trigger" :aria-expanded="open ? 'true' : 'false'"
                :aria-label="__('message.my_account')" @click="open = !open">
            <Avatar :size="32" />
            <span v-if="user?.first_name" class="hidden max-w-[7.5rem] truncate text-[13.5px] font-medium text-ink-2 sm:inline"
                  :title="user.first_name">{{ user.first_name }}</span>
            <mat-icon icon="fa-solid fa-chevron-down" class="text-[14px] text-ink-3" />
        </button>

        <div v-if="open" class="absolute end-0 top-full z-40 mt-2 min-w-56 rounded-lg border border-solid border-rule bg-raised p-1.5 shadow-lg">
            <div class="mb-1.5 flex items-center gap-2.5 border-0 border-b border-solid border-rule-soft px-2 pb-2.5 pt-1">
                <Avatar :size="36" />
                <div class="flex min-w-0 flex-col">
                    <span v-if="fullName" class="truncate text-sm font-semibold text-ink-1" :title="fullName">{{ fullName }}</span>
                    <span v-if="user?.email" class="truncate text-xs text-ink-3" :title="user.email">{{ user.email }}</span>
                </div>
            </div>

            <NavLink v-for="item in accountLinks" :key="item.key" :item="item" class="menu-row">
                <mat-icon :icon="item.icon" class="menu-ico" />{{ item.label }}
            </NavLink>
            <a v-if="authStore.isAdmin" :href="`${baseUrl}/admin/dashboard`" class="menu-row">
                <mat-icon icon="fa-solid fa-user-shield" class="menu-ico" />{{ __('message.admin_dashboard') }}
            </a>

            <hr class="my-1.5 border-0 border-t border-solid border-rule-soft">
            <LogoutForm>
                <button type="submit" class="menu-row logout-row w-full cursor-pointer border-0 bg-transparent text-start">
                    <mat-icon icon="fa-solid fa-right-from-bracket" class="menu-ico" />{{ __('message.logout') }}
                </button>
            </LogoutForm>
        </div>
    </div>
</template>

<script setup>
import { computed, h } from 'vue'
import { useAuthStore } from '@/core/stores/auth'
import { useBaseUrl } from '@/core/composables/useBaseUrl'
import LogoutForm from './LogoutForm.vue'
import { useMenu } from '../../composables/useMenu.js'
import { NavLink, useNavigation } from '../../composables/useNavigation.js'

const authStore = useAuthStore()
const baseUrl = useBaseUrl()
const { open, wrap } = useMenu()

const user = computed(() => authStore.user)
const fullName = computed(() => [user.value?.first_name, user.value?.last_name].filter(Boolean).join(' ') || user.value?.user_name || '')
const { accountLinks } = useNavigation()

// Photo when there is one, else a person glyph on the page grey
const Avatar = (props) => user.value?.profile_pic
    ? h('img', { src: user.value.profile_pic, alt: '', width: props.size, height: props.size, class: 'profile-avatar', style: { width: `${props.size}px`, height: `${props.size}px` } })
    : h('span', { class: 'profile-avatar profile-avatar-empty', style: { width: `${props.size}px`, height: `${props.size}px` }, 'aria-hidden': 'true' }, [h('i', { class: 'fas fa-user' })])
Avatar.props = ['size']
</script>

<style scoped>
.profile-trigger {
    display: flex; align-items: center; gap: .5rem; height: 2.5rem; padding: 0;
    border: 0; background: none; color: var(--color-ink-2); cursor: pointer;
}
.profile-trigger:hover, .profile-trigger:hover span { color: var(--color-portal-header); }
:deep(.profile-avatar) { flex: none; border-radius: 9999px; object-fit: cover; box-shadow: inset 0 0 0 1px var(--color-rule); }
:deep(.profile-avatar-empty) { display: inline-flex; align-items: center; justify-content: center; background: var(--color-page); color: var(--color-ink-3); font-size: 13px; }
.menu-row {
    display: flex; align-items: center; gap: .625rem; padding: .55rem .625rem; border-radius: .375rem;
    font-size: 14px; color: var(--color-ink-2); text-decoration: none; white-space: nowrap;
}
.menu-row:hover, .menu-row[aria-current="page"] { background: var(--color-hover); color: var(--color-portal-header); }
.menu-ico { flex: none; width: 1rem; font-size: 13px; text-align: center; color: var(--color-ink-3); }
.menu-row:hover .menu-ico { color: var(--color-portal-header); }
.logout-row, .logout-row:hover, .logout-row .menu-ico { color: #c0362c; }
</style>
