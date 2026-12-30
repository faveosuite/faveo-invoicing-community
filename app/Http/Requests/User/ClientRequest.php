<?php

namespace App\Http\Requests\User;

use App\Http\Requests\Request;
use App\Rules\PhoneNumber;
use App\Services\Helpdesk\HelpdeskScopes;
use App\Traits\RequestJsonValidation;
use Override;

class ClientRequest extends Request
{
    use RequestJsonValidation;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<mixed>
     */
    public function rules(): array
    {
        switch ($this->method()) {
            case 'POST':
                return [
                    'first_name' => ['required'],
                    'last_name' => ['required'],
                    'company' => ['required'],
                    'email' => ['required', 'email', 'unique:users', 'unique:users,user_name', 'unique:settings,email', 'unique:settings,company_email'],
                    'address' => ['required'],
                    'mobile' => ['required', new PhoneNumber($this->mobile_country_iso)],
                    'country' => ['required', 'exists:countries,country_code_char2'],
                    'timezone_id' => ['required'],
                    'user_name' => ['unique:users,user_name', 'unique:users,email', 'unique:settings,email', 'unique:settings,company_email'],
                    'zip' => ['regex:/^[a-zA-Z0-9]+$/'],
                    // A Helpdesk connection (scoped token) creates clients only, never staff accounts.
                    'role' => ['required', HelpdeskScopes::isRestricted($this) ? 'in:user' : 'in:user,admin'],
                    'position' => ['prohibited_if:role,user'],
                    'microsoft_teams_id' => ['nullable', 'string', 'max:255'],
                ];

            case 'PATCH':
                $id = $this->segment(2);

                return [
                    'first_name' => ['required'],
                    'last_name' => ['required'],
                    'email' => 'required|email|unique:users,email,'.$this->getSegmentFromEnd().',id|unique:users,user_name,'.$this->getSegmentFromEnd().',id|unique:settings,email|unique:settings,company_email',
                    'company' => ['required'],
                    'address' => ['required'],
                    'mobile' => ['required', new PhoneNumber($this->mobile_country_iso)],
                    'timezone_id' => ['required'],
                    'user_name' => 'unique:users,user_name,'.$id.'|unique:users,email,'.$id.'|unique:settings,email|unique:settings,company_email',
                    'zip' => ['regex:/^[a-zA-Z0-9]+$/'],
                    'role' => ['required', 'in:user,admin'],
                    'position' => ['prohibited_if:role,user'],
                    'microsoft_teams_id' => ['nullable', 'string', 'max:255'],
                ];

            default:
                return [];
        }
    }

    #[Override]
    public function messages()
    {
        return [
            'first_name.required' => __('validation.users.first_name.required'),
            'last_name.required' => __('validation.users.last_name.required'),
            'company.required' => __('validation.users.company.required'),
            'email.required' => __('validation.users.email.required'),
            'email.email' => __('validation.users.email.email'),
            'email.unique' => __('validation.users.email.unique'),
            'address.required' => __('validation.users.address.required'),
            'mobile.required' => __('validation.users.mobile.required'),
            'country.required' => __('validation.users.country.required'),
            'country.exists' => __('validation.users.country.exists'),
            'state.required_if' => __('validation.users.state.required_if'),
            'timezone_id.required' => __('validation.users.timezone_id.required'),
            'role.required' => __('validation.users.role.required'),
            'role.in' => HelpdeskScopes::isRestricted($this) ? __('helpdesk.connection_creates_clients_only') : __('validation.users.role.required'),
            'user_name.required' => __('validation.users.user_name.required'),
            'user_name.unique' => __('validation.users.user_name.unique'),
            'zip.regex' => __('validation.users.zip.regex'),
            'position.prohibited_if' => __('message.user_position_prohibited_if'),
        ];
    }

    private function getSegmentFromEnd(mixed $position_from_end = 1): mixed
    {
        $segments = $this->segments();

        return $segments[count($segments) - $position_from_end];
    }
}
