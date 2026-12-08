<?php

namespace App\Jobs;

use App\BillingLog\Model\MailLog;
use App\Http\Controllers\Common\PhpMailController;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class SendEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * Exponential backoff with proportional jitter (25% of base) for transient
     * SMTP failures. Proportional jitter gives consistent spread at every delay
     * level — fixed jitter clusters retries at longer intervals.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return array_map(
            fn (int $base): int => $base + random_int(0, (int) ($base * 0.25)),
            [30, 60, 120, 300, 600]
        );
    }

    /**
     * @param  array<string, mixed>  $replace
     * @param  list<string|array{address: string, name?: string}>  $bcc
     * @param  list<string|array{address: string, name?: string}>  $cc
     * @param  list<string|array{path: string, options?: array<string, mixed>}>  $attach
     */
    public function __construct(
        protected string $from,
        protected string $to,
        protected string $content,
        protected string $subject,
        protected array $replace = [],
        protected array $bcc = [],
        protected string $fromName = '',
        protected string $toName = '',
        protected array $cc = [],
        protected array $attach = [],
        protected ?int $logIdentifier = null,
        protected bool $toAdmin = false,
    ) {
    }

    /**
     * Execute the job.
     */
    public function handle(PhpMailController $phpMailController): void
    {
        if (MailLog::whereId($this->logIdentifier)->value('status') == 'sent') {
            $this->job?->delete();

            return;
        }

        try {
            $phpMailController->mailing(
                $this->from,
                $this->to,
                $this->content,
                $this->subject,
                $this->replace,
                $this->bcc,
                $this->fromName,
                $this->toName,
                $this->cc,
                $this->attach,
                $this->logIdentifier ?? 0,
                $this->toAdmin,
            );
        } catch (TransportExceptionInterface $e) {
            // A 5xx reply is final (no such mailbox, sender rejected): retrying only repeats it.
            if ($e->getCode() >= 500 && $e->getCode() < 600) {
                $this->fail($e);

                return;
            }

            throw $e;
        }
    }
}
