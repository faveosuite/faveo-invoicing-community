<template>

    <form-field-template :label="label" :name="name" :labelStyle="labelStyle"  :classname="classname" :hint="hint" :required="required" :isInlineForm="isInlineForm" :tipRule="tipRule"
    :labelLength="labelLength" :hideLabel="hideLabel" :marginBottom="marginBottom">

        <ValidationProvider :name="name" :rules="rules" v-model="changedValue">

            <template v-slot="{ errorMessage }">

				<calendar-component v-if="inline" :popup-style="{ top: '100%', left: 0}" :append-to-body="false"
							  v-model:value="changedValue" lang="en"
							  :type="type" :time-picker-options="resolvedTimePickerOptions"
							  :format="format" :placeholder="lang(place)"
							  :disabled="disabled" :range="range"
							  :input-class="['w-full rounded-[4px] border border-[#d1d5dc] bg-white px-3 py-2 text-[13px] text-[#0a0a0a] outline-none transition-colors placeholder:text-[#9ca3af] focus:border-sky-400', inputClass, errorMessage ? 'field-danger' : '']"
							  v-on:confirm="onDateTimeChange"
							  v-on:clear="onDateTimeClear"
							  @update:changedValue="onEventChange"
							  :clearable="clearable" :confirm="false"
							  :editable="editable" :shortcuts="pickers"
							  :disabled-date="disabledDateMethod" :time-title-format="titleFormat">
				</calendar-component>

				<template v-else>

					<date-picker :popup-style="{ top: '100%', left: 0}" :append-to-body="false" v-if="label === 'Publish immediately'"
								 v-model:value="changedValue" lang="en"
								 :type="type" :time-picker-options="resolvedTimePickerOptions"
								 :format="format" :placeholder="lang(place)"
								 :disabled="disabled" :range="range"
								 :input-class="['w-full rounded-[4px] border border-[#d1d5dc] bg-white px-3 py-2 text-[13px] text-[#0a0a0a] outline-none transition-colors placeholder:text-[#9ca3af] focus:border-sky-400', inputClass, errorMessage ? 'field-danger' : '']"
								 v-on:confirm="onDateTimeChange"
								 v-on:clear="onDateTimeClear"
								 :clearable="clearable" :shortcuts="pickers"
								 :confirm="confirm" :disabled-date="disabledDateMethod" :time-title-format="titleFormat">
					</date-picker>

					<date-picker :popup-style="appendToBody ? {} : popupStyle" :append-to-body="appendToBody" v-if="!currentYearDate && label !== 'Publish immediately'"
								  v-model:value="changedValue" lang="en"
								  :type="type" :time-picker-options="resolvedTimePickerOptions"
								  :format="format" :placeholder="lang(place)"
								  :disabled="disabled" :range="range"
								  :input-class="['w-full rounded-[4px] border border-[#d1d5dc] bg-white px-3 py-2 text-[13px] text-[#0a0a0a] outline-none transition-colors placeholder:text-[#9ca3af] focus:border-sky-400', inputClass, errorMessage ? 'field-danger' : '']"
								  v-on:confirm="onDateTimeChange"
								  v-on:clear="onDateTimeClear"
                        v-on:open="onDropdownOpen"
								  @change="onEventChange"
								  :clearable="clearable" :confirm="confirm"
								  :editable="editable" :shortcuts="pickers"
                        @paste="preventPaste"
								  :disabled-date="disabledDateMethod" :time-title-format="titleFormat"
								  :not-before="notBefore" :not-after="notAfter"
								  :disabled-time="(notBefore || notAfter) ? disabledTimeMethod : undefined">

            <template v-if="customInput" #input="{props, events}">
              <slot name="customInput" :props="props" :events="events" />
            </template>

            <template v-if="hideCalendarIcon" #icon-calendar>
<!--              Empty to remove icon calendar icon or place a new icon here-->
            </template>

					</date-picker>

					<date-picker :popup-style="{ dropdownPosition: '100%', left: 0}" :append-to-body="false" v-if="currentYearDate"
								 v-model:value="changedValue" lang="en"
								 :type="type" :time-picker-options="resolvedTimePickerOptions"
								 :format="format" :placeholder="lang(place)"
								 :disabled="disabled" :editable="editable"
								 :range="range"
								 :input-class="['w-full rounded-[4px] border border-[#d1d5dc] bg-white px-3 py-2 text-[13px] text-[#0a0a0a] outline-none transition-colors placeholder:text-[#9ca3af] focus:border-sky-400', inputClass, errorMessage ? 'field-danger' : '']"
								 v-on:confirm="onDateTimeChange"
								 v-on:clear="onDateTimeClear"
								 :clearable="clearable"
								 :disabled-date="disabledDateMethod"
								 :not-before="moment(moment().year()+'-01-01').format('YYYY-MM-DD')"
								 :not-after="moment(moment().year()+'-12-31').format('YYYY-MM-DD')"
								 :shortcuts="pickers" :confirm="confirm" :time-title-format="titleFormat">
					</date-picker>
				</template>

                <span v-show="errorMessage" class="error-block is-danger mt-1 block text-xs text-[#b91c1c]">{{errorMessage}}</span>

            </template>

        </ValidationProvider>
    </form-field-template>

