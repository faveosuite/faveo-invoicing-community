<template>
    <div>
        <AppAlert :componentName="COMPONENT" />
        <div class="card card-light">
            <div class="card-header">
                <h4 class="card-title">{{ __('message.email_templates') }}</h4>
            </div>

            <div class="card-body">
                <div v-if="loading" class="row justify-content-center py-3"><loader /></div>
                <p v-else-if="!categories.length" class="text-muted mb-0">{{ __('message.no_data_available') }}</p>
                <template v-else>
                    <ul class="nav nav-tabs mb-4">
                        <li v-for="cat in categories" :key="cat.category" class="nav-item">
                            <a href="#" class="nav-link" :class="{ active: cat.category === activeTab }" :title="__(cat.desc_lang_key)"
                               @click.prevent="activeTab = cat.category">{{ __(cat.lang_key) }}</a>
                        </li>
                    </ul>

                    <table class="table table-hover mb-0">
                        <thead>
                            <tr>
                                <th>{{ __('message.name') }}</th>
                                <th>{{ __('message.description') }}</th>
                                <th class="text-end">{{ __('message.action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in activeCategory?.templates ?? []" :key="row.id">
                                <td>{{ templateName(row) }}</td>
                                <td class="text-muted">{{ __(row.desc_lang_key) }}</td>
                                <td class="text-end">
                                    <RouterLink class="btn btn-light table_btn" :title="__('message.edit')"
                                                :to="`/settings/email/template-sets/${setId}/templates/${row.id}/edit`">
                                        <i class="fas fa-edit"></i>
                                    </RouterLink>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </template>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import http from '@/plugins/axios'
import { errorHandler } from '@/helpers/responseHandler.js'

const COMPONENT = 'email-template-list'
const route = useRoute()
const setId = route.params.setId

const loading = ref(true)
const categories = ref([])
const activeTab = ref(route.query.tab ?? null)

// A plugin's template may have no name string: show its subject instead.
function templateName(row) {
    const key = `message.template_name_${row.template}`
    const name = __(key)
    return name === key ? row.subject : name
}

const activeCategory = computed(() => categories.value.find(c => c.category === activeTab.value))

onMounted(async () => {
    try {
        const res = await http.get('/notify/templates', { params: { set_id: setId } })
        categories.value = res.data.data
        if (!activeCategory.value) activeTab.value = categories.value[0]?.category ?? null
    } catch (e) {
        errorHandler(e, COMPONENT)
    } finally {
        loading.value = false
    }
})
</script>
