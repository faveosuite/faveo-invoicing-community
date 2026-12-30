<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Jobs\SendEmail;
use App\Model\Common\Setting;
use App\Model\Mailjob\FaveoQueue;
use App\Model\Mailjob\QueueService;
use App\Services\EmailLayout;
use App\Services\Notifier;
use App\Traits\QueueTrait;
use Config;
use DB;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Message;
use Illuminate\Support\HtmlString;
use Log;
use Logger;
use Mail;
use RuntimeException;
use Throwable;

class PhpMailController extends Controller
{
    // Mark billing mail as automated and request that recipients suppress automated replies.
    private const array AUTOMATED_MAIL_HEADERS = [
        'Auto-Submitted' => 'auto-generated',
        'X-Auto-Response-Suppress' => 'All',
    ];

    protected CommonMailer $commonMailer;

    public function __construct()
    {
        $this->commonMailer = new CommonMailer;
    }

    /**
     * Queue the email after the current database transaction commits.
     *
     * @param  array<string, mixed>  $replace
     * @param  list<string|array{address: string, name?: string}>  $bcc
     * @param  list<string|array{address: string, name?: string}>  $cc
     * @param  list<string|array{path: string, options?: array<string, mixed>}>  $attach
     */
    public function sendEmail(
        string $from,
        string $to,
        string $content,
        string $subject,
        string $category,
        array $replace = [],
        array $bcc = [],
        string $fromName = '',
        string $toName = '',
        array $cc = [],
        array $attach = [],
        bool $toAdmin = false
    ): void {
        // The logger may return null. The job can still run without a log row.
        /** @var Model|null $logIdentifier */
        $logIdentifier = Logger::logMailByCategory(
            $from,
            $to,
            $cc,
            $bcc,
            $subject,
            Notifier::fill($content, $replace),
            $category
        );

        $job = new SendEmail(
            $from,
            $to,
            $content,
            $subject,
            $replace,
            $bcc,
            $fromName,
            $toName,
            $cc,
            $attach,
            $logIdentifier?->id,
            $toAdmin
        );
        // Only this job goes to the admin-chosen queue; the app's default queue is left alone.
        $job->onConnection($this->getActiveQueue()->driver);

        $logIdentifier?->update(['job_payload' => (new QueueTrait)->getPayloadData($job)]); // MailLog encrypts it

        // Runs after the caller's transaction, outside Notifier's try: on a sync queue a mail error
        // would otherwise surface in whatever committed (a password reset, a payment).
        DB::afterCommit(static function () use ($job): void {
            try {
                dispatch($job);
            } catch (Throwable $throwable) {
                Logger::exception($throwable);
            }
        });
    }

    /** @return object{driver: string, config: array<string, mixed>} */
    private function getActiveQueue(): object
    {
        return persistentCache('queue_configuration', static function (): object {
            $activeQueue = QueueService::query()->where('status', 1)->first();

            if ($activeQueue === null) {
                return (object) [
                    'driver' => 'database',
                    'config' => [
                        'driver' => 'database',
                        'table' => 'jobs',
                        'queue' => 'default',
                        'expire' => 60,
                    ],
                ];
            }

            return (object) [
                'driver' => $activeQueue->short_name,
                'config' => FaveoQueue::query()
                    ->where('service_id', $activeQueue->id)
                    ->pluck('value', 'key')
                    ->toArray(),
            ];
        });
    }

