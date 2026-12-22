<template>
  <form-field-template :classname="classname" :label="lang(labelName)" :labelFor="name" :name="name" :hideLabel="hideLabel" :required="required">

        <div :dir="isRtlLayout ? 'rtl' : 'ltr'" class="intl-tel-input allow-dropdown separate-dial-code iti-sdc-3 telephone-input" :class="from === 'bot-builder' ? 'bot-builder' : ''">

          <!-- same input recipe as TextField's baseInputClass. `form-control` drew
               nothing here, so this field rendered as bare text next to the flag.
               intl-tel-input sets padding-inline-start inline to clear the flag,
               which wins over the px-3 below. -->
          <input class="telephone-input-field w-full rounded-[4px] border border-[#d1d5dc] bg-white px-3 py-2 text-[13px] text-[#0a0a0a] outline-none transition-colors placeholder:text-[#9ca3af] focus:border-sky-400 disabled:cursor-not-allowed disabled:bg-[#f1f5f9]"
                 ref="phoneInput" :class="{mob_align : isRtlLayout, 'has-error': showError}"
                 type="tel" v-model="changedValue" v-on:input="onChange(changedValue, name)" @keypress="isNumber" @paste="onPaste" :style="inputStyle" :id="name"/>

          <div v-if="showError" class="error-block is-danger mt-1 block text-xs text-[#b91c1c]">{{lang(errorMsg)}}</div>
        </div>
  </form-field-template>
</template>

<script type="text/javascript">

import intlTelInput from "intl-tel-input/intlTelInputWithUtils"
import { markRaw } from "vue";
import FormFieldTemplate from "./FieldTemplate.vue";
import {findObjectByKey} from "../../helpers/common";
import http from "@/plugins/axios";
import {getIntlTelInputLocale} from "../../helpers/intlTelInputLocale";

