// Installs the client theme components in the client app under the names they use among
// themselves (<modal>, <data-table>, <text-field>, …), plus the template helpers and the
// store they expect. App-specific wiring lives in store.js and helpers/common.js.
import axios from 'axios'
import { Form, Field, ErrorMessage } from 'vee-validate'
import { store } from './store.js'
import { lang, boolean } from './helpers/common.js'

import Alert from './components/ui/Alert.vue'
import Modal from './components/ui/Modal.vue'
import CustomLoader from './components/ui/PageLoader.vue'
import ReuseLoader from './components/ui/Spinner.vue'
import ToolTip from './components/ui/Tooltip.vue'
import SimplePagination from './components/ui/SimplePagination.vue'
import ImageElement from './components/ui/ImageElement.vue'
import TextField from './components/form/TextField.vue'
import Checkbox from './components/form/Checkbox.vue'
import StaticSelect from './components/form/StaticSelect.vue'
import { defineAsyncComponent, h } from 'vue'

const Pagination = defineAsyncComponent(() => import('v-pagination-3'))
const DataTable = defineAsyncComponent(() => import('./components/table/DataTable.vue'))
const DynamicSelect = defineAsyncComponent(() => import('./components/form/DynamicSelect.vue'))
const DateTimePicker = defineAsyncComponent(() => import('./components/form/DateTimePicker.vue'))
const PhoneWithCountryCode = defineAsyncComponent(() => import('./components/form/PhoneField.vue'))
const ClientField = defineAsyncComponent(() => import('./components/form/ClientField.vue'))
const ClientCheckbox = defineAsyncComponent(() => import('./components/form/ClientCheckbox.vue'))
const Honeypot = defineAsyncComponent(() => import('@/components/Reusable/Honeypot.vue'))

export default {
    install(app) {
        // DataTable installs v-tables-3 itself through the global app
        globalThis.app = app

        // DataTable and DynamicSelect call the global axios: give it the same base URL,
        // headers and session cookie as billing's http instance (plugins/axios.js).
        axios.defaults.baseURL = document.getElementById('app-client')?.dataset?.baseUrl ?? ''
        axios.defaults.withCredentials = true
        axios.defaults.headers.common.Accept = 'application/json'
        axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest'
        globalThis.axios = axios

        Object.assign(app.config.globalProperties, {
            $store: store,
            h,
            lang,
            trans: lang,
            boolean,
            isRtlLayout: document.documentElement.dir === 'rtl',
            basePath: () => globalThis.axios?.defaults?.baseURL ?? '',
            getSubString: (str, len) => (str && str.length > len ? str.substring(0, len) + '...' : str),
            decodeHtml(html) {
                if (!html) return null
                const txt = document.createElement('textarea')
                txt.innerHTML = html
                return txt.value
            },
        })

        app.component('ValidationObserver', Form)
        app.component('ValidationProvider', Field)
        app.component('ErrorMessage', ErrorMessage)

        app.component('alert', Alert)
        app.component('modal', Modal)
        app.component('custom-loader', CustomLoader)
        app.component('reuse-loader', ReuseLoader)
        app.component('loader', ReuseLoader)
        app.component('tool-tip', ToolTip)
        app.component('simple-pagination', SimplePagination)
        app.component('image-element', ImageElement)
        app.component('data-table', DataTable)
        app.component('uib-pagination', Pagination)
        app.component('text-field', TextField)
        app.component('checkbox-field', Checkbox)
        app.component('static-select', StaticSelect)
        app.component('dynamic-select', DynamicSelect)
        app.component('date-time-picker', DateTimePicker)
        app.component('phone-with-country-code', PhoneWithCountryCode)
        app.component('ClientField', ClientField)
        app.component('ClientCheckbox', ClientCheckbox)
        app.component('Honeypot', Honeypot)
    },
}
