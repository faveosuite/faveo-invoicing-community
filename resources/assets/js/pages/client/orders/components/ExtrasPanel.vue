<template>
    <div>
        <Alert :componentName="COMPONENT" />
        <div v-if="loading" class="row justify-content-center py-3" role="status" aria-busy="true">
            <loader /><span class="visually-hidden">{{ __('message.extras_loading') }}</span>
        </div>
        <p v-else-if="!owned.length && !available.length && !locked.length" class="mb-0">{{ __('message.extra_none') }}</p>

        <template v-else>
            <!-- What the order has: one table row each, actions folded into one menu -->
            <template v-if="owned.length">
                <h2 class="extras-heading">{{ __('message.extras_yours') }}</h2>
                <div class="extras-table-wrap mb-4">
                    <table class="table extras-table mb-0">
                        <thead>
                            <tr>
                                <th scope="col">{{ __('message.extra_col_name') }}</th>
                                <th scope="col">{{ __('message.extra_col_qty') }}</th>
                                <th scope="col">{{ __('message.extra_col_next') }}</th>
                                <th scope="col" class="d-none d-md-table-cell">{{ __('message.extra_col_price') }}</th>
                                <th scope="col"><span class="visually-hidden">{{ __('message.actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="item in owned" :key="item.id">
                                <td>
                                    <span class="fw-semibold text-dark">{{ item.label }}</span>
                                    <!-- Why more can't be bought (not for sale on the plan any more, unlimited…) -->
                                    <div v-if="!item.can_buy && item.reason && item.type !== 'boolean' && item.reason !== locked[0]?.reason" class="small text-muted">{{ item.reason }}</div>
                                </td>
                                <td class="tabular-nums">{{ item.type === 'boolean' ? __('message.yes') : `+${item.quantity}` }}</td>
                                <td><span class="badge extras-status" :class="status(item).cls">{{ status(item).text }}</span></td>
                                <td class="d-none d-md-table-cell text-muted">{{ priceText(item) }}</td>
                                <td class="text-end">
                                    <div class="dropdown extras-menu" @keydown.esc="menuFor = null">
                                        <button type="button" class="btn btn-light btn-sm extras-more" :aria-expanded="menuFor === item.id"
                                                :aria-label="`${__('message.actions')}: ${item.label}`" @click.stop="menuFor = menuFor === item.id ? null : item.id">
                                            <i class="fas fa-ellipsis-h" aria-hidden="true"></i>
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end" :class="{ show: menuFor === item.id }" @click="menuFor = null">
                                            <li v-if="item.can_buy">
                                                <button type="button" class="dropdown-item" @click="emit('buy', item)">
                                                    <i class="fas fa-cart-plus me-2" aria-hidden="true"></i>{{ __('message.extra_buy_more') }}
                                                </button>
                                            </li>
                                            <li>
                                                <button type="button" class="dropdown-item" @click="openRenewal(item)">
                                                    <i class="fas fa-sliders me-2" aria-hidden="true"></i>{{ __('message.extra_renewal') }}
                                                </button>
                                            </li>
                                        </ul>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </template>

            <!-- What can still be added: a few cards, the rest behind Show all; a filter once the list is long -->
            <template v-if="available.length">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                    <h2 class="extras-heading mb-0">{{ __('message.extras_available') }}</h2>
                    <input v-if="available.length > SHOWN" v-model="search" type="search" class="form-control form-control-sm extras-search" name="extra_search"
                           :placeholder="__('message.extra_search')" :aria-label="__('message.extra_search')" autocomplete="off" spellcheck="false" />
                </div>
                <div class="row g-3">
                    <div v-for="item in availableShown" :key="item.id" class="col-sm-6 col-xl-4">
                        <div class="extras-offer h-100">
                            <div class="extras-offer-icon" aria-hidden="true"><i :class="item.type === 'number' ? 'fas fa-layer-group' : 'fas fa-puzzle-piece'"></i></div>
                            <div class="fw-semibold text-dark">{{ item.label }}</div>
                            <div class="small text-muted mb-3">{{ priceText(item) }}</div>
                            <button type="button" class="btn btn-primary btn-sm mt-auto" @click="emit('buy', item)">
                                <i class="fas fa-plus me-1" aria-hidden="true"></i>{{ __('message.extra_add') }}<span class="visually-hidden">: {{ item.label }}</span>
                            </button>
                        </div>
                    </div>
                </div>
                <p v-if="search && !availableFiltered.length" class="text-center text-muted mb-0 mt-3">{{ __('message.entitlement_no_match') }}</p>
                <div v-if="availableFiltered.length > SHOWN && !search" class="text-center mt-3">
                    <button type="button" class="btn btn-link p-0" :aria-expanded="showAll" @click="showAll = !showAll">
                        {{ showAll ? __('message.show_less') : __('message.show_all_count', { count: availableFiltered.length }) }}
                    </button>
                </div>
            </template>

            <!-- Not buyable right now (e.g. the order must be renewed first): shown greyed, with the reason, so they still know -->
            <template v-if="!available.length && locked.length">
                <h2 class="extras-heading">{{ __('message.extras_available') }}</h2>
                <p class="text-2 mb-3">{{ locked[0].reason }}</p>
                <div class="row g-3">
                    <div v-for="item in locked" :key="item.id" class="col-sm-6 col-xl-4">
                        <div class="extras-offer is-locked h-100">
                            <div class="extras-offer-icon" aria-hidden="true"><i class="fas fa-lock"></i></div>
                            <div class="fw-semibold text-dark">{{ item.label }}</div>
                            <div class="small text-muted">{{ priceText(item) }}</div>
                        </div>
                    </div>
                </div>
            </template>
        </template>

        <!-- Change how many renew -->
        <AppModal :showModal="!!changing" :onClose="() => (changing = null)" :showCloseBtn="false">
            <template #title><h2 class="modal-title h5 fw-bold mb-0">{{ changing?.label }}</h2></template>
            <template #fields>
                <Alert :componentName="MODAL" />
                <template v-if="changing">
                    <DynamicSelect v-if="changing.type === 'boolean'" name="renew" :label="__('message.extra_next_period')" :elements="KEEP_OPTIONS"
                                   :value="KEEP_OPTIONS.find(o => o.id === String(renewQty)) ?? null" :clearable="false" :searchable="false"
                                   :onChange="o => (renewQty = Number(o?.id ?? 1))" />
                    <TextField v-else name="renew" type="number" inputmode="numeric" autocomplete="off" :label="__('message.extra_next_period_units', { max: changing.quantity })"
                               :value="String(renewQty)" :error="renewError" :onChange="v => (renewQty = Number(v))" />
                    <p class="small mb-0">{{ __('message.extra_renewal_help') }}</p>
                </template>
            </template>
            <template #controls>
                <action-button action="cancel" @click="changing = null" />
                <action-button action="save" :label="__('message.extra_save_renewal')" :loading="submitting" @click="saveRenewal" />
            </template>
        </AppModal>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import { __ } from '@/plugins/i18n'
import http from '@/plugins/axios'
import { successHandler, errorHandler } from '@/helpers/responseHandler.js'
import { extraPrice } from './extraPrice.js'
import Alert from '@/components/Reusable/Alert.vue'
import TextField from '@/components/Reusable/FormField/TextField.vue'
import DynamicSelect from '@/components/Reusable/FormField/DynamicSelect.vue'

const KEEP_OPTIONS = [{ id: '1', name: __('message.extra_keep') }, { id: '0', name: __('message.extra_cancel') }]
// Add-on cards shown before "Show all"; the filter appears past this many.
const SHOWN = 6

// The order page loads the list (it also feeds the overview); buying opens its popup.
const props = defineProps({
    orderId: { type: [String, Number], required: true },
    extras: { type: Array, default: () => [] },
    loading: { type: Boolean, default: false },
})
const emit = defineEmits(['buy', 'reload'])

const COMPONENT = 'order-extras'
const MODAL     = 'order-extras-modal'

const submitting = ref(false)
const changing   = ref(null)
const renewQty   = ref(0)
const renewError = ref('')
const search     = ref('')
const showAll    = ref(false)
// The row whose ⋯ menu is open; a click anywhere else closes it.
const menuFor    = ref(null)
const closeMenu  = () => (menuFor.value = null)
onMounted(() => document.addEventListener('click', closeMenu))
onBeforeUnmount(() => document.removeEventListener('click', closeMenu))

const priceText = item => extraPrice(item)

// Owned extras first, then what can still be bought; ones neither owned nor for sale are left out.
const owned     = computed(() => props.extras.filter(e => e.quantity > 0))
const available = computed(() => props.extras.filter(e => !e.quantity && e.can_buy))
// Blocked only for now (renew first…): shown greyed; ones that can never be bought stay hidden.
const locked    = computed(() => props.extras.filter(e => !e.quantity && e.can_buy_later))
const availableFiltered = computed(() => {
    const q = search.value.trim().toLowerCase()
    return q ? available.value.filter(e => e.label.toLowerCase().includes(q)) : available.value
})
const availableShown = computed(() => (search.value || showAll.value ? availableFiltered.value : availableFiltered.value.slice(0, SHOWN)))

// What happens to an owned extra at the next renewal.
function status(item) {
    if (!item.renew_quantity) return { text: __('message.extra_ends_at_renewal'), cls: 'bg-light text-muted border' }
    if (item.renew_quantity < item.quantity) return { text: __('message.extra_partly_renews', { renews: item.renew_quantity, count: item.quantity }), cls: 'bg-warning-subtle text-dark' }
    return { text: __('message.extra_renews'), cls: 'bg-success-subtle text-success' }
}

function openRenewal(item) {
    changing.value = item
    renewQty.value = item.renew_quantity
    renewError.value = ''
}

async function saveRenewal() {
    // 0 cancels it; never more than the order has
    const max = changing.value.quantity
    renewError.value = Number.isInteger(renewQty.value) && renewQty.value >= 0 && renewQty.value <= max ? '' : __('message.extra_reduce_range', { min: 0, max })
    if (renewError.value) return
    submitting.value = true
    try {
        const res = await http.post(`/my-order/${props.orderId}/extras/${changing.value.id}/renewal`, { quantity: renewQty.value })
        successHandler(res, COMPONENT)
        changing.value = null
        emit('reload')
    } catch (e) {
        errorHandler(e, MODAL)
    } finally {
        submitting.value = false
    }
}
</script>
