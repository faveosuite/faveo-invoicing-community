<template>
   <form-field-template v-if="showField" :labelLength="labelLength" :showTooltipOnLabel="showTooltipOnLabel"
      :name="name" :labelFor="String(id)"
      :classname="classname"
      :label="label"
      :hint="hint"
      :required="required"
      :labelStyle="labelStyle"
      :showNewButton="showNewButton"
      :onClickEvent="getFieldName"
			:actionBtn="actionBtn"
			:isInlineForm="isInlineForm"
			:showPreview="showPreview"
			:tipRule="tipRule"
      :marginBottom="marginBottom"
      :hideLabel="hideLabel"
      >

			<ValidationProvider :name="name" :rules="rules" v-model="selectedValue">
				<template v-slot="{ errorMessage, classes }">
					<div class="dynamic-select">
						<v-select
						:name="name"
						:class="['app-dynamic-select', inputClass, classes, errorMessage ? 'field-danger' : '', dropUp ? 'vs--drop-up' : '', lowercaseTags ? 'lowercase-tags' : '']"
						ref="selectBox"
						:options="listElements"
						v-model:modelValue="selectedValue"
						:label="optionLabel"
						:multiple="multiple"
						:placeholder="placeholder"
						:autoscroll="autoscroll"
						:disabled="disabled"
						:clearable="clearable && !disabled"
						:searchable="searchable"
						:transition="transition"
						:closeOnSelect="closeOnSelect"
						:taggable="taggable"
						:pushTags="pushTags"
						:filterable="false"
						:noDrop="noDrop"
						:append-to-body="shouldAppendToBody"
						:inputId="id"
						:dir="isRtlLayout ? 'rtl' : 'ltr'"
						@update:modelValue="onValueChange"
						@search="onSearch"
						@open="onDropdownOpen"
						@close="disconnectObserver"
						@search:blur="clearSearchQuery"
						@option:deselected="onDeselect"
						:select-on-key-codes="[188, 13]"
						:style="inputStyle"
						>
              <template #spinner="{ loader }" >
                <loader v-if="isLoading" class="loader-area" :size="20"></loader>
              </template>
						<template #no-options="{search, searching}">
							<span></span>
              <template v-if="showCreateBtn && search">
                <a href="javascript:;" @click="handleClick(search)" class="mb-0 block text-[13px] font-medium text-[#3da6d7] no-underline hover:underline"><mat-icon icon="fas fa-plus" /> {{lang('create_new_tag')}} : {{ search }} </a>
              </template>

							<template v-else-if="searching">{{ lang('no_results_found_for') }} <em>{{ search }}</em>. </template>

							<template v-else>
								<span v-if="!isLoading && !hasNextPage">