</template>

<script setup>
import DatePicker from 'vue-datepicker-next';
import moment from 'moment'
import { store } from "../../store.js";
import { computed, onBeforeMount, ref, watch } from "vue";
import FormFieldTemplate from "./FieldTemplate.vue";
import {carbonToMomentFormatter} from "../../helpers/common";

const CalendarComponent = DatePicker.Calendar

defineOptions({ name: 'date-time-field' })

const props = defineProps({
    /**
     * the label that needs to be displayed
     * @type {String}
     */
    label: { type: String, default: '' },

    /**
     * Hint regarding what the field is about (it will be shown as tooltip message)
     * @type {String}
     */
    hint: { type:String, default: '' }, //for tooltip message

    /**
     * selected value of the field.
     * list of already selected element ids that has to be displayed
     * @type {Number|Boolean}
     */
    value: { type: [String,Date,null,Object], required: true },

    /**
     * the name of the state in parent class
     * @type {String}
     */
    name: { type: [String,Number], required: true },

    /**
     * Type of the text field. Available options : text, textarea, password, number
     * @type {String}
     */
    type: {type: String, default: 'datetime'},

    /**
     * The function which will be called as soon as value of the field changes
     * It should have two arguments `value` and `name`
     *     `value` will be the updated value of the field
     *     `name` will be thw name of the state in the parent class
     *
     * An example function :
     *         onChange(value, name){
     *             this[name]= selectedValue
     *         }
     *
     * @type {Function}
     */
    onChange:{type: Function, Required: true},

    /**
     * classname of the form field. It can be used to give this component any bootstrap class or a custom class
     * whose css will be defined in parent class
     * @type {String}
     */
    classname : {type: String, default:''},

    /**
     * for show labels of the fields
     * @type {Object}
     */
    labelStyle:{type:Object},

    /**
     * Whether the given field is required or not.
     * If passed yes, an asterik will be displayed after the label
     * @type {Boolean}
     */
    required: { type: Boolean, default: true},

    /**
     * time picker options
     * type {Object}
     */
    /* NOT `() => ({})`: see resolvedTimePickerOptions below -- an empty object is
       truthy, and truthy here means "render a fixed list of times". */
    timePickerOptions : { type: [Object, Function], default: undefined} ,

    /**
     * format in which date-time should be displayed
     * @type {String}
     */
    format : { type: String,default: ''},

    /**
     * date time picker disabled status
     * @type {Boolean}
     */
    disabled : { type: Boolean, default: false},

    /**
     * date time picker clearable status
     * @type {Boolean}
     */
    clearable : { type: Boolean, default: false},

    /**
     * date time picker range attribute
     * @type {Boolean}
     */
    range: { type : Boolean},

    /**
     * placeholde
     * @type {String}
     */
    place: { type : String, default : 'select_date'},
    /**
     * placeholde
     * @type {String}
     */
    notBefore: { type : [String,Date] },

    notAfter: { type : [String,Date] },

    currentYearDate : { type : Boolean , default : false},

    confirm : { type : Boolean , default : true},

    editable : { type : Boolean , default : true},

    pickers : { type : [Boolean, Array] , default : false},

    rules: { type: String, default: '' },

    isInlineForm: { type: Boolean, default: false },

    /**
     * The format in which output of the selection should be sent to parent component
     * */
    outputFormat: { type: String, default: "" },

    // Parent component name
    from : { type : String, default : ''},

    //FOR TOOLTIP POSITION
    tipRule : { type : [Number, Boolean], default : false },

    titleFormat : { type : String, default : 'MMMM DD YYYY'},

    checkManual : { type : Boolean, default : false },

    inline : { type : Boolean, default : false },

    timePeriod: {type: String, default: ''},

    // Condition for disable dates
    exactDisabledDate: { type : Boolean, default: false },

    labelLength : { type : [Number, String], default : 500 },

    inputClass: { type : String, default : '' },

    hideLabel : { type : Boolean, default : false },

    dropdownPosition: { type : String, default : 'top' },

    marginBottom: { type : Boolean, default : true },

    hideCalendarIcon: { type: Boolean, default: false },

    customInput: { type: Boolean, default: false },

    popupStyle: { type: Object, default: () => ({ 'top': '100%', 'left': 0 }) },

    /** render the popup in <body> so overflow-hidden/scroll ancestors (e.g. dashboard cards) can't clip it */
    appendToBody: { type: Boolean, default: false },

    onDropdownOpen: { type: Function, default: () => {} }
})

/**
 * The updated value in the text field
 * @type {String}
 */
const changedValue = ref(props.value)
let count = 0

// the user's own date format
let newFormat

