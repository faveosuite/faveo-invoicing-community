<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Model\Payment\GatewayEvent;
use App\Services\Payment\WebhookInbox;
use Illuminate\Console\Command;
use Throwable;

class ReplayGatewayEvents extends Command
{
    protected $signature = 'payments:replay {id? : gateway_events id} {--failed : every unprocessed event older than 5 minutes}';

    protected $description = 'Process stored payment webhook events again';

    public function handle(WebhookInbox $inbox): int
    {
        $query = GatewayEvent::query()->whereNull('processed_at')->whereNotNull('payload');
        if ($this->argument('id') !== null) {
            $query->whereKey((int) $this->argument('id'));
        } elseif ($this->option('failed')) {
            $query->where('received_at', '<', now()->subMinutes(5));
        } else {
            $this->error('Pass an event id or --failed.');

            return self::FAILURE;
        }

        $failed = 0;
        foreach ($query->orderBy('id')->get() as $event) {
            try {
                $inbox->process($event);
            } catch (Throwable $e) {
                $failed++;
                $this->warn("Event {$event->id} failed: {$e->getMessage()}");
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
