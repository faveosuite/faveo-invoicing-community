<?php

declare(strict_types=1);

namespace App\Services\Cloud;

use App\License\Models\License;
use App\Model\Cloud\CloudEvent;
use App\Model\Common\FaveoCloud;
use App\Model\Order\Order;
use App\Services\EntitlementService;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Billing → Faveo Cloud events, the Standard Webhooks way: every event goes into the outbox
 * (cloud_events) first, `cloud:events` sends what is due to ONE endpoint on cloud central, and
 * retries with growing gaps for 3 days. Each request carries.
 *
 *   webhook-id         the event id (the cloud skips ids it has seen)
 *   webhook-timestamp  unix seconds (the cloud refuses anything more than 5 minutes off)
 *   webhook-signature  "v1," + base64(HMAC-SHA256("id.timestamp.body")) with the secret of the
 *                      faveo_app_key third-party app — the key billing already uses for the cloud
 *
 * A license.updated event carries the license record signed with billing's Ed25519 key as
 * well, so the cloud's license client checks it on its own (License::accept()). Its data is
 * built when sent, so a late retry still delivers the newest record.
 */
class CloudEvents
{
    public const string LICENSE_UPDATED = 'license.updated';

    public const string LICENSE_SUSPENDED = 'license.suspended';

    public const string LICENSE_UNSUSPENDED = 'license.unsuspended';

    public const string PATH = '/billing/events';

    /** Seconds to wait after each failed try; the last gap repeats. */
    private const array BACKOFF = [60, 300, 1800, 7200, 18000, 36000];

    /** An event not accepted within this many hours is marked failed (an admin can resend it). */
    private const int GIVE_UP_HOURS = 72;

    public function __construct(private readonly ?Client $client = null)
    {
    }

    /**
     * A cloud license's rights changed. One pending license.updated per license is enough: its
     * data is built when sent.
     */
    public function licenseChanged(License $license): void
    {
        $tenant = $this->tenantOf($license);
        if ($tenant === null) {
            return;
        }

        if (! $this->pending([self::LICENSE_UPDATED], $license->id)) {
            $this->record(self::LICENSE_UPDATED, $tenant, ['license_id' => $license->id]);
        }
    }

    /**
     * A cloud license was suspended (status not 1) or made active again. Like license.updated, one
     * pending event per license whose type and data are read when sent: a suspend still retrying
     * can never land after a later unsuspend, and a resend never replays an old state.
     */
    public function statusChanged(License $license): void
    {
        $tenant = $this->tenantOf($license);
        if ($tenant !== null && ! $this->pending([self::LICENSE_SUSPENDED, self::LICENSE_UNSUSPENDED], $license->id)) {
            $this->record($this->statusType($license), $tenant, ['license_id' => $license->id, 'license_code' => $license->license_code]);
        }
    }

    /**
     * An event not yet tried, which will carry the change when sent. One already tried may have
     * reached the cloud (the answer timed out): its retry keeps its id, which the cloud can drop as
     * a duplicate, so a later change gets an event, and an id, of its own.
     *
     * @param  list<string>  $types
     */
    private function pending(array $types, int $licenseId): bool
    {
        return CloudEvent::whereIn('type', $types)->whereNull('sent_at')->whereNull('failed_at')->where('attempts', 0)
            ->where('payload->license_id', $licenseId)->exists();
    }

    private function statusType(License $license): string
    {
        return (int) $license->license_status === 1 ? self::LICENSE_UNSUSPENDED : self::LICENSE_SUSPENDED;
    }

    /** @param  array<string, mixed>  $payload */
    public function record(string $type, ?string $tenant, array $payload): CloudEvent
    {
        return CloudEvent::create(['type' => $type, 'tenant' => $tenant, 'payload' => $payload]);
    }

    /**
     * Sends every event that is due, oldest first. Returns how many the cloud accepted.
     * ponytail: 50 × the 10 s timeout stays inside the scheduler's 10-minute overlap lock; claim rows if this ever runs on several workers.
     */
    public function sendDue(int $limit = 50): int
    {
        $accepted = 0;
        CloudEvent::whereNull('sent_at')->whereNull('failed_at')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('created_at')->limit($limit)->get()
            ->each(function (CloudEvent $event) use (&$accepted): void {
                if ($this->send($event)) {
                    $accepted++;
                }
            });

        return $accepted;
    }