/* 🔴 vue-datepicker-next switches the time panel to a FIXED LIST the moment
   this prop is truthy (`if (props.timePickerOptions)`), and its getFixedOptions()
   bails to an EMPTY array unless start, step AND end are all present
   (`if (start && end && step)`; parseOption(undefined) returns null). This prop
   used to default to `() => ({})` -- an empty object, which is truthy -- so every
   caller that did not pass its own start/step/end got a time popup containing
   nothing at all. Handing the library `undefined` instead puts it back on the
   normal hour / minute / second columns.

   Callers that genuinely want a fixed list (business hours, agent shifts, the
   filter rows) pass a full object and are unaffected; a partial or empty one now
   falls back to the columns rather than rendering an empty panel. A function is
   passed through untouched -- the library supports that form and calls it. */
const resolvedTimePickerOptions = computed(() => {
    const options = props.timePickerOptions;

    if (typeof options === 'function') return options;

    return (options && options.start && options.step && options.end) ? options : undefined;
})

// the picker needs Date objects; a saved range comes back as 'YYYY-MM-DD' strings (read as local days)
function rangeDates(range) {
    return range ? range.map(date => date ? moment(date).toDate() : null) : '';
}

function preventPaste(event) {
    event.preventDefault();
}

function onDateTimeClear() {
    props.onChange(null, props.name);

    changedValue.value = null
}

function disabledTimeMethod(date) {
    const tooEarly = Boolean(props.notBefore) && new Date(date) < new Date(props.notBefore);
    const tooLate = Boolean(props.notAfter) && new Date(date) > new Date(props.notAfter);
    return tooEarly || tooLate;
}

function disabledDateMethod(date) {
    const currentDate = new Date().setHours(0, 0, 0, 0);
    const notBeforeDate = new Date(props.notBefore).setHours(0, 0, 0, 0);
    const notAfterDate = new Date(props.notAfter).setHours(0, 0, 0, 0);

    // Based `exactDisabledDate` value - it will disable the dates in picker
    if(props.timePeriod === 'recur'){
        return date <= new Date(props.notBefore) || date >= new Date(props.notAfter);

    } else if(props.exactDisabledDate) {
        return (date <= notBeforeDate || date >= notAfterDate);
    } else {
        const outOfRange = date < notBeforeDate || date > notAfterDate;
        // Only apply the "today is always selectable" exemption when no
        // explicit notBefore/notAfter constraints are active, otherwise
        // today must still be disabled if it falls outside the range.
        if (props.notBefore || props.notAfter) {
            return outOfRange;
        }
        return outOfRange && date.getTime() !== currentDate;
    }
}

function onEventChange(value) {
    if(props.checkManual){
        props.onChange(value, props.name);
        changedValue.value = value
    }
}

function onDateTimeChange(value) {
    count++;

    if(props.outputFormat){
        const format = date => date ? moment(date).format(props.outputFormat) : '';

        props.onChange(Array.isArray(value) ? value.map(format) : (format(value) || null), props.name);

    } else {
        props.onChange(value, props.name);
    }

    changedValue.value = value
}

watch(changedValue, (newValue) => {
    if(props.inline) {
        onEventChange(newValue)
    }
})

/**
 * returns new date time value
 * @return {Void}
 */
watch(() => props.value, (newValue) => {
    changedValue.value = newValue === '' ? null : newValue;

    /**
     * This block is for Formatting UTC date to current timezone date which we get from Fetch Api endpoint
     * This block will execute when this component called from Custom Forms (e.g Asset Form)
     */
    if (!count && changedValue.value && props.from) {
        count++;
        changedValue.value = moment(newValue, carbonToMomentFormatter(newFormat)).toDate();
        props.onChange(moment(changedValue.value).format(props.outputFormat), props.name);
    }

    else if (props.range) {
        changedValue.value = rangeDates(newValue);
    }

    else {
        changedValue.value = newValue ? new Date(newValue) : '';
    }
})

onBeforeMount(() => {
    // getting the date format from getuserdata
    newFormat = store.getters.getUserData.date_format;
    if(props.range) {
        changedValue.value = rangeDates(props.value);

    } else {
        changedValue.value = props.value ? new Date(props.value) : '';
    }
})
</script>

<style>
	@import 'vue-datepicker-next/index.css';
    .mx-input{
        border-radius: 0 !important;
    }
    .mx-shortcuts-wrapper .mx-shortcuts {
        text-transform: capitalize;
    }
    .mx-datepicker{
            width: 100% !important;
    }
    .mx-datepicker-range {
        width: 100% !important;
    }
    /* white like every other field (it was transparent, so on the grey filter box it looked disabled) */
    .mx-input-wrapper input { min-height: 40px; background-color: var(--color-surface, #fff); }
    .mx-input-wrapper input:disabled { background-color: #f1f5f9; }
    .mx-calendar-icon{
        height: auto !important;
    }
    .mx-input-append{
        background-color: transparent !important;
    }
    .mx-input-wrapper span {
      padding: 0.7rem;
      border-radius: 50%;
      background-color: transparent;
      transition: background-color 0.3s ease-in-out;
    }
    .mx-input-wrapper span:hover {
      background-color: rgba(227, 227, 227, 0.8);
    }

    .rtl .mx-icon-calendar, .rtl .mx-icon-clear {
      right: auto;
      left: 8px;
    }
</style>