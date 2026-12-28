<template>
    <div ref="wrap" class="relative shrink-0">
        <button type="button" class="bar-icon-btn relative !text-ink-1" :aria-expanded="open ? 'true' : 'false'"
                :aria-label="cartLabel" v-tooltip="__('message.cart')" @click="open = !open">
            <mat-icon icon="fa-solid fa-cart-shopping" class="text-[18px]" />
            <span v-if="badgeCount > 0" aria-hidden="true"
                  class="absolute -end-0.5 -top-0.5 flex h-[18px] min-w-[18px] items-center justify-center rounded-full bg-portal-header px-1 text-[11px] font-semibold leading-none text-white">
                {{ badgeCount }}
            </span>
        </button>
        <span class="sr-only" aria-live="polite">{{ announcement }}</span>

        <div v-if="open" class="absolute end-0 top-full z-40 mt-2 w-80 max-w-[calc(100vw-1.5rem)] rounded-lg border border-solid border-rule bg-raised p-3 shadow-lg">
            <div v-if="!items.length" class="flex flex-col items-center gap-2 py-6 text-sm text-ink-3">
                <mat-icon icon="fa-solid fa-cart-shopping" class="text-2xl text-ink-4" />
                {{ __('message.no_item_cart') }}
            </div>

            <template v-else>
                <ul class="m-0 flex max-h-72 list-none flex-col gap-1 overflow-y-auto p-0">
                    <li v-for="item in items" :key="item.id" class="flex items-center gap-3 rounded-md p-2 hover:bg-hover">
                        <img v-if="item.image" :src="item.image" alt="" width="40" height="40" class="size-10 shrink-0 rounded object-cover">
                        <div class="min-w-0 grow">
                            <RouterLink to="/cart" class="block truncate text-sm font-medium text-ink-1 no-underline hover:text-portal-header">{{ item.name }}</RouterLink>
                            <span class="text-[13px] text-ink-3">{{ item.currency_symbol }}{{ item.unit_price }}</span>
                        </div>
                        <button type="button" class="bar-icon-btn size-8 shrink-0 text-ink-4 hover:text-state-bad"
                                :aria-label="`${__('message.remove')} ${item.name}`" @click="cartStore.removeItem(item.id)">
                            <mat-icon icon="fa-solid fa-xmark" class="text-[15px]" />
                        </button>
                    </li>
                </ul>
                <div class="mt-2 flex items-center justify-between border-0 border-t border-solid border-rule-soft px-2 pt-3 text-sm">
                    <span class="text-ink-2">{{ __('message.total') }}</span>
                    <strong class="text-ink-1">{{ cartStore.currencySymbol }}{{ cartStore.total }}</strong>
                </div>
                <div class="mt-3 grid grid-cols-2 gap-2">
                    <RouterLink to="/cart" class="client-btn-alt justify-center">{{ __('message.view_cart') }}</RouterLink>
                    <button type="button" class="client-btn justify-center" @click="checkout">{{ __('message.checkout') }}</button>
                </div>
            </template>
        </div>
    </div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useCartStore } from '@/core/stores/cart'
import { useAuthStore } from '@/core/stores/auth'
import { useAlertStore } from '@/core/stores/alert'
import { __ } from '@/plugins/i18n'
import { useMenu } from '../../composables/useMenu.js'

const router = useRouter()
const cartStore = useCartStore()
const authStore = useAuthStore()
const alertStore = useAlertStore()
const { open, wrap } = useMenu()

const pageCount = Number.parseInt(document.getElementById('app-client')?.dataset?.cartCount ?? '0', 10)
const items = computed(() => (Array.isArray(cartStore.items) ? cartStore.items : []))
// Live count once the cart has loaded (0 included); until then the server-rendered one
const badgeCount = computed(() => (cartStore.cart ? cartStore.itemCount : pageCount))
const cartLabel = computed(() => (badgeCount.value === 1
    ? __('message.cart_with_one_item')
    : __('message.cart_with_count', { count: badgeCount.value })))
const announcement = ref('')
watch(badgeCount, () => { announcement.value = cartLabel.value })

function checkout() {
    open.value = false
    if (!authStore.isAuthenticated) {
        // Back to the cart after login (it handles the domain prompt before checkout)
        router.push({ path: '/login', query: { redirect: '/cart' } }).then(() => {
            alertStore.setAlert({ message: __('message.please_login_to_checkout'), type: 'warning', component_name: 'client-page' })
        })
        return
    }
    router.push('/checkout')
}

onMounted(() => cartStore.fetchCart())
</script>
