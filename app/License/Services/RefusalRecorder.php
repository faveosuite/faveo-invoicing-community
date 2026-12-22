<?php

declare(strict_types=1);

namespace App\License\Services;

use App\License\Helpers\LicenseHelper;
use App\License\Helpers\LicenseValidator;
use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Models\LicenseReport;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;

/**
 * Keeps every refused license or update call with what is needed to see why: what the client
 * sent, what we have on record, and which of the two didn't fit. Shown under License Logs → Rejected.
 *
 * Signatures, hashes and product keys are never stored, only whether they matched.
 */
class RefusalRecorder
{
    public function __construct(private readonly LicenseValidator $validator)
    {
    }

    /**
     * @param  string  $case  the notification sent back, e.g. notification_invalid_domain
     * @param  bool  $updates  a version check or download (signed with the product key), not a license call
     */
    public function record(string $case, ?Product $product, ?License $license, ?ProductUpload $version = null, bool $updates = false): void
    {
        // Logging must never change the answer the client gets.
        rescue(fn () => $this->store(str_replace('notification_', '', $case), $product, $license, $version, $updates));
    }

    private function store(string $reason, ?Product $product, ?License $license, ?ProductUpload $version, bool $updates): void
    {
        $problems = $reason === 'unknown_error' ? $this->requestProblems($updates) : [];
        if ($problems !== []) {
            $reason = 'bad_request';
        }

        $code = $this->sent('license_code');
        // The code may exist and still be refused (another product, inactive): say whose it is.
        $license ??= $code === null ? null : License::where('license_code', $code)->first();
        $productId = $product->id ?? Product::whereKey((int) $this->sent('product_id'))->value('id');
        $ip = $this->validator->resolveIp(request());
        $domain = LicenseHelper::installationDomain($this->sent('root_url')) ?: null;

        $details = [
            'note' => $this->note($reason, $productId, $updates),
            'problems' => $problems,
            'sent' => $this->whatWasSent($ip),
            'expected' => $this->whatWeHave($license, $product, $version, $reason),
            'installations' => $this->installations($reason, $license, $productId, $ip, $domain),
        ];
        $values = [
            'details' => array_filter($details),
            'report_date_time' => now(),
            'user_id' => $license?->user_id,
        ];

        // A client retries all day: the same refusal is one row a day with a count, not hundreds.
        $same = LicenseReport::where([
            'reason' => $reason,
            'license_code' => $code ?? $license?->license_code,
            'product_id' => $productId,
            'ip' => $ip,
            'domain' => $domain,
        ])->where('created_at', '>=', today())->first();

        if ($same) {
            $same->update($values + ['attempts' => $same->attempts + 1]);

            return;
        }

        LicenseReport::create($values + [
            'reason' => $reason,
            'license_code' => $code ?? $license?->license_code,
            'product_id' => $productId,
            'ip' => $ip,
            'domain' => $domain,
            'report_text' => $reason,
            'report_system' => 0,
            'report_status' => 0,
        ]);
    }

    /** One request value as short text; null when it is missing or not a plain value. */
    private function sent(string $key): ?string
    {
        $value = request()->input($key);

        return is_scalar($value) && (string) $value !== '' ? mb_substr((string) $value, 0, 250) : null;
    }

    /** @return array<string, string> */
    private function whatWasSent(string $ip): array
    {
        $sent = ['endpoint' => request()->path()];
        foreach (['product_id', 'license_code', 'client_email', 'client_id', 'root_url', 'user_local_path', 'version_number'] as $key) {
            $sent[$key] = $this->sent($key);
        }

        return array_filter($sent + [
            'ip' => $ip,
            'real_ip' => request()->ip() === $ip ? null : request()->ip(), // is_cloud answers with the cloud's address
            'user_agent' => mb_substr((string) request()->userAgent(), 0, 250),
        ]);
    }

