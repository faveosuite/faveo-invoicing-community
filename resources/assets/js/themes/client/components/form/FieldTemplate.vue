<template>

    <div :class="[classname, 'form-field-template', { 'mb-3' : marginBottom } , {'has-error': name && errors && (name in errors) }, { 'flex flex-wrap': isInlineForm } ]" v-bind:id="label">

        <!-- md:self-start + md:pt-2 pin the inline label to the control's first line so a validation
             message appearing under the field can't drag the label down. The label's line box is
             fixed at 20px (leading-5 on the span below): left to inherit the page's 24px line height
             it sat 4-5px under the centre of the 37px input, and 8px + 20px / 2 is that centre. -->
        <!-- break-words, NOT break-all: the inline label column is only 1/6 wide,
             and break-all split words mid-character ("Purchase Order Num|ber") -->
        <div v-if="!hideLabel" :class="{ 'w-full md:w-1/6 flex items-center gap-1 break-words md:self-start md:pt-2': isInlineForm }">

          <!-- the required * lives INSIDE the label's text flow. As a sibling of
               this flex row it was laid out as its own item, so a label that
               wrapped to two lines left the asterisk stranded beside the second
               line instead of following the last word. -->
          <!-- inline form: label + hint icon share ONE text flow. As separate flex items, a label
               that wrapped to two lines filled the whole 1/6 column and pushed the icon to the
               column's far edge, away from the words it explains. -->
          <span v-if="isInlineForm" class="min-w-0 leading-5">

            <label class="inline text-[13px] font-medium text-[#333]" v-bind:for="labelFor || label" v-tooltip="showTooltipOnLabel ? label : ''" :style="labelStyle">{{getSubString(label,labelLength)}}<span v-if="required" class="text-[#b91c1c] ms-0.5" aria-hidden="true">*</span></label>

            <tool-tip v-if="hint && hint !=='' && !tipRule" :message="getHint(hint)" size="small" class="ms-1 align-middle -top-[2px]"></tool-tip>
          </span>

          <label v-else class="inline-block text-[13px] font-medium text-[#333] mb-1" v-bind:for="labelFor || label" v-tooltip="showTooltipOnLabel ? label : ''" :style="labelStyle">{{getSubString(label,labelLength)}}<span v-if="required" class="text-[#b91c1c] ms-0.5" aria-hidden="true">*</span></label>

          <slot name="progress" />

          <tool-tip v-if="!isInlineForm && hint && hint !=='' && !tipRule" :message="getHint(hint)" size="small"></tool-tip>

          <slot name="word-limit-counter"></slot>

          <!-- clear button only when field value is an object, e.g DatePicker -->
          <mat-icon icon="fas fa-times ms-1 text-xs text-[#6a7282] hover:text-[#333] cursor-pointer transition-colors" v-if="isClearField && value && typeof(value) == 'object'" @click="clearField" v-tooltip="'Clear'" />

          <!-- ms-2 / mb-1: the button used to sit flush against the label's last letter (or its required *) and against the
               field under it -->
          <a v-if="showNewButton && !isInlineForm" href="javascript:;"
            class="ms-2 mb-1 inline-flex items-center gap-1 bg-white border border-[#d1d5dc] rounded-[6px] px-2.5 py-1 text-xs font-medium text-[#525252] no-underline cursor-pointer hover:bg-[#f1f5f9] transition-colors"
            @click="clickEvent(name)">

            <i class="glyphicon-plus" aria-hidden="true"> </i> {{lang('new')}}
          </a>

          <i class="text-xs text-[#6a7282]" v-if="showPreview">(e.g {{showPreview}})</i>

          <small v-if="showWordLimitOnLabel && max && filledLength" class="text-[12px] text-[#6a7282]">{{filledLength}}/{{max}}</small>
        </div>

        <div :class="[ isInlineForm ? 'w-full md:w-5/6 flex' : actionBtn && actionBtn.isFor === 'requester' ? 'flex w-full' : '' ]">

            <!-- min-w-0 is load-bearing whenever this row is a flex container (inline
                 form, or the requester + Create User pair): a flex item's min-width is
                 `auto`, so without it this wrapper cannot shrink below the slot's
                 min-content — and vue-select's min-content is its whole nowrap label.
                 A long requester label (the users dependency appends
                 " <Organizations: …>") therefore stretched the field past the column
                 and pushed the action button out of it. With min-w-0 the label
                 truncates instead, via the .vs__selected-options overflow rule in
                 components.css. -->
            <div class="w-full min-w-0">

              <slot></slot>

              <template v-if="hint && hint !='' && tipRule">

                <div class="text-xs text-[#6a7282] mt-1"><mat-icon icon="fas fa-question-circle text-[#3da6d7]" /> <em v-html="getHint(hint)"></em></div>
              </template>

              <!-- .error-block is a JS hook: the errors watcher scrollIntoView-targets it -->
              <!-- role="alert": a live region, so a screen reader reads the message out as soon as it appears -->
              <!-- #b91c1c is 6.5:1 on white (red-500 was 3.76:1), and the icon says "error" to someone who cannot tell the colour -->
              <div v-if="name in errors && !hideLabel" role="alert" class="error-block mt-1 flex items-start gap-1 text-xs text-[#b91c1c]"><i class="fas fa-exclamation-circle mt-0.5 shrink-0" aria-hidden="true"></i><span>{{errors[name]}}</span></div>
            </div>

            <!-- requester case: self-stretch sizes the button to the field row;
                 max-h caps it at the select's height (35px min-height + 2px
                 border) so the error line rendering below the field can't
                 inflate the button -->
            <!-- shrink-0: the field beside it now yields space, so the button must not -->
            <button v-if="actionBtn" type="button" :class="(isRequester || actionBtn.isFor === 'requester') ? 'self-stretch max-h-10 ms-1' : 'h-fit'"
              class="inline-flex shrink-0 items-center whitespace-nowrap ms-[5px] bg-white border border-[#d1d5dc] rounded-[6px] px-3 py-1.5 text-xs font-medium text-[#525252] cursor-pointer hover:bg-[#f1f5f9] transition-colors"
              @click="() => actionBtn.action()"><span>{{trans(actionBtn.text)}}</span></button>

	        <a v-if="showNewButton && isInlineForm" href="javascript:;"
	          class="relative start-1 h-9 ms-1 whitespace-nowrap inline-flex items-center gap-1 bg-white border border-[#d1d5dc] rounded-[6px] px-3 py-1.5 text-xs font-medium text-[#525252] no-underline cursor-pointer hover:bg-[#f1f5f9] transition-colors"
	          @click="clickEvent(name)">

		        <i class="glyphicon-plus" aria-hidden="true"> </i> {{lang('new')}}
	        </a>
        </div>

    </div>