export default {
  name: 'PhoneWithCountryCode',
  data() {
    return {
      // Instance of intl-tel-input
      iti: {},

      // Changed value of the phone number input
      changedValue: this.value,

      // Default country code for the phone number input
      defaultCountryCode: 'auto',

      // Error message to display when the phone number is invalid
      errorMsg: '',

      // Flag to show or hide the error message
      showError: false,

      ShowField: true,

      // The first country is known; from then on a change is the user's
      ready: false

    };
  },
  components: {

    'form-field-template': FormFieldTemplate
  },

  props: {

    // Label name for the form field
    labelName: {type: String, default: 'mobile_number'},

    // Class name for the form field
    classname: {type: String, default: ''},

    // Value of the phone number input
    value: {type: [String, Number, null], required: true},

    // Name of the form field
    name: {type: String, required: true},

    // Function to call when the phone number input changes
    onChange: {type: Function, required: true},

    // ISO code of the country for the phone number input
    countryIso: {type: String, default: ''},

    // Country code for the phone number input
    countryCode: {type: [Number, String ,null], required: true},

    // Style object for the phone number input
    inputStyle: { type: Object, default: () => ({}) },

     /**
     * Default field type is FIXED_LINE_OR_MOBILE and field type can be one of the following like
     * FIXED_LINE, MOBILE, FIXED_LINE_OR_MOBILE, TOLL_FREE, PREMIUM_RATE, SHARED_COST, VOIP, PERSONAL_NUMBER, PAGER, UAN, VOICEMAIL
      **/

    fieldType: {type: String, default: 'FIXED_LINE_OR_MOBILE'},

    hideLabel: {type: Boolean, default: false},

    // Shows the required marker beside the label (validation itself stays with the page that owns the form)
    required: {type: Boolean, default: false},

    from : { type: String, default: '' },

    // Fallback country ISO2 when no countryIso/countryCode is set and GeoIP is unavailable.
    // Accepts any valid intl-tel-input ISO2 code (e.g. 'in', 'us').  Defaults to 'us'.
    defaultCountry: { type: String, default: 'auto' },
  },

  mounted() { //NOSONAR

    // Initialize the intl-tel-input instance
    const input = this.$refs.phoneInput;
    const lang = this.appLanguage;

    if(input) {
      let resolvedInitial = 'auto';
      if (this.countryIso) {
        resolvedInitial = this.countryIso;
      } else if (this.countryCode) {
        resolvedInitial = this.getIsoByCountryCode(this.countryCode);
      }

      const isAutoCountry = resolvedInitial === 'auto';

      // markRaw: the instance has #private fields, which throw when read through Vue's reactive proxy
      this.iti = markRaw(intlTelInput(input, {

        initialCountry: isAutoCountry ? '' : resolvedInitial,

        initialCountryLookup: isAutoCountry ? this.fetchGeoIpCountryCode : null,

        allowedNumberTypes: [this.fieldType],

        countrySelectorMode: 'DROPDOWN',

        separateDialCode: true,

        ...getIntlTelInputLocale(lang),

        showFlags: true,

        formatAsYouType: false,

        // the library otherwise re-displays a saved number as "95005 75755"; the digits-only
        // check in the value watcher then flags it "Invalid phone number" after the first keystroke
        numberDisplayFormat: 'E164',

        excludeCountries: ['ax'],

        placeholderNumberType: this.fieldType,

        customPlaceholder: (selectedCountryPlaceholder) => {

          return selectedCountryPlaceholder;
        },
      }));

      input.addEventListener('countrychange', this.updatePhone);
      this.iti.promise?.then(() => { this.ready = true; });

      // The geo lookup is async, so the country is only known once the instance settles
      if (isAutoCountry) {

        this.iti.promise.then(() => this.EmitIsoAndDailCodes());
      }
    }
  },

  watch: {
    // Watcher for the value prop to validate the phone number
    value(newVal) {

      this.changedValue = newVal;

      this.$nextTick(() => {
        if (!this.iti?.isValidNumber) return;
        // ensure newVal is a string
        const valStr = newVal == null ? '' : String(newVal);
        // true only if valStr contains one or more digits and nothing else
        const isDigitsOnly = /^\d+$/.test(valStr);
        // valid when empty or when it's digits-only and intl-tel-input says it's valid
        const isValid = valStr === '' || (isDigitsOnly && this.iti.isValidNumber());

        this.$emit('validPhoneNumber', this.name, isValid);
        this.showError = !isValid;
        this.errorMsg = isValid ? '' : 'invalid_phone_number';
      });
    }
  },

  updated(){
   this.ShowField = true
  },

  methods: {
    // Update the phone number input when the country changes
    updatePhone() {

      // Clear the number when the user picks another country, on the page that owns the form too:
      // else it saves the old number with the new country's code
      if(this.ShowField && this.ready && !this.pasting && this.changedValue){
        this.changedValue = '';
        // the picker sends an input event right after this one: the box must be empty by then
        this.$refs.phoneInput.value = '';
        this.onChange('', this.name);
      }
      this.EmitIsoAndDailCodes();
    },

    // Validate if the input is a number
    isNumber(evt) {
      evt = evt || window.event;
      let charCode = evt.which || evt.keyCode;
      if (charCode > 31 && (charCode < 48 || charCode > 57)) {
        evt.preventDefault();
      } else {
        return true;
      }
    },

    onPaste(evt) {
      let clipboardData = evt.clipboardData || window.clipboardData;
      let pastedData = clipboardData.getData('Text');

      evt.preventDefault();
      const cleanData = pastedData.replace(/\D/g, ''); // "(044) 2345-678" -> digits
      const input = evt.target;

      if (cleanData && /^\s*\+/.test(pastedData)) {
        // A whole international number: it picks the country, the box keeps the rest
        this.pasting = true;
        this.iti.setNumber(`+${cleanData}`);
        this.pasting = false;
        this.changedValue = input.value.replace(/\D/g, '');
        this.EmitIsoAndDailCodes();
        this.onChange(this.changedValue, this.name);
      } else if (cleanData) {
        const startPos = input.selectionStart;
        const endPos = input.selectionEnd;
        const originalValue = input.value;
        const newValue = originalValue.substring(0, startPos) + cleanData + originalValue.substring(endPos);
        this.changedValue = newValue;
        this.onChange(newValue, this.name);
        this.$nextTick(() => {
          input.setSelectionRange(startPos + cleanData.length, startPos + cleanData.length);
        });
      }
    },

    //Fetch the default country code based on the user's IP address — billing looks it up
    //(GET detect-country), so the visitor's IP goes to no third party from the browser.
    fetchGeoIpCountryCode() {
      // 'auto' is the geo-mode sentinel, not a real country — when the geo lookup
      // itself fails there is no geo answer to fall back to, so use a concrete 'us'.
      // An explicitly configured country (e.g. 'gb') is still honoured.
      const fallback = (this.defaultCountry && this.defaultCountry !== 'auto') ? this.defaultCountry : 'us';
      return http.get('/detect-country')
          .then(({ data }) => {
            const code = data?.data?.country?.code
            if (!code) throw new Error('unknown country')
            return code.toUpperCase()
          })
          .catch(() => fallback)
          .then(code => {
            this.defaultCountryCode = code;
            return code.toLowerCase();
          });
    },

    getIsoByCountryCode(countryCode) {
      const countryData = intlTelInput.getAllCountries();

      let country = findObjectByKey(countryData, 'dialCode', countryCode);

      return country ? country.iso2 : 'auto';
    },

    EmitIsoAndDailCodes(){
      // Emit the country code and ISO code when the country changes
      const selectedCountry = this.iti?.getSelectedCountry();
      if (!selectedCountry) return;

      this.$emit('countCode', selectedCountry.dialCode);
      this.$emit('countIso', selectedCountry.iso2);
    }
  },

  beforeUnmount() {

    // Destroy the intl-tel-input instance before the component is unmounted
    this.iti?.destroy();
    this.iti = null;
    this.ShowField = false;
  }
};
</script>