<!-- When we are creating ticket, in the cc field we don't want to show this message when search is disabled from admin panel form builder settings -->
                  <span v-if="(panel === 'client' && !taggable_user) || ((panel === 'agent' || panel === 'admin') && !taggable_agent)"> {{ lang('no_options_found') }}</span>
                </span>
							</template>
						</template>
						<template #option="option">

							<template v-if="optionLabel === 'format'">

								<div class="flex min-w-0 items-center gap-0.5" :style="inputStyle" :title="option['identifier'] + ' ' + option['name']">

									<image-element v-if="option.profile_pic" id="dynamic-select-img" :source-url="option.profile_pic"
                                                         img-height="20" img-width="20" />

									<mat-icon class="shrink-0" :icon="option.icon_class || option.icon" v-if="showIcon || (option.icon_class || option.icon)" :style="{ color: option.icon_color }" />

									<span v-if="optionLabel === 'format'" class="min-w-0 truncate">{{ option[optionLabel] }}</span>
								</div>
							</template>

							<template v-else>

								<div class="flex min-w-0 items-center gap-0.5" :title="isSpecialCase ? (loadLabel(option[optionLabel])) : (option['hover'] ? option['hover'] : option[optionLabel])">

									<image-element v-if="option.profile_pic" id="dynamic-select-img" :source-url="option.profile_pic"
                                                         img-height="20" img-width="20" />
                  <!-- Display icon if available -->
									<mat-icon class="shrink-0" :icon="option.icon_class || option.icon" v-if="showIcon || (option.icon_class || option.icon)" :style="{ color: option.icon_color }" />
                  <!-- Display label with emoji if it is a special case -->
                  <template v-if="isSpecialCase">
                    <span class="min-w-0 truncate">{{ loadLabel(option[optionLabel]) }}</span>
                  </template>
                  <!-- full text to the row edge; CSS ellipsis only on real overflow -->
                  <template v-else>
                    <span class="min-w-0 truncate" :class="{ capitalize: capitalizeLabels }">{{ option[optionLabel] }}</span>
                  </template>
								</div>
							</template>
						</template>

						<template #selected-option="option">

							<template v-if="optionLabel === 'format'">

								<div class="selected flex min-w-0 items-center gap-0.5" :title="option['identifier'] + ' ' + option['name']">
									<!-- For images -->
									<image-element v-if="option.profile_pic" id="dynamic-select-img" :source-url="option.profile_pic"
                                                         img-height="20" img-width="20"/>
									<!-- For Icons -->
									<mat-icon class="shrink-0" :icon="option.icon_class || option.icon" v-if="showIcon || (option.icon_class || option.icon)" :style="{ color: option.icon_color }" />
									<span>{{ option[optionLabel] ? option[optionLabel] : option['name'] }}</span>
								</div>
							</template>

							<template v-else>
                <!-- Container for the selected option -->
								<div class="selected flex min-w-0 items-center gap-0.5" :title="isSpecialCase ? (loadLabel(option[optionLabel]))  : option['hover'] ? option['hover'] : option[optionLabel]">
									<!-- For images -->
									<image-element v-if="option.profile_pic" id="dynamic-select-img" :source-url="option.profile_pic"
                                                         img-height="20" img-width="20"/>
									<!-- For Icons -->
									<mat-icon class="shrink-0" :icon="option.icon_class || option.icon" v-if="showIcon || (option.icon_class || option.icon)" :style="{ color: option.icon_color }" />

                  <!-- Display label with emoji if it is a special case -->
									<span v-if="isSpecialCase" class="min-w-0 truncate">{{ loadLabel(option[optionLabel]) }}</span>

                  <!-- full text to the field edge; CSS ellipsis only on real overflow -->
									<span v-else class="min-w-0 truncate" :class="{ capitalize: capitalizeLabels }">{{ option[optionLabel] ? option[optionLabel] : option['meta_name'] }}</span>
								</div>
							</template>
						</template>

						<!-- opt-in (`clearAll`): vue-select only draws its clear (x) for single selects, so a multi-select
						     gets its own clear-all button beside the chevron, like the tree-select category field -->
						<template v-if="clearAll && multiple" #open-indicator="{ attributes }">
							<button v-if="hasSelection && !disabled" type="button" class="vs__clear me-1 cursor-pointer" :title="lang('clear_all')" :aria-label="lang('clear_all')"
								@mousedown.prevent.stop="clearAllSelected">
								<mat-icon icon="fas fa-xmark text-[8px]" />
							</button>
							<svg v-bind="attributes" width="12" height="8" viewBox="0 0 12 8" aria-hidden="true"><path d="M1 1.5l5 5 5-5" fill="none" stroke="currentColor" stroke-width="1.6" /></svg>
						</template>

						<template #list-footer v-if="hasNextPage">
								<li ref="dynamicSelectLoader"></li>
						</template>
						</v-select>
					</div>
                    <span v-show="errorMessage" class="error-block is-danger mt-1 block text-xs text-[#b91c1c]">{{errorMessage}}</span>
				</template>
			</ValidationProvider>
			<slot name="dsHelpText"></slot>
   </form-field-template>
</template>

<script setup>
import { computed, inject, nextTick, onBeforeMount, onMounted, ref, useId, watch } from "vue";
import vSelect from "vue-select";

import axios from "axios";

import FormFieldTemplate from "./FieldTemplate.vue";

import { errorHandler } from "../../helpers/responseHandler";
import {boolean, renderLabelWithEmoji} from "../../helpers/common";
import { convertMapToSubmitableData } from '../../helpers/formUtils';

import _ from 'lodash-core';
import Loader from "../ui/Spinner.vue";

defineOptions({ name: 'dynamic-select' })