    /** One try. Accepted = the cloud answered 2xx; anything else schedules the next try. */
    public function send(CloudEvent $event): bool
    {
        $version = null;
        try {
            [$api, $secret] = $this->api();
            // Read before the record is built: a bump after this queues another send below.
            $version = $event->type === self::LICENSE_UPDATED ? License::whereKey((int) ($event->payload['license_id'] ?? 0))->value('version') : null;
            $data = $this->data($event);

            $body = json_encode([
                'id' => $event->id, 'type' => $event->type, 'tenant' => $event->tenant,
                'data' => $data, 'sent_at' => now()->toAtomString(),
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $timestamp = (string) time();

            $api->raw('POST', self::PATH, ['body' => $body, 'headers' => [
                'Content-Type' => 'application/json',
                'webhook-id' => $event->id,
                'webhook-timestamp' => $timestamp,
                'webhook-signature' => self::signature($event->id, $timestamp, $body, $secret),
            ]]);
        } catch (Throwable $e) {
            $this->failedTry($event, $e->getMessage());

            return false;
        }

        $event->update(['sent_at' => now(), 'attempts' => $event->attempts + 1, 'next_attempt_at' => null, 'last_error' => null]);

        // A change that committed while this was being sent found it still pending and queued
        // nothing: queue the newer record now.
        if ($event->type === self::LICENSE_UPDATED && $version !== null) {
            $license = License::find((int) $event->payload['license_id']);
            if ($license instanceof License && (int) $license->version > (int) $version) {
                $this->licenseChanged($license);
            }
        }

        return true;
    }

    /** @var array{0: CloudApi, 1: string}|null the cloud client and signing secret, loaded once per run */
    private ?array $api = null;

    /** @return array{0: CloudApi, 1: string} */
    private function api(): array
    {
        if ($this->api === null) {
            $api = new CloudApi($this->client ?? new Client(['timeout' => 10]), FaveoCloud::first());
            $secret = (string) $api->keys()->app_secret;
            if ($secret === '') {
                throw new RuntimeException('The faveo_app_key third-party app has no secret.');
            }
            $this->api = [$api, $secret];
        }

        return $this->api;
    }

    /** Standard Webhooks signature: "v1," + base64(HMAC-SHA256 of "id.timestamp.body"). */
    public static function signature(string $id, string $timestamp, string $body, string $secret): string
    {
        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $secret, binary: true));
    }

    /** A failed event goes back in the queue (admin "Resend"). */
    public function resend(CloudEvent $event): void
    {
        $event->update(['failed_at' => null, 'sent_at' => null, 'next_attempt_at' => now()]);
    }

    /**
     * Daily safety net: every cloud license gets its current status again, and every active one a
     * fresh license.updated, so an event that failed for good is put right. Sent rows older than
     * 30 days are deleted. Returns how many licenses were queued.
     */
    public function reconcile(): int
    {
        CloudEvent::whereNotNull('sent_at')->where('sent_at', '<', now()->subDays(30))->delete();

        // Licenses with an event already waiting, read once instead of once per license.
        $waiting = CloudEvent::whereNull('sent_at')->whereNull('failed_at')->get(['type', 'payload'])
            ->groupBy(fn (CloudEvent $e): string => $e->type === self::LICENSE_UPDATED ? 'record' : 'status')
            ->map(fn ($events) => $events->pluck('payload.license_id')->flip());

        $count = 0;
        License::whereIn('product_id', cloudPopupProducts())
            ->with('order.subscription')
            ->chunkById(500, function ($licenses) use (&$count, $waiting): void {
                foreach ($licenses as $license) {
                    $tenant = $this->tenantOf($license);
                    if ($tenant === null) {
                        continue;
                    }
                    if (! isset($waiting['status'][$license->id])) {
                        $this->record($this->statusType($license), $tenant, ['license_id' => $license->id, 'license_code' => $license->license_code]);
                    }
                    if ((int) $license->license_status === 1 && ! isset($waiting['record'][$license->id])) {
                        $this->record(self::LICENSE_UPDATED, $tenant, ['license_id' => $license->id]);
                    }
                    $count++;
                }
            });

        return $count;
    }

    /** @return array<string, mixed> */
    private function data(CloudEvent $event): array
    {
        $license = License::find((int) ($event->payload['license_id'] ?? 0));
        if ($event->type !== self::LICENSE_UPDATED) {
            if (! $license instanceof License) {
                return $event->payload; // an event queued before status events named the license
            }
            // The status as it is now, whatever it was when queued.
            $event->update(['type' => $this->statusType($license)]);

            return ['license_code' => $license->license_code];
        }

        if (! $license instanceof License) {
            throw new RuntimeException('The license is gone.');
        }
        $rootUrl = 'https://'.$event->tenant;

        return [
            'license_code' => $license->license_code,
            'product_id' => $license->product_id,
            'root_url' => $rootUrl,
            ...resolve(EntitlementService::class)->signedRecord($license, (string) $license->product_id, $license->license_code, $rootUrl),
        ];
    }

    private function failedTry(CloudEvent $event, string $error): void
    {
        $attempts = $event->attempts + 1;
        $giveUp = $event->created_at !== null && $event->created_at->copy()->addHours(self::GIVE_UP_HOURS)->isPast();

        $event->update([
            'attempts' => $attempts,
            'last_error' => mb_substr($error, 0, 2000),
            'failed_at' => $giveUp ? now() : null,
            'next_attempt_at' => $giveUp ? null : now()->addSeconds(self::BACKOFF[min($attempts, count(self::BACKOFF)) - 1]),
        ]);
    }

    /**
     * The cloud domain a cloud product's license runs, or null: not cloud, no tenant yet, its instance
     * was deleted, or its order was ended or replaced by an upgrade (the tenant runs on the new
     * order's license, and the old one's status must not reach it).
     */
    private function tenantOf(License $license): ?string
    {
        if (! in_array($license->product_id, array_map(intval(...), cloudPopupProducts()), strict: true)) {
            return null;
        }
        $order = $license->order;
        if (! $order instanceof Order || $order->order_status === 'Terminated' || $order->subscription?->is_deleted
            || DB::table('terminated_order_upgrade')->where('terminated_order_id', $order->id)->exists()) {
            return null;
        }
        $domain = (string) $order->installedDomains()->first();
        $domain = (string) (parse_url(str_contains($domain, '://') ? $domain : 'https://'.$domain, PHP_URL_HOST) ?? '');

        return $domain !== '' ? $domain : null;
    }
}