</template>

<script>
import { mapGetters } from "../../store.js";
import ToolTip from "../ui/Tooltip.vue";

export default {
  name: "form-field-template",

  // set by a drawer that owns its own validation errors (Common/NewForm/CreateNewEntry)
  inject: { insideValidationScope: { default: false } },

  description:
    "This component handles the error block by reading validation errors directly for vuex store and hint tooltip message",

  props: {
    /** the id of the input this label names; without it the label points at its own text, which no input has as an id */
    labelFor: { type: String, default: '' },

    /**
     * label that has to be displayed above the field
     * @type {String}
     */
    label: { type: String, required: true },

    /**
     * the name of the state in parent class, for looking into the vuex store for errors
     * @type {String}
     */
    name: { type: [String, Number], required: true, default: '' },

    /**
     * For showing Field label.
     * If passed display as none, the label will not be displayed
     * @type {Object}
     */
    labelStyle:{type:Object, default: function () { return { }}},

    /**
     * name of the class (for css, not really required)
     * @type {String}
     */
    classname: { type: String, default: "" },

    /**
     * Hint regarding what the field is about (it will be shown as tooltip message)
     * @type {String}
     */
    hint: { type: String, default: "" },

    /**
     * Whether the given field is required or not.
     * If passed yes, an asterik will be displayed after the label
     * @type {Boolean}
     */
    required: { type: [Boolean, Number], default: false },

    isClearField : { type : Boolean, default : false },

    clearField : { type : Function },

    value : { type: [String, Date, Object, Array], default : '' },

     /**
     * The new button is need to show or not.
     * @type {Boolean}
     */
    showNewButton: { type: Boolean, default: false },

    onClickEvent : { type : Function},

    isInlineForm: { type: Boolean, default: false },

      isRequester: { type: Boolean, default: false },

    actionBtn: { type: Object, default: () => null },

    showPreview : { type : [String, Object], default : '' },

    //FOR TOOLTIP POSITION
    tipRule : { type : [Number, Boolean], default : false },

	  labelLength : { type : [Number, String], default : 500 },

	  showTooltipOnLabel : { type : Boolean, default : true },

	  marginBottom : { type : Boolean, default : true },

    hideLabel: { type: Boolean, default: false },

	  showWordLimitOnLabel: { type : Boolean, default : false },

	  max : { type : [Number, String] , default : ''},

	  filledLength : { type : [Number, String], default : '' }
  },

  computed: {
    ...mapGetters(["getValidationErrors", "isValidationIsolated"]),

    //watches errors in vuex stroe for changes
    errors: {
      cache: false,

      get() {
        // a drawer that owns validation hides the errors of every field outside it
        if (this.isValidationIsolated && !this.insideValidationScope) return {};

        return this.getValidationErrors || {};
      }
    }
  },
  watch: {
    errors() {
      // console.log(" array got changed accordingly ");
      /**
       * watcher is set on the errors array we are adding a scroll function to it when the validation fails
       */
      this.newValue = this.errors;

      setTimeout(() => {

             let errorBlock = document.querySelectorAll('.error-block:not([style*="display: none"])')[0]
              errorBlock && errorBlock.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }, 1);
    }
  },

  methods : {

    clickEvent(name){

      this.onClickEvent(name);
    },

    getHint(value) {

      return value ? value.replace(/\n/g,'<br>') : value;
    }
  },

  components: {
    "tool-tip": ToolTip,
  }
};
</script>