const props = defineProps({
    /**
     * the name of the state in parent class
     * @type {String}
     */
    name: {
        type: [String, Number],
        Required: true
    },

    /**
     * Hint regarding what the field is about (it will be shown as tooltip message)
     * @type {String}
     */
    hint: {
        type: String,
        default: ""
    },

    /**
     * Whether the given field is required or not.
     * If passed yes, an asterik will be displayed after the label
     * @type {Boolean}
     */
    required: {
        type: [Boolean, Number],
        default: false
    },

    /**
     * classname of the form field. It can be used to give this component any bootstrap class or a custom class
     * whose css will be defined in parent class
     * @type {String}
     */
    classname: {
        type: String,
        default: ""
    },

    /**
     * Id of the field
     * @type {String|Number}
     */
    id: {
        type: [String, Number],
        default: () => `dynamic-select-${useId()}`
    },

    /**
     * For showing Field label.
     * If passed display as none, the label will not be displayed
     * @type {Object}
     */
    labelStyle: {
        type: Object,
        default: function () {
            return {};
        }
    },

    /**
     * The function which will be called as soon as value of the field changes
     * It should have two arguments `value` and `name`
     *     `value` will be the updated value of the field
     *     `name` will be thw name of the state in the parent class
     *
     * An example function:
     *   onChange(value, name){
     *     this[name]= selectedValue
     *   }
     *
     * @type {Function}
     */
    onChange: {
        type: Function,
        required: true
    },

    /**
     * When true, the dropdown will automatically scroll to ensure that the option highlighted is fully within the dropdown viewport when navigating with keyboard arrows.
     */
    autoscroll: {
        type: Boolean,
        default: true
    },

    /**
     * Contains the currently selected value.
     * Very similar to a value attribute on an <input>.
     * You can listen for changes using 'change' event using v-on.
     */
    value: {
        type: [Object, String],
        default: null
    },

    /**
     * An array of strings or objects to be used as dropdown choices.
     * If you are using an array of objects, vue-select will look for a label key (ex. [{label: 'Canada', value: 'CA'}]).
     * A custom label key can be set with the label prop.
     */
    elements: {
        type: Array,
        default () {
            return [];
        }
    },

    /**
     * Disable the dropdown.
     */
    disabled: {
        type: Boolean,
        default: false
    },

    /**
     * Can the user clear the selected property?
     */
    clearable: {
        type: Boolean,
        default: true
    },

    /**
     * Enable/disable filtering the options.
     */
    searchable: {
        type: Boolean,
        default: true
    },

    /**
     * Equivalent to the multiple attribute on a <select> input.
     */
    multiple: {
        type: Boolean,
        default: false
    },

    /**
     * Api endpoint which will return the list of elements which are needed to be displayed
     * if api endPoint is null, we use elements to display
     * @type {String}
     */
    apiEndpoint: {
        type: String,
        default: null
    },

    /**
     * API parameters needs to get added in the api calls
     */
    apiParameters: {
        type: [Object, Map],
        default: () => ({})
    },

    /**
     * Equivalent to the placeholder attribute on an <input>.
     */
    placeholder: {
        type: String,
        default: "Search or Select"
    },

    /**
     * Sets a Vue transition property on the .dropdown-menu.
     */
    transition: {
        type: String,
        default: "fade"
    },

    /**
     * Enables/disables clearing the search text when an option is selected.
     */
    clearSearchOnSelect: {
        type: Boolean,
        default: true
    },

    /**
     * Close a dropdown when an option is chosen.
     * Set to false to keep the dropdown open (useful when combined with multi-select, for example)
     */
    closeOnSelect: {
        type: Boolean,
        default: true
    },

    /**
     * Tells vue-select what key to use when generating option labels when each option is an object.
     */
    optionLabel: {
        type: String,
        default: "name"
    },

    /**
     * Form field label text
     */
    label: {
        type: String,
        default: ''
    },

    /**
     * Enable/disable creating options from searchInput.
     */
    taggable: {
        type: Boolean,
        default: false
    },

    /**
     * When true, newly created tags will be added to the options list.
     */
    pushTags: {
        type: Boolean,
        default: false
    },

    /**
     * When true, text typed in a taggable select is converted to lowercase as it is typed (e.g. email
     * recipients), like the email field in TextField.
     */
    lowercaseTags: {
        type: Boolean,
        default: false
    },

    /**
     * Used to truncate a string
     */
    strlength: {
        type: [Number, String],
        default: 40
    },

    /**
     * Disable the dropdown entirely.
     */
    noDrop: {
        type: Boolean,
        default: false
    },

    /**
     * Append the dropdown menu to <body> — required inside scrolling
     * containers that would clip it (e.g. modal bodies).
     */
    appendToBody: {
        type: Boolean,
        default: false
    },

    /**
     * Sets the id of the input element.
     */
    inputId: {
        type: String
    },

    /**
     * The new button is need to show or not.
     * @type {Boolean}
     */
    showNewButton: { type: Boolean, default: false },

    /**
     * for getting field name
     */
    onClickEvent : { type : Function },

    /**
     * This method will return field name to parent component.
     */
    onButtonClick: { type : Function},

    isInlineForm: { type: Boolean, default: false },

    rules: { type: String, default: '' },

    actionBtn: { type: Object, default: () => null },

    showPreview : { type : [String, Object], default : '' },

    //FOR TOOLTIP POSITION
    tipRule : { type : [Number, Boolean], default : false },

    removeVal : { type : Boolean, default : true },

    // KEY FOR MATCHING A DATA IN RESPONSE
    data_key : { type : String, default : 'data' },

    formIsFor : { type : String, default : '' },

    fieldUniqueName : { type : String, default : ''},

    inputStyle : { type : Object, default : () => ({})},

    showIcon : { type : Boolean, default : true },

    labelLength : { type : [Number, String], default : 500 },

    showTooltipOnLabel: { type: Boolean, default: true },

    // \@prop {String} callingFrom - This prop was added to handle emoji icons in the tags (TicketTags.vue) component.
    callingFrom: { type: String, default: '' },

    // class for input
    inputClass: { type: String, default: '' },

    // options stored lowercase in the DB (e.g. status purposes) are shown capitalized; display only, the value is untouched
    capitalizeLabels: { type: Boolean, default: false },

    marginBottom: { type: Boolean, default: true },

    hideLabel: { type: Boolean, default: false },

    // multi-select only: show a clear-all (x) button when something is selected
    clearAll: { type: Boolean, default: false },

    taggable_user: { type: Boolean, default: false },

    taggable_agent: { type: Boolean, default: false },

    panel: { type: String, default: 'agent' },

    showCreateBtn: { type: Boolean, default: false },
})

