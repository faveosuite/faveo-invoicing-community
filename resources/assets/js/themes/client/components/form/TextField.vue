<!--
    ⚠️ `aria-label` falls back to the LABEL when the placeholder is empty.

    It used to be `trans(placehold)` alone, and that was the input's ONLY accessible name:
    FormFieldTemplate binds `<label :for="label">` -- to the label's TEXT, not to the
    input's id -- so the two are not associated and a screen reader never reads the visible
    label. A field with `placehold=""` (which the auth screens now pass, since their labels
    already say what they are) would otherwise announce as an unnamed edit box.

    🔴 The real fix is to thread the input's `id` into FormFieldTemplate's `for`, which
    would make the label clickable AND the accessible name correct for every form in the
    app. That is a change to a component ~500 fields deep and belongs to the a11y pass,
    not here.
-->
<template>

    <form-field-template :label="label" :labelFor="String(id)" :labelStyle="labelStyle" :name="name" :classname="classname" :hint="hint" :required="required"
                         :isInlineForm="isInlineForm" :actionBtn="actionBtn" :tipRule="tipRule" :isRequester="isRequester" :labelLength="labelLength" :showWordLimitOnLabel="showWordLimitOnLabel" :max="max" :filledLength="changedValue?.length">

        <template v-if="from">

            <div v-if="type === 'textarea'">

              <textarea :aria-label="ariaLabel || trans(placehold) || label" :aria-required="required ? 'true' : null" :id="id" :name="name" :class="[baseInputClass, inputClass]" :maxlength="length ? length : null" :type="type" v-model="changedValue"
                        v-on:input="onChange(changedValue, name)" @keyup="keyupListener($event,name)" autocomplete="on"
                        @keydown="keydownListener($event,name)" @keypress="keypressEvt($event,name,type)" @paste="pasteEvt($event,name,type)" :cols="columns" :rows="rows" :style="inputStyle" :pattern="pattern ? pattern : null"
                        :placeholder="trans(placehold)" :ref="autofocus ? 'textField' : ''" :disabled="disabled"
              >

              </textarea>
            </div>

            <input :aria-label="ariaLabel || trans(placehold) || label" :aria-required="required ? 'true' : null" v-else :id="id" :name="name" :class="inputClasses" :type="type" :disabled="disabled" :style="inputStyle"
                   v-model="changedValue" v-on:input="onChange(changedValue, name)" @keyup="keyupListener($event,name)"
                   @keydown="keydownListener($event,name)" @keypress="keypressEvt($event,name,type)" @paste="pasteEvt($event,name,type)"
                   :placeholder="trans(placehold)" :maxlength="max ? max : undefined" :pattern="pattern ? pattern : null" :ref="autofocus ? 'textField' : ''"
            />
        </template>

        <template v-else>

            <ValidationProvider :name="name" :rules="rules" v-model="changedValue">

                <template v-slot="{ errorMessage, classes }">

                    <div v-if="type === 'textarea'">
                        <small v-if="showWordLimit" class="text-[12px] text-[#6a7282]">{{'(' + (changedValue?.length || 0) + '/' + length + ')'}}</small>
                        <textarea :aria-label="ariaLabel || trans(placehold) || label" :aria-required="required ? 'true' : null" autocomplete="on"
                                :id="id"
                                :name="name"
                                :class="[baseInputClass, inputClass, classes, errorMessage ? 'field-danger' : '']"
                                :maxlength="length ? length : null"
                                :type="type"
                                v-model="changedValue"
                                v-on:input="onChange(changedValue, name)"
                                :cols="columns"
                                :rows="rows"
                                :style="inputStyle"
                                :pattern="pattern ? pattern : null"
                                :placeholder="trans(placehold)"
                                :ref="autofocus ? 'textField' : ''"
                                :disabled="disabled"
                        ></textarea>
                    </div>
                    <!-- the reveal toggle sits INSIDE the field. It used to be an appended
                         Bootstrap input-group addon, which the agent panel loads no CSS for
                         and which left the error border stopping short of the toggle — the
                         field read as two boxes. Absolutely positioned + pe-10 keeps it one
                         box, so `classes` / field-danger colour the whole field the way they
                         already do for every other type here. Matches PasswordChangeModal. -->
                    <div class="relative w-full" v-else-if="type === 'password' ">

                        <span v-if="page === 'oauth-login'" class="absolute inset-y-0 start-0 flex w-10 items-center justify-center text-[#525252]"><mat-icon icon="fa fa-lock" /></span>
                        <input :aria-label="ariaLabel || trans(placehold) || label" :aria-required="required ? 'true' : null"
                                :id="id"
                                :name="name"
                                :class="[baseInputClass, 'pe-10', page === 'oauth-login' ? 'ps-10' : '', inputClass, classes, errorMessage ? 'field-danger' : '']"
                                :type="showPassword ? 'text' : 'password'"
                                :autocomplete="autocomplete === 'on' ? null : autocomplete"
                                :disabled="disabled"
                                :style="inputStyle"
                                v-model="changedValue"
                                v-on:input="onChange(changedValue, name)"
                                @keyup="keyupListener($event, name)"
                                @keydown="keydownListener($event, name)"
                                @keypress="keypressEvt($event, name, type)"
                                @paste="pasteEvt($event, name, type)"
                                :placeholder="trans(placehold)"
                                :maxlength="max ? max : undefined"
                                :pattern="pattern ? pattern : null"
                                :ref="autofocus ? 'textField' : ''"
                        />
                        <button type="button" @click="togglePassword" :aria-pressed="showPassword ? 'true' : 'false'"
                                :aria-label="trans(showPassword ? 'hide_password' : 'show_password')"
                                class="absolute inset-y-0 end-0 flex w-10 cursor-pointer items-center justify-center border-0 bg-transparent p-0 text-[#6a7282] transition-colors hover:text-[#333]">

                            <!-- the SVG icon, not a raw Font Awesome <i>: the <i> is drawn by the icon web font, and when that font has not
                                 loaded it showed as stray characters on every password field -->
                            <mat-icon :icon="showPassword ? 'fas fa-eye' : 'fas fa-eye-slash'" />
                        </button>
                    </div>
                  <div class="flex w-full mb-3" v-else-if="type === 'text' && page === 'oauth-login'">

                      <span class="flex items-center px-3 bg-[#f1f5f9] border border-e-0 border-[#d1d5dc] rounded-s-[4px] text-[#525252]"><mat-icon icon="fa fa-user" /></span>
                    <input :aria-label="ariaLabel || trans(placehold) || label" :aria-required="required ? 'true' : null"
                        :id="id"
                        :name="name"
                        :class="[baseInputClass, 'rounded-s-none', inputClass, classes, errorMessage ? 'field-danger' : '', isUserNameOrEmail ? lowercaseClass : '']"
                        :type="type"
                        :disabled="disabled"
                        :style="inputStyle"
                        v-model="changedValue"
                        v-on:input="onChange(changedValue, name)"
                        @keyup="keyupListener($event,name)"
                        @keydown="keydownListener($event,name)"
                        @keypress="keypressEvt($event,name,type)"
                        @paste="pasteEvt($event,name,type)"
                        :placeholder="trans(placehold)"
                        :maxlength="max ? max : undefined"
                        :pattern="pattern ? pattern : null"
                        :ref="autofocus ? 'textField' : ''"
                    />
                  </div>
                    <!-- `contents` makes this wrapper vanish from the layout unless a prefix (a unit such as a currency code) is
                         asked for, when it becomes the row that joins the unit box to the input -->
                    <div v-else :class="prefix ? 'flex w-full min-w-0' : 'contents'">

                    <span v-if="prefix" class="text-prefix flex shrink-0 items-center rounded-s-[4px] border border-e-0 border-[#d1d5dc] bg-[#f1f5f9] px-3 text-[13px] text-[#525252]">{{ prefix }}</span>

                    <input @focusin="handelTooltip(true)" @focusout="handelTooltip(false)" :aria-label="ariaLabel || trans(placehold) || label" :aria-required="required ? 'true' : null" @mouseenter="handelTooltip(true)" @mouseleave="handelTooltip(false)"
                            :id="id"
                            :name="name"
                           :class="[baseInputClass, inputClass, classes, errorMessage ? 'field-danger' : '', isUserNameOrEmail ? lowercaseClass : '', prefix ? 'min-w-0 flex-1 rounded-s-none' : '']"
                            :type="type"
                            :disabled="disabled"
                            :style="inputStyle"
                            v-model="changedValue"
                            v-on:input="onChange(changedValue, name)"
                            @keyup="keyupListener($event,name)"
                            @keydown="keydownListener($event,name)"
                            @keypress="keypressEvt($event,name,isEXT ? 'number' : type)"
                            @paste="pasteEvt($event,name,isEXT ? 'number' : type)"
                            :placeholder="trans(placehold)"
                            :autocomplete="autocomplete"
                            :spellcheck="spellcheck"
                            :maxlength="max ? max : undefined"
                            :min="min !== '' ? min : undefined"
                            :step="step !== '' ? step : undefined"
                            :pattern="pattern ? pattern : null"
                            :ref="autofocus ? 'textField' : ''"
                    />
                    </div>

                    <!-- .error-block is the scroll-to-error JS hook (FormFieldTemplate watcher) -->
                    <span v-if="errorMessage" class="error-block block text-xs text-[#b91c1c] mt-1">{{errorMessage}}
                      <span v-if="!pattern">{{validationMessage ? '(' + validationMessage + ')' : ''}} </span></span>

                </template>
            </ValidationProvider>

        </template>

        <template v-if="showProgress" #progress>

          <!-- float-end AND ms-auto on purpose: FormFieldTemplate's label row is a
               plain block normally (float is what right-aligns the meter) but a flex
               container in inline-form mode, where floats are ignored on flex items
               and ms-auto is what pushes it over. Each mode uses one, ignores the other.
               Fixed width rather than a fraction of the field: keyed off `col-sm-12` it
               fell through to half the row for any Tailwind-classed caller, which made
               the bar wider than the label beside it. -->
          <div class="ms-auto w-[190px] max-w-[45%]">

            <text-with-progress :maxChars="recommendedChars" :selectedVal="changedValue" />
          </div>
        </template>


    </form-field-template>