    /** @return array<string, mixed> */
    private function whatWeHave(?License $license, ?Product $product, ?ProductUpload $version, string $reason): array
    {
        $have = ['product' => $product?->name];
        if ($license instanceof License) {
            $have += [
                'license_product' => Product::whereKey($license->getOriginal('product_id'))->value('name'),
                'order_number' => $license->license_order_number,
                'license_status' => match ($license->license_status) {
                    1 => 'active', 2 => 'suspended', default => 'inactive',
                },
                'license_expire_date' => $license->license_expire_date,
                'license_domain' => $license->license_domain,
                'license_ip' => $license->license_ip,
                'license_limit' => $license->license_limit ?: null,
            ];
        }
        if (str_starts_with($reason, 'version_') && $product) {
            $have['latest_version'] = ProductUpload::where('product_id', $product->id)->active()->orderByDesc('id')->value('version');
        }
        if ($version instanceof ProductUpload) {
            $have += ['version_expire_date' => $version->version_expire_date, 'file' => $version->file];
        }

        return array_filter($have, fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * The installations that decided it: the one holding this place, or every one this license has.
     *
     * @return list<array<string, mixed>>
     */
    private function installations(string $reason, ?License $license, ?int $productId, string $ip, ?string $domain): array
    {
        $query = Installation::where('product_id', $productId);
        match ($reason) {
            'domain_in_use' => $query->where('installation_ip', $ip)->where('installation_domain', $domain),
            // The limit counts the customer's installs of this product as well as this code's.
            'license_limit' => $query->where(fn ($q) => $q->where('license_code', $license?->license_code)
                ->when($this->sent('client_id'), fn ($q, string $id) => $q->orWhere('user_id', $id))),
            'installation_blocked' => $query->where('license_code', $license?->license_code)->where('installation_domain', $domain)->where('installation_status', '!=', 1),
            'installation_not_found' => $query->where('license_code', $license?->license_code),
            default => $query->whereRaw('1 = 0'),
        };

        return array_values($query->orderByDesc('id')->limit(10)->with('license.user:id,email')->get()->map(fn (Installation $row): array => [
            'id' => $row->id,
            'order' => $row->license?->license_order_number,
            'customer' => $row->license?->user?->email,
            'domain' => $row->installation_domain,
            'ip' => $row->installation_ip,
            'license_code' => $row->license_code,
            'active' => (int) $row->installation_status === 1,
            'same_key' => $row->installation_hash === request()->input('installation_hash'),
        ])->all());
    }

    /**
     * Which required fields were missing or wrong (the checks in LicenseValidator, one by one).
     *
     * @return list<string>
     */
    private function requestProblems(bool $updates): array
    {
        $problems = ['product_id' => ! $this->validator->validateIntegerValue(request()->input('product_id'))];
        if ($updates) {
            foreach (['product_key', 'user_local_path', 'script_signature'] as $key) {
                $problems[$key] = $this->sent($key) === null;
            }

            return array_keys(array_filter($problems));
        }

        $url = $this->sent('root_url');
        $code = $this->sent('license_code');
        $email = $this->sent('client_email');

        return array_keys(array_filter($problems + [
            'root_url' => filter_var($url, FILTER_VALIDATE_URL) === false,
            'license_code' => $code === null && filter_var($email, FILTER_VALIDATE_EMAIL) === false,
            'installation_hash' => ! $this->validator->validateInstallationHash($this->sent('installation_hash'), $url, $email, $code),
        ]));
    }

    /** A closer cause than the reason itself, when one can be told apart (message.refusal_causes). */
    private function note(string $reason, ?int $productId, bool $updates): ?string
    {
        if ($reason === 'product_not_found') {
            return $productId && $updates ? 'wrong_product_key' : null;
        }
        if ($reason !== 'invalid_signature') {
            return null;
        }
        if (! @gethostbynamel(LicenseHelper::getRawDomain(url('/')))) {
            return 'own_dns';
        }

        // The signature holds the UTC day: one that fits a neighbouring day means the client's clock is off.
        foreach (['-1 day', '+1 day'] as $day) {
            if ($this->signatureFits(gmdate('Y-m-d', (int) strtotime($day)), $updates)) {
                return 'client_clock';
            }
        }

        return 'signature_mismatch';
    }

    private function signatureFits(string $day, bool $updates): bool
    {
        $productId = (string) $this->sent('product_id');

        return $updates
            ? $this->validator->verifyAfuScriptSignature($this->sent('script_signature'), $productId, $this->sent('product_key'), $day)
            : $this->validator->verifyScriptSignature($this->sent('license_signature'), $productId, $this->sent('root_url'), $this->sent('client_email'), $this->sent('license_code'), $day);
    }
}