const emit = defineEmits(['createNewEntry'])

const selectBox = ref(null)
const dynamicSelectLoader = ref(null)

/*
   A container can turn this on for every select inside it without threading a prop
   through the form renderers: the modal that owns a scrolling body provides
   `appendSelectsToBody`, and any DynamicSelect under it picks it up, however deep.
   No provider means `false`, so nothing outside such a container changes.
*/
const appendSelectsToBody = inject('appendSelectsToBody', false)

const listElements = ref([])
let page = 0
let observer = null
const nextPageUrl = ref('')
let searchQuery
const isLoading = ref(false)
const selectedValue = ref(null)
let allParams = ''
const showField = ref(false)
const dropUp = ref(false)

/*
   🔴 vue-select renders its menu inside the field by default, so a scrolling
   ancestor CLIPS it -- the Register modal's body cut the Time Zone list off at the
   fold (user, 2026-09-12). Appending to <body> takes the menu out of that
   container; the explicit prop still wins for a caller that sets it.
*/
const shouldAppendToBody = computed(() => {
    return props.appendToBody || appendSelectsToBody;
})

const hasSelection = computed(() => {
    return Array.isArray(selectedValue.value) && selectedValue.value.length > 0;
})

const hasNextPage = computed(() => {
    return Boolean( nextPageUrl.value !== null && props.apiEndpoint);
})

/**
 * Computed property to check if the current context is a special case.
 * This property returns true if the `callingFrom` is 'ticket-tags' or
 * if the `name` is 'label_ids' or 'orglabel_ids'.
 *
 * @returns {boolean} - True if the context is a special case, otherwise false.
 */

const isSpecialCase = computed(() => {
    return props.callingFrom === 'ticket-tags' || props.name === 'label_ids' || props.name === 'orglabel_ids' || (props.name && typeof props.name !== 'number' && props.name?.includes('label_ids'));
})

// Wrapper for @open event — calculates drop direction first, then runs the existing observer logic
function onDropdownOpen() {
    calculateDropdownPlacement();
    connectObserver();
}

// Checks available space below the select; if < 250px, sets dropUp=true so the menu opens upward via CSS
function calculateDropdownPlacement() {
    const el = selectBox.value?.$el;
    if (!el) return;
    const rect = el.getBoundingClientRect();
    const spaceBelow = window.innerHeight - rect.bottom;
    dropUp.value = spaceBelow < 250;
}

function onDeselect() {
    const searchEl = selectBox.value.searchEl;

    if (searchEl) { searchEl.blur(); }
}

