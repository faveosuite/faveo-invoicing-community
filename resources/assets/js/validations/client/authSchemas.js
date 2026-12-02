import * as yup from 'yup'
import { __ } from '@/plugins/i18n'

// Mirrors the client-side rules used by the legacy blade auth forms.
export const NAME_RE     = /^[a-zA-Z][a-zA-Z' -]{0,98}$/
export const EMAIL_RE    = /^(?!.*\.\.)[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/
// Mirrors Laravel's Password::defaults() (AppServiceProvider): 8–64 chars, upper + lower, a number, a symbol.
export const STRONG_PASS = /^(?=.*\p{Lu})(?=.*\p{Ll})(?=.*\p{N})(?=.*[\p{Z}\p{S}\p{P}]).{8,64}$/u
const OTP_RE      = /^\d{6}$/

export const loginSchema = yup.object({
    login:    yup.string().trim().required(() => __('message.password_email')), // email or username
    password: yup.string().required(() => __('message.login_validation.password_required')),
})

const nameEmailMobile = {
    first_name: yup.string().trim()
        .required(() => __('message.login_validation.firstname_required'))
        .matches(NAME_RE, () => __('message.login_validation.firstname_regex')),
    last_name: yup.string().trim()
        .required(() => __('message.login_validation.lastname_required'))
        .matches(NAME_RE, () => __('message.login_validation.lastname_regex')),
    email: yup.string().trim()
        .required(() => __('message.error_email_address'))
        .matches(EMAIL_RE, () => __('message.contact_error_email')),
    mobile:  yup.string().trim().required(() => __('message.login_validation.mobile_required')),
}

// Sign-up asks only the essentials; company/address/country are collected later.
export const registerSchema = yup.object({
    ...nameEmailMobile,
    password: yup.string()
        .required(() => __('message.login_validation.password_required'))
        .matches(STRONG_PASS, () => __('message.password_requirements_not_met')),
    password_confirmation: yup.string()
        .required(() => __('message.login_validation.confirm_password_required'))
        .oneOf([yup.ref('password')], () => __('message.login_validation.confirm_password_equalto')),
})

// Social sign-up: same essentials as the register form, minus the password.
export const socialCompleteSchema = yup.object(nameEmailMobile)

export const forgotSchema = yup.object({
    email: yup.string().trim()
        .required(() => __('message.error_email_address'))
        .matches(EMAIL_RE, () => __('message.contact_error_email')),
})

export const resetSchema = yup.object({
    password: yup.string()
        .required(() => __('message.login_validation.password_required'))
        .matches(STRONG_PASS, () => __('message.password_requirements_not_met')),
    password_confirmation: yup.string()
        .required(() => __('message.login_validation.confirm_password_required'))
        .oneOf([yup.ref('password')], () => __('message.login_validation.confirm_password_equalto')),
})

export const otpSchema = yup.object({
    otp: yup.string()
        .required(() => __('message.otp_required'))
        .matches(OTP_RE, () => __('message.otp_must_be_6_digits')),
})

export const twoFaSchema = yup.object({
    code: yup.string()
        .required(() => __('message.otp_required'))
        .matches(OTP_RE, () => __('message.otp_must_be_6_digits')),
})

export const recoverySchema = yup.object({
    recovery_code: yup.string().trim().required(() => __('validation.please_enter_recovery_code')),
})

// Live password-requirement checklist (used by Register/Reset pages).
export const passwordChecks = (pwd = '') => ({
    length:  pwd.length >= 8 && pwd.length <= 64,
    lower:   /\p{Ll}/u.test(pwd),
    upper:   /\p{Lu}/u.test(pwd),
    number:  /\p{N}/u.test(pwd),
    special: /[\p{Z}\p{S}\p{P}]/u.test(pwd),
})

// Billing details after login. Mirrors AccountSetupController::store(); the lists are what the form offers.
const maxChars = max => () => __('message.max_chars', { max })
export const accountSetupSchema = ({ countries = [], states = [] } = {}) => yup.object({
    company: yup.string().trim()
        .required(() => __('message.login_validation.company_required'))
        .max(50, maxChars(50)),
    address: yup.string().trim()
        .required(() => __('message.login_validation.address_required'))
        .max(255, maxChars(255))
        .matches(/^[^<>]*$/, () => __('message.address_no_angle_brackets')),
    town: yup.string().nullable().max(100, maxChars(100)),
    zip:  yup.string().nullable().max(20, maxChars(20)),
    country: yup.string()
        .required(() => __('message.login_validation.country_required'))
        .oneOf(['', ...countries.map(c => c.code)], () => __('message.country_not_in_list')), // '' is left to required
    state: states.length
        ? yup.string().required(() => __('validation.profile_form.state.required_if'))
        : yup.string().nullable(),
})
