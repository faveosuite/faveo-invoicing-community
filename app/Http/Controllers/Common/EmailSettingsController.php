<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Http\Requests\Email\EmailSettingRequest;
use App\Model\Common\Setting;
use App\Services\EmailLayout;
use App\Services\Notifier;
use Config;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Throwable;

class EmailSettingsController extends Controller
{
    protected mixed $emailConfig = null;

    protected mixed $error = null;

    protected function checkSConnection(Setting $emailConfig): ?bool
    {
        try {
            $this->emailConfig = $emailConfig;
        } catch (Exception $exception) {
            $this->error = $exception;

            return false;
        }

        return null;
    }

    public function settingsEmail(Setting $settings): JsonResponse
    {
        try {
            $set = $settings->find(1);

            return successResponse('', $set);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function postSettingsEmail(EmailSettingRequest $request): JsonResponse
    {
        try {
            $emailSettings = $request->all();
            /** @var Setting $emailConfig */
            $emailConfig = Setting::firstOrFail();
            $this->emailConfig = $emailConfig;

            $this->emailConfig->fill($emailSettings);
            if (! $this->checkSendConnection($this->emailConfig)) {
                return errorResponse($this->errorhandler());
            }

            $this->emailConfig->sending_status = 1;
            $this->emailConfig->save();

            return successResponse(__('message.email_settings_saved'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Sends a test email (subject and message typed by the admin) right away, not queued, from the
     * saved sender address and settings, so the admin sees whether email works or the mail server's error.
     */
    public function sendTestEmail(Request $request): JsonResponse
    {
        $request->validate([
            'to' => ['required', 'email'],
            'subject' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string'],
        ]);
        $to = (string) $request->input('to');

        $from = (string) Setting::where('id', 1)->value('email');
        if ($from === '') {
            return errorResponse(__('message.test_email_save_first'));
        }

        try {
            (new PhpMailController)->mailing($from, $to, nl2br(e((string) $request->input('message'))), (string) $request->input('subject'));
        } catch (Throwable $throwable) {
            return errorResponse(__('message.test_email_failed', ['error' => $throwable->getMessage()]));
        }

        return successResponse(__('message.test_email_sent', ['email' => $to]));
    }

    public function getLayout(): JsonResponse
    {
        return successResponse('', Setting::firstOrFail()->only(['email_style', 'email_brand_color', 'email_footer_text', 'email_custom_layout']));
    }

    public function updateLayout(Request $request): JsonResponse
    {
        Setting::firstOrFail()->update($this->validateLayout($request));

        return successResponse(__('message.email_layout_saved'));
    }

    /** The layout as typed (not saved yet) around a sample message, for the settings page preview. */
    public function previewLayout(Request $request): JsonResponse
    {
        $setting = Setting::firstOrFail()->fill($this->validateLayout($request));
        $values = Notifier::commonValues($setting, 'Ann Lee', 'ann@example.com', firstName: 'Ann');

        return successResponse('', ['html' => EmailLayout::render(Notifier::fill(EmailLayout::sample(), $values), $values, false, $setting, __('message.email_layout_sample_title'))['html']]);
    }

    /** @return array{email_style: string, email_brand_color: string, email_footer_text: ?string, email_custom_layout: ?string} */
    private function validateLayout(Request $request): array
    {
        /** @var array{email_style: string, email_brand_color: string, email_footer_text: ?string, email_custom_layout: ?string} */
        return $request->validate([
            'email_style' => ['required', Rule::in(EmailLayout::STYLES)],
            'email_brand_color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'email_footer_text' => ['nullable', 'string', 'max:500'],
            // the custom style needs {{body}}, or every customer email would lose its message
            'email_custom_layout' => ['nullable', 'string', 'required_if:email_style,custom', function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                if ($request->input('email_style') === 'custom' && ! str_contains((string) $value, '{{body}}')) {
                    $fail(__('message.email_custom_layout_needs_body'));
                }
            }],
        ]);
    }

    /**
     * takes care of exception handling in this class.
     *
     *
     * NOTE: to make errors user friendly, more and more cases has to be added to it.
     *
     *
     * @return string returns formatted message
     */
    private function errorhandler(): string
    {
        return ($this->error instanceof Throwable) ? $this->error->getMessage() : (string) $this->error;
    }

    /**
     * checks send connection based on the mail driver.
     *
     *
     * @param  Setting  $emailConfig  emailConfig object
     */
    protected function checkSendConnection(Setting $emailConfig): bool
    {
        try {
            $this->emailConfig = $emailConfig;

            // if sending protocol is mail, no connection check is required
            if ($this->emailConfig->driver == 'mail') {
                return $this->checkMailConnection();
            }

            // set outgoing mail configuation to the passed one
            setServiceConfig($this->emailConfig);

            if ($this->emailConfig->driver == 'smtp') {
                return $this->checkSMTPConnection();
            }

            return $this->checkServices();
        } catch (Exception $exception) {
            $this->error = $exception;

            return false;
        }
    }

    /**
     * checks if php's mail function is enabled on current server.
     *
     * @return bool true if enabled else false
     */
    private function checkMailConnection(): bool
    {
        if (function_exists('mail')) {
            return true;
        }

        $this->error = __('message.php_mail_disabled');

        return false;
    }

    /**
     * Checks services status by raw sending mail and waiting for the response.
     */
    private function checkServices(): bool
    {
        try {
            $protocolName = $this->emailConfig->sending_protocol;

            // sending a text message. If no exception is thrown, connection is considered to be successful
            Mail::raw(__('message.email_connection_test_body', ['transport' => $protocolName]), function ($message): void {
                $message->to($this->emailConfig->email_address)
                    ->subject(__('message.email_connection_test_subject'));
            });

            return true;
        } catch (Exception $exception) {
            $this->error = $exception;

            return false;
        }
    }

    /**
     * Checks smtp connection stream. If an exception is found, it writes the exception method to $this->error
     * TO DO: it is not required to set email configuration before checking the stream in above method,
     * because it is in this method too.
     *
     * @return bool true if success else false
     */
    private function checkSMTPConnection(): bool
    {
        try {
            $transport = new EsmtpTransport(Config::get('mail.host'), Config::get('mail.port'));
            $transport->setUsername(Config::get('mail.username'));
            $transport->setPassword(Config::get('mail.password'));

            $transport->start();

            return true;
        } catch (Throwable $throwable) {
            $this->error = $throwable;

            return false;
        }
    }
}
