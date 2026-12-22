<template>
    <div style="max-height: 70vh; overflow-y: auto">
        <template v-if="row.explanation.happened.length">
            <h6 class="fw-bold mb-1">{{ __('message.license_logs_happened') }}</h6>
            <p v-for="sentence in row.explanation.happened" :key="sentence" class="mb-1 text-break">{{ sentence }}</p>
        </template>

        <template v-if="row.explanation.solution">
            <h6 class="fw-bold mb-1" :class="{ 'mt-3': row.explanation.happened.length }">{{ __('message.license_logs_solution') }}</h6>
            <p class="mb-0">{{ row.explanation.solution }}</p>
        </template>

        <RouterLink v-if="row.explanation.fix" :to="row.explanation.fix.to" class="btn btn-sm btn-primary mt-3" @click="emit('close')">{{ row.explanation.fix.label }}</RouterLink>

        <details v-if="sides.length" class="mt-3">
            <summary>{{ __('message.license_logs_all_details') }}</summary>
            <div v-for="side in sides" :key="side.title" class="mt-2">
                <div class="fw-bold">{{ side.title }}</div>
                <table class="table table-sm mb-0">
                    <tbody>
                        <tr v-for="(value, key) in side.values" :key="key">
                            <th scope="row" class="fw-normal text-muted w-25">{{ __(`message.license_logs_field_${key}`) }}</th>
                            <td class="text-break">{{ value }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </details>
    </div>
</template>

<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

const props = defineProps({ row: { type: Object, required: true } })
const emit = defineEmits(['close'])

const sides = computed(() => [
    { title: __('message.license_logs_sent'), values: props.row.details?.sent },
    { title: __('message.license_logs_expected'), values: props.row.details?.expected },
].filter(side => Object.keys(side.values ?? {}).length))
</script>