function getFieldName(name) {
    props.onButtonClick(name)
}

function flushAndRestart() {
    disconnectObserver();
    resetProperties();
    observer = new IntersectionObserver(infiniteScroll);
}

/**
 * gets value from the API based on the search string
 * @param  {String} text  text that is typed in the field (for searching purpose)
 * @return {void}
 */
function onSearch(text) {
    if (props.lowercaseTags && text !== text.toLowerCase()) {
        // vue-select emits `search` again with the lowercased text, which continues below
        lowercaseSearch(text);
        return;
    }

    searchQuery = text;
    page = 1;
    search();
}

/**
 * Lowercases the typed text as it is entered, keeping the cursor in place (same as the email
 * field in TextField)
 */
function lowercaseSearch(text) {
    const select = selectBox.value;
    const input = select.searchEl;
    const start = input?.selectionStart;
    const end = input?.selectionEnd;

    select.search = text.toLowerCase();

    nextTick(() => {
        input?.setSelectionRange(start, end);
    });
}

/**
 * Listens the change event from v-select if any
 */
function onValueChange(value) {
    props.onChange(value, props.name);
}

function clearAllSelected() {
    selectedValue.value = [];
    onValueChange([]);
}

const search = _.debounce(function () {
    if (props.apiEndpoint) {
        getListFromServer(true);
    } else {
        // Search elements locally
        filterListElements();
    }
}, 350)

/** Filter list elements */
function filterListElements() {
    listElements.value = props.elements.filter((element) => element[props.optionLabel].toLowerCase().includes(searchQuery.toLowerCase()));
}

function getListFromServer(isRefresh, target) {
    if (!boolean(props.apiEndpoint)) return;

    isLoading.value = true;
    axios.get(props.apiEndpoint, {
        params: getApiParams()
    })
        .then(response => {
            postApiResponseOperations(response.data.data, isRefresh, target);
            nextTick(() => {
                connectObserver(); // Reconnect observer after updating list
            });
        })
        .catch(error => {
            // if request fails, there won't be any next page, so nextPageUrl will be marked as null
            nextPageUrl.value = null
            errorHandler(error);
        })
        .finally(() => {
            isLoading.value = false;
        })
}

/*
 * Ensure that the scroll position remains where it was before the list size changed.
 * It's important to wait for $nextTick here so that the DOM elements have been inserted before setting the scroll position.
 */
async function postApiResponseOperations(responseData, isRefresh, target) {
    try {
        if(props.formIsFor === 'requester' && props.fieldUniqueName == 'organisation_department'){
            if(!Object.hasOwn(allParams, 'organisation[0]')) {
                isLoading.value = false;

                listElements.value = [];

                nextPageUrl.value = null;

                return;
            }
        }

        nextPageUrl.value = responseData.next_page_url;

        if (isRefresh) {
            listElements.value = responseData[props.data_key];
        } else {
            const ul = target?.offsetParent;
            const scrollTop = ul?.scrollTop;
            listElements.value.push(...responseData[props.data_key]);
            await nextTick();
            if(ul) { ul.scrollTop = scrollTop;  }
        }
    } catch {
        // the list keeps what it already shows
    }
}

function getApiParams() {
    let apiParams = boolean(props.apiParameters) ? props.apiParameters : {};

    if (apiParams instanceof Map) {
        apiParams = convertMapToSubmitableData(apiParams);

        for (const key in apiParams) {
            if (key.startsWith('custom_')) {
                delete apiParams[key];
            }
        }

        if(apiParams.description) {
            delete apiParams.description;
        }
    }

    allParams = apiParams;
    let params = JSON.parse(JSON.stringify(apiParams)); // NOSONAR - structuredClone fails on reactive objects
    params['search-query'] = searchQuery;
    params['page'] = page || undefined;
    params['paginate'] = 1;
    return params;
}

/**
 * Clear search query on search:blur event
 * https://github.com/sagalbot/vue-select/issues/287
 */
function clearSearchQuery() {
    selectBox.value.onEscape();
}

/**
 * The observer is set to call infiniteScroll when the <li> is completely visible within the list.
 * Some fancy destructuring is done here to get the first ObservedEntry, and specifically the isIntersecting & target properties.
 * If the <li> is intersecting, we increase the limit
 */
function infiniteScroll([{ isIntersecting, target }]) {
    if (isIntersecting) {
        page += 1;
        getListFromServer(false, target);
    }
}

