<template>
    <teleport to="body">
        <div class="modal-backdrop fade show"></div>
        <div class="modal d-block" tabindex="-1" role="dialog" aria-modal="true" :aria-label="title" @mousedown.self="emit('close')" @keydown.esc="emit('close')">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">{{ title }}</h5>
                        <button type="button" class="btn-close" :aria-label="__('message.close')" @click="emit('close')" />
                    </div>

                    <div class="modal-body">
                        <div v-if="loading" class="d-flex justify-content-center py-4"><loader /></div>
                        <p v-else-if="failed" class="text-danger mb-0">{{ __('message.something_went_wrong') }}</p>
                        <template v-else>
                            <input
                                v-if="count > 10"
                                v-model="search"
                                type="search"
                                class="form-control form-control-sm mb-3"
                                style="max-width: 280px"
                                :placeholder="__('message.order_feature_search')"
                                :aria-label="__('message.order_feature_search')"
                            />

                            <!-- Limits & dates: the values that matter, at a glance -->
                            <section v-if="facts.length" class="mb-4">
                                <h6 class="text-uppercase text-muted small fw-bold mb-2">{{ __('message.order_features_limits') }}</h6>
                                <div class="row g-2">
                                    <div v-for="f in facts" :key="f.code" class="col-6 col-md-4 col-lg-3">
                                        <div class="border rounded p-2 h-100">
                                            <div class="small text-muted text-truncate" :title="f.label">{{ f.label }}</div>
                                            <div class="fw-bold fs-5 text-truncate" :class="{ 'text-danger': f.ended }" :title="f.value">{{ f.value }}</div>
                                            <div v-if="f.hint" class="small" :class="f.hint.class">{{ f.hint.text }}</div>
                                        </div>
                                    </div>
                                </div>
                            </section>

                            <!-- Included: features switched on, under their category -->
                            <section v-for="group in groups" :key="group.name" class="mb-3">
                                <h6 class="text-uppercase text-muted small fw-bold mb-2">
                                    {{ group.name }} <span class="fw-normal">· {{ group.rows.length }}</span>
                                </h6>
                                <div class="d-flex flex-wrap gap-2">
                                    <span v-for="r in group.rows" :key="r.code" class="badge bg-light text-dark border fw-normal py-2 px-2">
                                        <i class="fas fa-check text-success me-1" aria-hidden="true"></i>{{ r.label }}
                                    </span>
                                </div>
                            </section>

                            <p v-if="!facts.length && !groups.length" class="text-muted mb-0">{{ count ? __('message.no_records_found') : __('message.order_features_none') }}</p>
                        </template>
                    </div>

                    <div class="modal-footer">
                        <RouterLink :to="`/orders/${order.id}`" class="btn btn-light border me-auto" @click="emit('close')">{{ __('message.view_order') }}</RouterLink>
                        <button type="button" class="btn btn-secondary" @click="emit('close')">{{ __('message.close') }}</button>
                    </div>
                </div>
            </div>
        </div>
    </teleport>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { RouterLink } from 'vue-router'
import http from '@/plugins/axios'
import { useDateTime } from '@/core/composables/useDateTime'
import { dateHint } from '../dateHint.js'

const props = defineProps({
    // The list row: { id, number }
    order: { type: Object, required: true },
})
const emit = defineEmits(['close'])
const { formatDate } = useDateTime()

const title = computed(() => __('message.order_features_title', { number: props.order.number }))
const loading = ref(true)
const failed = ref(false)
const search = ref('')
const data = ref({ entitlements: [], dates: [], categories: [] })

const matches = (r) => {
    const q = search.value.trim().toLowerCase()
    return !q || `${r.label} ${r.category ?? ''}`.toLowerCase().includes(q)
}

/** Features with a value (limits, choices, text), then the date features (not the license end: the list's Ends column). */
const facts = computed(() => {
    const valued = data.value.entitlements.flatMap(item => {
        const v = item.value
        if (item.type === 'number' && (v === null || Number(v) > 0)) return [{ code: item.code, label: item.label, value: v === null ? __('message.unlimited') : String(v) }]
        if (['select', 'text'].includes(item.type) && v !== null && v !== '') return [{ code: item.code, label: item.label, value: String(v) }]
        return []
    })
    const dates = data.value.dates.filter(d => d.code !== 'license').map(d => {
        const hint = d.ends_at ? dateHint({ ends_at: d.ends_at.slice(0, 10) }) : null
        return {
            code: `date:${d.code}`,
            label: d.label,
            value: d.ends_at ? formatDate(d.ends_at) : __('message.order_feature_no_end'),
            hint,
            ended: hint?.text === __('message.order_date_ended'),
        }
    })
    return [...valued, ...dates].filter(matches)
})

/** Features switched on, under their category, in the admin's category order. */
const groups = computed(() => {
    const on = data.value.entitlements.filter(item => item.type === 'boolean' && item.value === true).filter(matches)
    const order = [...data.value.categories, __('message.features')]
    const byName = new Map()
    on.forEach(r => {
        const name = r.category || __('message.features')
        if (!byName.has(name)) byName.set(name, [])
        byName.get(name).push(r)
    })
    const rank = name => (order.indexOf(name) + 1) || order.length
    return [...byName].sort(([a], [b]) => rank(a) - rank(b)).map(([name, rows]) => ({ name, rows }))
})

const count = computed(() => data.value.entitlements.filter(i => i.value !== null && i.value !== false && i.value !== '' && i.value !== 0 && i.value !== '0').length
    + data.value.dates.filter(d => d.code !== 'license').length)

onMounted(async () => {
    try {
        const res = await http.get(`/order/${props.order.id}/entitlements`)
        data.value = { entitlements: [], dates: [], categories: [], ...res.data.data }
    } catch {
        failed.value = true
    } finally {
        loading.value = false
    }
})

defineExpose({ facts, groups })
</script>