</template>

<script type="text/javascript">

import FormFieldTemplate from "./FieldTemplate.vue";
import TextWithProgress from "./CharProgress.vue";

export default {
    name: "text-field",

    description: "text field component along with error block",

    props: {
        /**
         * the label that needs to be displayed
         * @type {String}
         */
        label: { type: String, required: true },

        /** lower bound and step of a `type="number"` input (spinner and arrow keys); empty leaves the browser default */
        min: { type: [Number, String], default: '' },

        step: { type: [Number, String], default: '' },

        /**
         * Hint regarding what the field is about (it will be shown as tooltip message)
         * @type {String}
         */
        hint: { type: String, default: "" }, //for tooltip message

        /**
         * selected value of the field.
         * list of already selected element ids that has to be displayed
         * @type {Number|Boolean}
         */

        value: { type: [String,null,Number], required: true },

        /**
         * the name of the state in parent class
         * @type {String}
         */
        name: { type: String, required: true },

        /**
         * Type of the text field. Available options : text, textarea, password, number
         * @type {String}
         */
        type: { type: String, default: "text" },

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
        onChange: { type: Function, Required: true },

        /**
         * classname of the form field. It can be used to give this component any bootstrap class or a custom class
         * whose css will be defined in parent class
         * @type {String}
         */
        classname: { type: String, default: "" },

        /**
         * Whether the given field is required or not.
         * If passed yes, an asterik will be displayed after the label
         * @type {Boolean}
         */
        required: { type: Boolean, default: false },

        length: {type: [Number,String], default: ''},

        keyupListener: { type: Function , default : ()=>{} },

        keydownListener: { type: Function , default : ()=>{} },

        keypressEvt: { type: Function ,  default : ()=>{} },

        pasteEvt: { type: Function ,  default : ()=>{} },

        /**
         * for show labels of the fields
         * @type {Object}
         */
        labelStyle:{type:Object},

        /**
         * for showing placeholder
         * @type {String}
         */
        placehold : { type: String, default : 'enter_a_value'},

        // the accessible name, when the placeholder is an example ("my_db") and so cannot be the name; empty keeps the placeholder-then-label fallback
        ariaLabel : { type: String, default : '' },

        /**
         * Id of the text field
         * @type {String|Number}
         */
        id : {type: [String,Number], default:'text-field'},

        disabled : { type : Boolean, default : false},

        columns : { type : [String, Number], default : ''},

        inputStyle : { type : Object, default : () => ({})},

        max : { type : [Number, String] , default : ''},

        rows : { type : [Number, String] , default : ''},

        cols : { type : [Number, String] , default : ''},

        inputClass : { type : String, default : ''},

        // if true, will show the word counter in textbox
        showWordLimit: { type: Boolean, default: false },

        isInlineForm: { type: Boolean, default: false },

        rules: { type: String, default: '' },

        /** 'off' for a field that renders its own suggestion list — the browser's autofill
         *  dropdown otherwise stacks on top of it (Elea's bot Label field). Default keeps
         *  every existing caller unchanged. */
        autocomplete: { type: String, default: 'on' },

        /**
         * A unit shown in a box before a single-line input (a currency code, "USD"), so the value reads as an amount.
         * @type {String}
         */
        prefix: { type: String, default: '' },

        /**
         * Browser spell checking for the single-line input. Left unset it follows the browser; pass false for
         * values that are not prose (file extensions, paths, codes) so they are not underlined as misspellings.
         * @type {Boolean}
         */
        spellcheck: { type: Boolean, default: undefined },

        pattern: { type: String, default: null },

        validationMessage: { type: String, default: '' },

        actionBtn: { type: Object, default: () => null },

        from : { type : String, default : '' },

        //FOR TOOLTIP POSITION
        tipRule : { type : [Number, Boolean], default : false },

        autofocus : { type : [Number, Boolean], default : false },

        isRequester: { type: Boolean, default : false },

        page : { type : String, default : '' },
	    
	      labelLength : { type : [Number, String], default : 500 },
	    
	    isEXT: { type : Boolean, default : false },

      defaultKey : { type : String, default : '' },

      for: { type: String, default: '' },

	    showWordLimitOnLabel: { type: Boolean, default: false },

      showProgress: { type : Boolean, default : false },

      recommendedChars: { type : Number, default : 60 },
    },
    data() {
        return {
            /**
             * The updated value in the text field
             * @type {String}
             */
            changedValue: this.value,

            showPassword:false,

            /* pending autofocus timer, cancelled on unmount -- see mounted() */
            focusTimer: null,
        };
    },

    beforeUnmount() {

        if (this.focusTimer) clearTimeout(this.focusTimer);
    },

    mounted() {

        this.changedValue = this.value;

        this.$nextTick(() => {

            if(this.autofocus && this.$refs.textField){

                /*
                    🔴 Re-read the ref INSIDE the timer, and guard it.

                    The check above happens now; the focus happens a tick later, and in
                    between the field can be gone -- a re-render of the form it sits in
                    (FormRenderer is keyed on the form instance, so choosing another form
                    replaces every field), a route change, a modal closing. `$refs` is then
                    null and this threw "Cannot read properties of null (reading 'focus')"
                    with nothing to catch it (reported 2026-09-12).

                    The timer is kept so it can be cancelled on unmount, which removes the
                    common case rather than only surviving it.
                */
                this.focusTimer = setTimeout(()=>{

                    this.$refs.textField?.focus();
                },1);
            }
        });
    },

  computed: {
    isUserNameOrEmail() {
      return this.defaultKey === 'user_name' || this.defaultKey === 'email' || this.type === 'email';
    },

    /**
     * What an email / user name field shows is lowercase. The class goes on the whole <input>, and text-transform reaches the placeholder
     * through it, so "Enter a value" showed as "enter a value" in these fields only. The placeholder keeps its own casing; the typed text
     * (already lowercased as it is entered) stays lowercase.
     */
    lowercaseClass() {
      return 'lowercase placeholder:normal-case';
    },

    /** shared input recipe (replaces Bootstrap's .form-control) — one place
     *  so all five input/textarea variants in this component stay identical */
    baseInputClass() {
      return 'w-full bg-white border border-[#d1d5dc] rounded-[4px] px-3 py-2 text-[13px] text-[#0a0a0a] outline-none transition-colors focus:border-sky-400 disabled:bg-[#f1f5f9] disabled:cursor-not-allowed placeholder:text-[#6b7280]';
    },

    inputClasses() {
      return [this.baseInputClass, this.inputClass, { [this.lowercaseClass]: this.isUserNameOrEmail }];
    }
  },

    /**A watcher metod has been added since at firt the changevalue is empty and fetch the data accordingly
     * we need a watcher to update it with new value
     * @type {String}
     */
    watch: {
        value(newVal) {
          if (this.id === 'seats' && newVal <= 0 && newVal !== '') { this.changedValue = 0; return; }
          // the parent handing back what was just typed: leave it alone
          if (String(newVal ?? '') === String(this.changedValue ?? '')) return;
          this.changedValue = this.type === 'password' || typeof newVal === 'number' ? newVal : this.decodeHtml(newVal);
        },

      changedValue(newVal) {
        if (this.isUserNameOrEmail) {
          const input = this.$refs.textField;
          if (input) {
            const start = input.selectionStart;
            const end = input.selectionEnd;
            this.changedValue = newVal?.toLowerCase();
            this.$nextTick(() => {
              input.setSelectionRange(start, end);
            });
          } else {
            this.changedValue = newVal?.toLowerCase();
          }
        }
      }
    },
    methods: {
        togglePassword() {
            this.showPassword = !this.showPassword;
        },

      handelTooltip(value){
          if(this.for === 'client-requester'){
            globalThis.emitter.emit('client-requester-tooltip', value);
          }
      },
    },

    components: {
      "text-with-progress" : TextWithProgress,
        "form-field-template": FormFieldTemplate,
    }
};
</script>