/**
 * When Vue Select opens, the open event is emitted and connectObserver will be called.
 * We wait for $nextTick() so that the $ref we need will exist, then begin observing it for intersection.
 */
async function connectObserver() {
    if (hasNextPage.value) {
        await nextTick();
        // closed again before the list was drawn: there is no footer to watch
        if (dynamicSelectLoader.value) observer.observe(dynamicSelectLoader.value);
    }
}

function disconnectObserver() {
    if (observer) {
        observer.disconnect();
        isLoading.value = false;
    }
}

/**
 * Reset properties
 * Need to reset properties if `apiEndpoint` OR `apiParameters` changes
 */
function resetProperties() {
    listElements.value = props.elements.length ? listElements.value : [];
    page = 0;
    observer = null;
    nextPageUrl.value = '';
    searchQuery = undefined;
    isLoading.value = false;
    if(props.removeVal) { selectedValue.value = null; }
}

function loadLabel(label) {
    return renderLabelWithEmoji(label);
}

function handleClick(query) {
    emit('createNewEntry', query);
    nextTick(() => {
        if (selectBox.value) {
            selectBox.value.search = '';
        }
    });
}

watch(() => props.elements, (newValue) => {
    if (newValue) {
        listElements.value = newValue;
    }
})

watch(() => props.apiEndpoint, (newValue) => {
    if (boolean(newValue)) {
        flushAndRestart();
    }
})

watch(() => props.apiParameters, (newValue, oldValue) => {
    // an inline object is new on every parent render: only a real change resets the field
    if (boolean(newValue) && JSON.stringify(newValue) !== JSON.stringify(oldValue)) {
        flushAndRestart();
    }
})

// Known debt: this `value` watcher does too much
watch(() => props.value, (newValues) => {
    selectedValue.value = newValues;

    // if taggable is there, handle value seperatey
    // loop over all values and see if a value is string
    // if it is a string make an object out of it with name as value and id as value
    if (props.taggable) {
        if (newValues === null) return;
        let modifiedValues = newValues.map(value => {
            let valueObj;
            if (typeof value === 'string') {
                valueObj = {}
                valueObj.id = value;
                valueObj[props.optionLabel] = value;
            }
            return valueObj || value;
        });
        // call onChange only if value if 2 objects are different to avoid infinite loop
        if (JSON.stringify(modifiedValues) !== JSON.stringify(newValues)) {
            props.onChange(modifiedValues, props.name)
        }
    }
})

onBeforeMount(() => {
    listElements.value = props.elements ? props.elements : [];
})

onMounted(() => {
    if (props.apiEndpoint) {
        flushAndRestart();
    }
    selectedValue.value = props.value;

    // Intentionally added 1 sec timeout for avoiding initial errors on page load
    setTimeout(()=>{
        showField.value = true
    },1);
})
</script>

<style scoped>
#dynamic-select-img {
	border: 1px solid transparent;
	width: 18px;
	border-radius: 10px;
	margin-top: -1px;
}

.vs__actions .loader-area {
  order: -1; /* Place the loader before other actions */
  margin-right: 5px; /* Adjust the margin as needed */
}

</style>

<style>
@import 'vue-select/dist/vue-select.css';

/* appendToBody menus render as direct <body> children — lift them above
   centered modals (z-200) and sidebar drawers (z-1029) */
body > .vs__dropdown-menu { z-index: 2000; }

/* typed text shows in lowercase like TextField's email field (`text-lowercase`); the value itself is lowercased in lowercaseSearch() */
.lowercase-tags .vs__search {
  text-transform: lowercase;
}

.lowercase-tags .vs__search::placeholder {
  text-transform: none;
}

.vs--drop-up .vs__dropdown-menu {
  top: auto !important;
  bottom: calc(100% - var(--vs-border-width)) !important;
  border-top-style: solid !important;
  border-bottom-style: none !important;
  border-radius: var(--vs-border-radius) var(--vs-border-radius) 0 0;
  box-shadow: 0 -3px 3px 0 var(--vs-colors--darkest);
}

.vs--drop-up.vs--open .vs__dropdown-toggle {
  border-top-color: transparent;
  border-top-left-radius: 0;
  border-top-right-radius: 0;
  border-bottom-color: var(--vs-border-color);
  border-bottom-left-radius: var(--vs-border-radius);
  border-bottom-right-radius: var(--vs-border-radius);
}
</style>