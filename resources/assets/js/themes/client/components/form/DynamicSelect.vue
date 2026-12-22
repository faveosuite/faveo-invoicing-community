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
<!--								<loader v-if="isLoading && !hasNextPage" :duration="4000" :size="25"></loader>-->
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

              <template v-else-if="hoverView">

                <user-info :from="option" :autoHide="false" />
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

              <template v-else-if="hoverView">

                <user-info :from="option" :auto-hide="false" />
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
								<li ref="dynamicSelectLoader" >
<!--									<loader :duration="4000" :size="25"></loader>-->
								</li>
						</template>
						</v-select>
					</div>
                    <span v-show="errorMessage" class="error-block is-danger mt-1 block text-xs text-[#b91c1c]">{{errorMessage}}</span>
				</template>
			</ValidationProvider>
			<slot name="dsHelpText"></slot>
   </form-field-template>
</template>

<script>
import { useId } from "vue";
import vSelect from "vue-select";

import axios from "axios";

import FormFieldTemplate from "./FieldTemplate.vue";

import { errorHandler } from "../../helpers/responseHandler";
import {getSubStringValue, boolean, renderLabelWithEmoji} from "../../helpers/common";
import { convertMapToSubmitableData } from '../../helpers/formUtils';

import _ from 'lodash-core';
import UserInfo from "./UserOption.vue";
import Loader from "../ui/Spinner.vue";
export default {
	name: "dynamic-select",

	props: {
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

    hoverView: { type: Boolean, default: false },

    showCreateBtn: { type: Boolean, default: false },
	},

	data: () => {
		return {
			listElements: [],
			page: 0,
			observer: null,
			nextPageUrl: '',
			searchQuery: undefined,
			isLoading: false,
			selectedValue: null,
			allParams : '',
      showField:false,
      dropUp: false
		};
	},

	beforeMount() {
		this.listElements = this.elements ? this.elements : [];
	},

	mounted() {
		if (this.apiEndpoint) {
			this.flushAndRestart();
		}
        this.selectedValue = this.value;

        // Intentionally added 1 sec timeout for avoiding initial errors on page load
        setTimeout(()=>{
            this.showField = true
        },1);
	},

	created() {
		 window.emitter.on('updateDynamicSelect',this.updateProperties)
		},

	/*
		A container can turn this on for every select inside it without threading a prop
		through the form renderers: the modal that owns a scrolling body provides
		`appendSelectsToBody`, and any DynamicSelect under it picks it up, however deep.
		No provider means `false`, so nothing outside such a container changes.
	*/
	inject: {

		appendSelectsToBody: { from: 'appendSelectsToBody', default: false }
	},

	computed: {

		/*
			🔴 vue-select renders its menu inside the field by default, so a scrolling
			ancestor CLIPS it -- the Register modal's body cut the Time Zone list off at the
			fold (user, 2026-09-12). Appending to <body> takes the menu out of that
			container; the explicit prop still wins for a caller that sets it.
		*/
		shouldAppendToBody() {

			return this.appendToBody || this.appendSelectsToBody;
		},

		hasSelection() {
			return Array.isArray(this.selectedValue) && this.selectedValue.length > 0;
		},

		hasNextPage() {
			return Boolean( this.nextPageUrl !== null && this.apiEndpoint);
		},

    /**
     * Computed property to check if the current context is a special case.
     * This property returns true if the `callingFrom` is 'ticket-tags' or
     * if the `name` is 'label_ids' or 'orglabel_ids'.
     *
     * @returns {boolean} - True if the context is a special case, otherwise false.
     */

    isSpecialCase() {

      return this.callingFrom === 'ticket-tags' || this.name === 'label_ids' || this.name === 'orglabel_ids' || (this.name && typeof this.name !== 'number' && this.name?.includes('label_ids'));
    },
	},

	methods: {

		// Wrapper for @open event — calculates drop direction first, then runs the existing observer logic
		onDropdownOpen() {
			this.calculateDropdownPlacement();
			this.connectObserver();
		},

		// Checks available space below the select; if < 250px, sets dropUp=true so the menu opens upward via CSS
		calculateDropdownPlacement() {
			const el = this.$refs.selectBox?.$el;
			if (!el) return;
			const rect = el.getBoundingClientRect();
			const spaceBelow = window.innerHeight - rect.bottom;
			this.dropUp = spaceBelow < 250;
		},

		onDeselect() {

			const searchEl = this.$refs.selectBox.searchEl;

			if (searchEl) { searchEl.blur(); }
		},

		// mailHandlers: (map, vm) => ({
		// 	...map,
		// 	50: (e) => {
		// 		e.preventDefault()
		// 		if (e.key === '@' && vm.search.length > 0) {
		// 			vm.search = `${vm.search}@gmail.com`
		// 		}
		// 	},
		// }),

		updateProperties() {

			this.flushAndRestart('update');
		},

		getFieldName(name){
			
			this.onButtonClick(name)
		},

		subString(value) {
			return getSubStringValue(value, parseInt(this.strlength))
		},


		flushAndRestart(from = '') {
			this.disconnectObserver();
			this.resetProperties(from);
			this.observer = new IntersectionObserver(this.infiniteScroll);
		},

		/**
		 * gets value from the API based on the search string
		 * @param  {String} searchQuery  text that is typed in the field (for searching purpose)
		 * @return {void}
		 */
		onSearch(searchQuery) {
			if (this.lowercaseTags && searchQuery !== searchQuery.toLowerCase()) {
				// vue-select emits `search` again with the lowercased text, which continues below
				this.lowercaseSearch(searchQuery);
				return;
			}

			this.searchQuery = searchQuery;
			this.page = 1;
			this.search();
		},

		/**
		 * Lowercases the typed text as it is entered, keeping the cursor in place (same as the email
		 * field in TextField)
		 */
		lowercaseSearch(searchQuery) {
			const select = this.$refs.selectBox;
			const input = select.searchEl;
			const start = input?.selectionStart;
			const end = input?.selectionEnd;

			select.search = searchQuery.toLowerCase();

			this.$nextTick(() => {
				input?.setSelectionRange(start, end);
			});
		},

		/**
		 * Listens the change event from v-select if any
		 */
		onValueChange(value) {
			this.onChange(value, this.name);
		},

		clearAllSelected() {
			this.selectedValue = [];
			this.onValueChange([]);
		},

		search: _.debounce(function () {
			if (this.apiEndpoint) {
				this.getListFromServer(true);
			} else {
				// Search elements locally
				this.filterListElements();
			}
		}, 350),

		/** Filter list elements */
		filterListElements() {
			this.listElements = this.elements.filter((element) => element[this.optionLabel].toLowerCase().includes(this.searchQuery.toLowerCase()));
		},

		getListFromServer(isRefresh, target) {

			if (!boolean(this.apiEndpoint)) return;

			this.isLoading = true;
			axios.get(this.apiEndpoint, {
					params: this.getApiParams()
				})
				.then(response => {
					this.postApiResponseOperations(response.data.data, isRefresh, target);
					this.$nextTick(() => {
						this.connectObserver(); // Reconnect observer after updating list
					});
				})
				.catch(error => {
          // if request fails, there won't be any next page, so nextPageUrl will be marked as null
				  this.nextPageUrl = null
					errorHandler(error);
				})
				.finally(() => {
					this.isLoading = false;
				})
		},

		/*
		 * Ensure that the scroll position remains where it was before the list size changed.
		 * It's important to wait for $nextTick here so that the DOM elements have been inserted before setting the scroll position.
		 */
		async postApiResponseOperations(responseData, isRefresh, target) {
			try {

				if(this.formIsFor === 'requester' && this.fieldUniqueName == 'organisation_department'){

					if(!Object.prototype.hasOwnProperty.call(this.allParams, 'organisation[0]')) {

						this.isLoading = false;

						this.listElements = [];

						this.nextPageUrl = null;

						return;
					}
				}

				this.nextPageUrl = responseData.next_page_url;

				if (isRefresh) {
          this.listElements = responseData[this.data_key];
				} else {
					if(target) {
						var ul = target.offsetParent;
						if(ul){ var scrollTop = target.offsetParent.scrollTop;	}
					}
          this.listElements.push(...responseData[this.data_key]);
					await this.$nextTick();
					if(target && ul) { ul.scrollTop = scrollTop;	}
				}
			} catch {
				// console.error(error);
			}
		},

		getApiParams() {
			let apiParams = boolean(this.apiParameters) ? this.apiParameters : {};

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

			this.allParams = apiParams;
			let params = JSON.parse(JSON.stringify(apiParams));
			params['search-query'] = this.searchQuery;
			params['page'] = this.page || undefined;
			params['paginate'] = 1;
			return params;
		},

		/**
		 * Clear search query on search:blur event
		 * https://github.com/sagalbot/vue-select/issues/287
		 */
		clearSearchQuery() {
			this.$refs.selectBox.onEscape();
		},

		/**
		 * The observer is set to call infiniteScroll when the <li> is completely visible within the list.
		 * Some fancy destructuring is done here to get the first ObservedEntry, and specifically the isIntersecting & target properties.
		 * If the <li> is intersecting, we increase the limit
		 */
		infiniteScroll([{ isIntersecting, target }]) {
			if (isIntersecting) {
				this.page += 1;
				this.getListFromServer(false, target);
			}
		},

		/**
		 * When Vue Select opens, the open event is emitted and connectObserver will be called.
		 * We wait for $nextTick() so that the $ref we need will exist, then begin observing it for intersection.
		 */
		async connectObserver() {
			if (this.hasNextPage) {
				await this.$nextTick();
				this.observer.observe(this.$refs.dynamicSelectLoader);
			}
		},

		disconnectObserver() {
			if (this.observer) {
				this.observer.disconnect();
        this.isLoading = false;
			}
		},

		/**
		 * Reset properties
		 * Need to reset properties if `apiEndpoint` OR `apiParameters` changes
		 */
		resetProperties(from = '') {
			this.listElements = this.elements.length ? this.listElements : [];
			this.page = 0;
			this.observer = null;
			this.nextPageUrl = '';
			this.searchQuery = undefined;
			this.isLoading = false;
			if(from != 'update' && this.removeVal) { this.selectedValue = null; }
		},

    loadLabel(label) {
      return renderLabelWithEmoji(label);
    },

    handleClick(query) {
      this.$emit('createNewEntry', query);
      this.$nextTick(() => {
        if (this.$refs.selectBox) {
          this.$refs.selectBox.search = '';
        }
      });
    }

	},

	watch: {

		elements(newValue) {
			if (newValue) {
				this.listElements = newValue;
			}
		},

		apiEndpoint(newValue) {
			if (boolean(newValue)) {
				this.flushAndRestart();
			}
		},

		apiParameters(newValue) {
			if (boolean(newValue)) {
				this.flushAndRestart();
			}
		},


		// TODO This `value` watcher needs refactoring
		value(newValues) {
			this.selectedValue = newValues;

			// if taggable is there, handle value seperatey
			// loop over all values and see if a value is string
			// if it is a string make an object out of it with name as value and id as value
			if (this.taggable) {
				if (newValues === null) return;
				let modifiedValues = newValues.map(value => {
					let valueObj;
					if (typeof value === 'string') {
						valueObj = {}
						valueObj.id = value;
						valueObj[this.optionLabel] = value;
					}
					return valueObj || value;
				});
				// call onChange only if value if 2 objects are different to avoid infinite loop
				if (JSON.stringify(modifiedValues) !== JSON.stringify(newValues)) {
					this.onChange(modifiedValues, this.name)
				}
			}
		}
	},

	components: {
    'user-info':  UserInfo,
		'v-select': vSelect,
		'form-field-template': FormFieldTemplate,
        Loader
	}
};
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