<style>

@import 'intl-tel-input/styles';

.iti--has-country-selector {
  width: 100% !important;
}

.telephone-input {
  width: 100%;
}

/* UNSCOPED and !important, so it paints the flag chip of EVERY phone field in the
   app (MobileField included). The literal #F2F2F2 therefore left a white chip in
   dark mode that no dark.css rule could outrank — the token themes it instead
   (light #f1f5f9, dark #2e3442). Keep the !important: the vendor's
   `.iti__selected-country { background: none }` ships in a chunk whose load order
   relative to this one is not guaranteed. */
.iti__selected-country {
  padding: 5px !important;
  background-color: var(--c-hover) !important;
  outline: none !important;
  border-radius: 5% !important;
}

.iti__selected-country-primary:hover {
  background-color: var(--c-hover) !important;
}

/* the list spans the whole field (left:0 from the vendor sheet, right:0 here) at the form's 13px text, instead of a fixed 270-355px box in the vendor's 16px with full-size flags */
.iti--inline-country-selector .iti__country-selector {
  --iti-flag-width: 16px;
  right: 0;
  max-width: none !important;
  min-width: 0 !important;
  font-size: 13px;
}

.iti--inline-country-selector .iti__country {
  padding-block: 6px;
}

.iti__search-input {
  font-size: 13px;
}

.iti .iti__selected-dial-code {
  margin-right: 4px;
}

/* the dial code inherited the page's 16px while the number beside it is 13px, so "+91" read as a heading next to the placeholder; match the input's text size */
.telephone-input .iti__selected-dial-code {
  font-size: 13px;
  line-height: 19.5px;
}

/* keep the vertical rhythm but preserve the plugin's 30px start / 28px end
   padding — those clear its own search icon and clear button. The previous
   blanket `padding: 12px 9px` overrode them, so the placeholder sat on top of
   the magnifier. Logical props so RTL works without the plugin's [dir] rule. */
.iti__search-input {
  padding-block: 12px 6px !important;
  padding-inline: 30px 28px !important;
}

.iti__arrow {
  margin-right: 5px !important;
}

.bot-builder .iti--inline-country-selector .iti__country-selector {
  bottom: 100% !important;
}
</style>