    /**
     * Send one email immediately, applying the template replacements and optional Reply-To.
     *
     * @param  array<string, mixed>  $replace
     * @param  list<string|array{address: string, name?: string}>  $bcc
     * @param  list<string|array{address: string, name?: string}>  $cc
     * @param  list<string|array{path: string, options?: array<string, mixed>}>  $attach
     */
    public function mailing(
        string $from,
        string $to,
        string $content,
        string $subject,
        array $replace = [],
        array $bcc = [],
        string $fromName = '',
        string $toName = '',
        array $cc = [],
        array $attach = [],
        int $logIdentifier = 0,
        bool $toAdmin = false
    ): string {
        try {
            $setting = Setting::firstOrFail();
            $mailConfig = $this->setMailConfig($setting);

            if ($mailConfig !== true && $mailConfig !== null) {
                throw new RuntimeException('Invalid mail configuration.');
            }

            $fromName = $fromName ?: (string) $setting->from_name;
            $replyTo = filter_var($replace['reply_email'] ?? null, FILTER_VALIDATE_EMAIL) ?: null;

            $this->sendMailMessage(
                $from,
                $to,
                $subject,
                EmailLayout::render(Notifier::fill($content, $replace), $replace, $toAdmin, $setting, $subject),
                $fromName,
                $replyTo,
                $toName,
                $cc,
                $bcc,
                $attach
            );
        } catch (Exception $exception) {
            rescue(static fn () => Logger::outgoingMailFailed($logIdentifier, $exception));

            throw $exception;
        }

        // A status update can fail after the mailer has already sent the message.
        rescue(static fn () => Logger::outgoingMailSent($logIdentifier));

        return 'success';
    }

    /** @return bool|string|null true: SMTP transport set; null: service driver configured; string: the error */
    public function setMailConfig(object $settings): bool|string|null
    {
        $driver = $settings->driver; // @phpstan-ignore property.notFound

        switch ($driver) {
            case 'smtp':
                $config = [
                    'host' => $settings->host, // @phpstan-ignore property.notFound
                    'port' => $settings->port, // @phpstan-ignore property.notFound
                    'security' => $settings->encryption, // @phpstan-ignore property.notFound
                    'username' => $settings->email, // @phpstan-ignore property.notFound
                    'password' => $settings->password, // @phpstan-ignore property.notFound
                ];
                break;

            case 'send_mail':
                $config = [
                    'host' => Config::get('mail.host'),
                    'port' => Config::get('mail.port'),
                    'security' => Config::get('mail.encryption'),
                    'username' => Config::get('mail.username'),
                    'password' => Config::get('mail.password'),
                ];
                break;

            default:
                setServiceConfig($settings);

                return null;
        }

        if ($this->commonMailer->setSmtpDriver($config) !== true) {
            // never the config itself: it holds the password
            Log::warning('Invalid mail configuration.', ['driver' => $driver]);

            return 'invalid mail configuration';
        }

        return true;
    }

    /**
     * @param  array{html: string, text: string}  $content
     * @param  list<string|array{address: string, name?: string}>  $cc
     * @param  list<string|array{address: string, name?: string}>  $bcc
     * @param  list<string|array{path: string, options?: array<string, mixed>}>  $attach
     */
    protected function sendMailMessage(
        string $from,
        string $to,
        string $subject,
        array $content,
        string $fromName,
        ?string $replyTo,
        string $toName,
        array $cc,
        array $bcc,
        array $attach
    ): void {
        Mail::send(['html' => new HtmlString($content['html']), 'raw' => $content['text']], [], function (Message $message) use (
            $from, $to, $subject, $fromName, $replyTo, $toName, $cc, $bcc, $attach
        ): void {
            $message->from($from, $fromName);
            $message->to($to, $toName)->subject($subject);

            $this->addRecipients($message, $cc, 'cc');
            $this->addRecipients($message, $bcc, 'bcc');
            $this->addAttachments($message, $attach);

            $headers = $message->getSymfonyMessage()->getHeaders();
            foreach (self::AUTOMATED_MAIL_HEADERS as $name => $value) {
                $headers->addTextHeader($name, $value);
            }

            if ($replyTo !== null) {
                $message->replyTo($replyTo, $fromName);
            }
        });
    }

    /**
     * @param  list<string|array{address: string, name?: string}>  $recipients
     * @param  'cc'|'bcc'  $method
     */
    private function addRecipients(Message $message, array $recipients, string $method): void
    {
        foreach ($recipients as $address) {
            if (is_array($address)) {
                $message->{$method}($address['address'], $address['name'] ?? null);
            } else {
                $message->{$method}($address);
            }
        }
    }

    /** @param  list<string|array{path: string, options?: array<string, mixed>}>  $attach */
    protected function addAttachments(Message $message, array $attach): void
    {
        foreach ($attach as $file) {
            if (is_array($file)) {
                $message->attach($file['path'], $file['options'] ?? []);
            } else {
                $message->attach($file);
            }
        }
    }
}
