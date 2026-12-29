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

<script>

import DatePicker from 'vue-datepicker-next';
const CalendarComponent = DatePicker.Calendar

import moment from 'moment'
import {useStore} from "../../store.js";
import {computed} from "vue";
import FormFieldTemplate from "./FieldTemplate.vue";
import {carbonToMomentFormatter} from "../../helpers/common";
    export default {
        name:'date-time-field',

        description:'date time field component along with error block',

        setup(){

            const store = useStore();

            return {

                formattedTime : computed( () => store.getters.formattedTime ),
                getUserData : computed( () => store.getters.getUserData )
            }
        },

        props:{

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
        },

        data(){
            return {
                /**
                 * The updated value in the text field
                 * @type {String}
                 */
                changedValue: this.value,

                selectedValue : '',

                moment:moment,

                count : 0
            }
        },

        computed: {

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
            resolvedTimePickerOptions() {

                const options = this.timePickerOptions;

                if (typeof options === 'function') return options;

                return (options && options.start && options.step && options.end) ? options : undefined;
            }
        },

        beforeMount() {
          // getting the date format from getuserdata
          if (this.getUserData) {
            this.newFormat = this.getUserData.date_format;
          }
			if(this.range) {

				this.changedValue = this.rangeDates(this.value);

			} else {

				this.changedValue = this.value ? new Date(this.value) : '';

			}
        },

        methods: {

      // the picker needs Date objects; a saved range comes back as 'YYYY-MM-DD' strings (read as local days)
      rangeDates(range) {

        return range ? range.map(date => date ? moment(date).toDate() : null) : '';
      },

     preventPaste(event) {

       event.preventDefault();

     },

			onDateTimeClear() {

				this.onChange(null, this.name);

				this.changedValue = null
			},

			disabledTimeMethod(date) {
				const tooEarly = Boolean(this.notBefore) && new Date(date) < new Date(this.notBefore);
				const tooLate = Boolean(this.notAfter) && new Date(date) > new Date(this.notAfter);
				return tooEarly || tooLate;
			},

			disabledDateMethod(date){

                const currentDate = new Date().setHours(0, 0, 0, 0);
                const notBeforeDate = new Date(this.notBefore).setHours(0, 0, 0, 0);
                const notAfterDate = new Date(this.notAfter).setHours(0, 0, 0, 0);

                // Based `exactDisabledDate` value - it will disable the dates in picker
                if(this.timePeriod === 'recur'){

                  return date <= new Date(this.notBefore) || date >= new Date(this.notAfter);

                } else if(this.exactDisabledDate) {

                    return (date <= notBeforeDate || date >= notAfterDate);
                } else {

                  const outOfRange = date < notBeforeDate || date > notAfterDate;
                  // Only apply the "today is always selectable" exemption when no
                  // explicit notBefore/notAfter constraints are active, otherwise
                  // today must still be disabled if it falls outside the range.
                  if (this.notBefore || this.notAfter) {
                    return outOfRange;
                  }
                  return outOfRange && date.getTime() !== currentDate;
                }
			},

			onEventChange(value) {
				if(this.checkManual){
					this.onChange(value, this.name);
					this.changedValue = value
				}
			},

            onDateTimeChange(value){

                this.count++;

                if(this.outputFormat){

                    const format = date => date ? moment(date).format(this.outputFormat) : '';

                    this.onChange(Array.isArray(value) ? value.map(format) : (format(value) || null), this.name);

                } else {

                    this.onChange(value, this.name);
                }

                this.changedValue = value
            }
        },

        watch:{

			changedValue(newValue){

				if(this.inline) {

					this.onEventChange(newValue)
				}
			},

            /**
             * returns new date time value
             * @return {Void}
             */
            value(newValue){

                this.changedValue = newValue === '' ? null : newValue;

                /**
                 * This block is for Formatting UTC date to current timezone date which we get from Fetch Api endpoint
                 * This block will execute when this component called from Custom Forms (e.g Asset Form)
                 */
              if (!this.count && this.changedValue && this.from) {
                this.count++;
                this.changedValue = moment(newValue, carbonToMomentFormatter(this.newFormat)).toDate();
                this.onChange(moment(this.changedValue).format(this.outputFormat), this.name);
              }

              else if (this.range) {

                this.changedValue = this.rangeDates(newValue);
              }

              else {

                this.changedValue = newValue ? new Date(newValue) : '';
              }
            }
        },

        components:{

            DatePicker,

			CalendarComponent,

            'form-field-template' : FormFieldTemplate
        }
    };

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