<?php

namespace App\Http\Controllers;

use App\License\Models\Installation;
use App\License\Models\License;
use App\License\Services\InstallationService;
use App\License\Services\LicenseService;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Model\Product\Subscription;
use App\Services\AgentCountService;
use App\Services\EntitlementService;
use Crypt;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

class BaseHomeController extends Controller
{
    public static function decryptByFaveoPrivateKey(string $encrypted): ?string
    {
        $encrypted = json_decode($encrypted);
        $sealed_data = $encrypted->seal;
        $envelope = $encrypted->envelope;
        $input = base64_decode((string) $sealed_data);
        $einput = base64_decode((string) $envelope);
        $path = storage_path('app'.DIRECTORY_SEPARATOR.'private.key');
        $key_content = file_get_contents($path);
        $private_key = openssl_get_privatekey((string) $key_content);
        $plaintext = null;
        if ($private_key !== false) {
            openssl_open($input, $plaintext, $einput, $private_key, 'RC4');
        }

        return $plaintext;
    }

    public function getTotalSales(): float|int
    {
        $invoice = new Invoice;
        $total = $invoice->pluck('grand_total')->all();

        return array_sum($total);
    }

    public function checkDomain(string $request_url): ?string
    {
        try {
            $order = new Order;
            $this_order = $order->where('domain', $request_url)->first();
            if (! $this_order) {
                return null;
            }

            return $this_order->domain;
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    /**
     * Returns the order number if it exists, '' otherwise (exact match — no LIKE wildcards from the client).
     */
    public function checkOrder(string $faveo_decrypted_order): string
    {
        return (string) Order::where('number', $faveo_decrypted_order)->value('number');
    }

    public function checkSerialKey(string $faveo_encrypted_key, string $order_number): ?string
    {
        try {
            $order = new Order;
            $this_order = $order->where('number', $order_number)->first();
            if (! $this_order) {
                return null;
            }

            if ($this_order->serial_key === License::currentCode($faveo_encrypted_key)) {
                return $this_order->serial_key;
            }

            return null;
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    public function verifyOrder(string $order_number, string $serial_key): ?Order
    {
        try {
            $order = new Order;

            return $order
                ->where('number', $order_number)
                    // ->where('serial_key', $serial_key)
                    // ->where('domain', $domain)
                ->first();
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    public function getDomain(string $url): string
    {
        $pieces = parse_url($url);
        $domain = $pieces['host'] ?? '';
        if (preg_match('/(?P<domain>[a-z0-9][a-z0-9\-]{1,63}\.[a-z\.]{2,6})$/i', $domain, $regs)) {
            return $regs['domain'];
        }

        return $domain;
    }

    /**
     * @return array<mixed>
     */
    public function verificationResult(string $order_number, string $serial_key): array
    {
        try {
            if ($order_number && $serial_key) {
                $order = $this->verifyOrder($order_number, $serial_key);
                if ($order instanceof Order) {
                    return ['status' => 'success', 'message' => 'this-is-a-valid-request',
                        'order_number' => $order_number, 'serial' => $serial_key, ];
                }

                return ['status' => 'fails', 'message' => 'this-is-an-invalid-request'];
            }

            return ['status' => 'fails', 'message' => 'this-is-an-invalid-request'];
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    /**
     * @return array<mixed>
     */
    public function checkUpdatesExpiry(Request $request): array
    {
        try {
            $orderId = $this->orderIdForUpdateCheck($request);
            if ($orderId) {
                /** @var Subscription $subscription */
                $subscription = Subscription::where('order_id', $orderId)->select('id', 'order_id', 'version', 'product_id', 'plan_id', 'ends_at', 'billing_status')->first();
                $data = $this->getData($subscription);
                if ($data !== null) {
                    return ['status' => 'success', 'message' => 'New version available', 'data' => $data];
                }
            }

            return ['status' => 'fails', 'message' => 'do-not-allow-auto-update'];
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return ['status' => 'fails', 'error' => __('message.sorry_something_wrong')];
        }
    }

    /**
     * The order an update check is about: by order number, else by license code.
     * An order number that matches nothing is not retried as a license code.
     */
    private function orderIdForUpdateCheck(Request $request): mixed
    {
        $orderNumber = $request->input('order_number');
        if ($orderNumber) {
            return Order::where('number', 'LIKE', $orderNumber)->value('id');
        }

        $licenseCode = $request->input('license_code');
        if (! $licenseCode) {
            return null;
        }

        return $this->orderForLicenseCode($licenseCode)?->id;
    }

    /**
     * serial_key is encrypted, so it can't be matched in SQL — go through the
     * licenses table (plain code + order number) instead of decrypting every order.
     */
    private function orderForLicenseCode(mixed $licenseCode): ?Order
    {
        if (! is_string($licenseCode) || $licenseCode === '') {
            return null;
        }

        $licenseCode = License::currentCode($licenseCode); // it may still have the code from before a change of agents
        $order = License::where('license_code', $licenseCode)->first()?->order;

        // Guard against a license row whose order number points at another order.
        return $order?->serial_key === $licenseCode ? $order : null;
    }

    /**
     * @return array<mixed>
     */
    public function getData(Subscription $subscription): ?array
    {
        $productName = Product::where('id', $subscription->product_id)->value('name');
        $plan = Plan::where('id', $subscription->plan_id)->value('name');
        $downloadsEnd = resolve(EntitlementService::class)->downloadsEndForSubscription($subscription);
        if ($downloadsEnd === null || $downloadsEnd->isFuture() || $subscription->inAutoRenewalGrace()) {
            return [
                'product' => $productName,
                'plan' => $plan,
                // Field names installed products read; the dates are the order's Updates and Support features.
                'update_ends' => $subscription->featureEnd('updates')?->toDateTimeString(),
                'version' => $subscription->version,
                'support_end' => $subscription->featureEnd('support')?->toDateTimeString(),
                'license_end' => $subscription->ends_at,
            ];
        }

        return null;
    }

    /**
     * @return array<mixed>
     */
    public function updateLatestVersion(Request $request): array
    {
        try {
            $url = $request->url;
            $ip = $this->getUserIP();
            if ($url) {
                $url = getRootUrl($url.'/', 1, 1, 0, 1);
            }

            $licenseCode = $request->input('licenseCode');
            $order = $this->orderForLicenseCode($licenseCode);
            if ($order instanceof Order) {
                $licenseCode = $order->serial_key; // the code the installations are under now
                if ($url) {
                    // This site's own row: other sites on the server and the plugins run their own versions
                    Installation::where('license_code', $licenseCode)
                        ->where('product_id', $order->getRawOriginal('product'))
                        ->where('installation_domain', $url)
                        ->where('installation_ip', $ip)
                        ->update([
                            'installation_path' => $url,
                            'version' => $request->input('version'),
                            'last_check_in' => now(),
                        ]);

                    $existingVersion = Subscription::where('order_id', $order->id)->value('version');
                    if ($existingVersion && $existingVersion < $request->input('version')) {
                        $existingVersion = $request->input('version');
                    }

                    resolve(InstallationService::class)->updateLogs([
                        'license_code' => $licenseCode, 'root_url' => $url,
                        'version_number' => $request->input('version'), 'installation_ip' => $ip,
                    ]);
                    Subscription::where('order_id', $order->id)->update(['version' => $existingVersion, 'version_updated_at' => (string) Date::now()]);

                    return ['status' => 'success', 'message' => 'version-updated-successfully'];
                }

                // Older clients that don't send URL: update version on all installations for this license
                Installation::where('license_code', $licenseCode)
                    ->where('product_id', $order->getRawOriginal('product'))
                    ->update(['version' => $request->input('version')]);
                $existingVersion = Subscription::where('order_id', $order->id)->value('version');
                if ($existingVersion && $request->input('version') > $existingVersion) {
                    Subscription::where('order_id', $order->id)->update(['version' => $request->input('version')]);
                }

                return ['status' => 'success', 'message' => 'version-updated-successfully'];
            }

            return ['status' => 'fails', 'message' => 'version-not updated'];
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return ['status' => 'fails', 'error' => __('message.sorry_something_wrong')];
        }
    }

    public function getUserIP(): ?string
    {
        $client = @\Illuminate\Support\Facades\Request::server('HTTP_CLIENT_IP');
        $forward = @\Illuminate\Support\Facades\Request::server('HTTP_X_FORWARDED_FOR');
        $remote = \Illuminate\Support\Facades\Request::server('REMOTE_ADDR');

        if (filter_var($client, FILTER_VALIDATE_IP)) {
            $ip = $client;
        } elseif (filter_var($forward, FILTER_VALIDATE_IP)) {
            $ip = $forward;
        } else {
            $ip = $remote;
        }

        return is_string($ip) ? $ip : null;
    }

    /**
     * Old clients whose license code doesn't end in digits ask for one that does. The agents come
     * from the order, whatever product name the request carries.
     */
    public function updateLicenseCode(Request $request, LicenseService $licenseService): ?JsonResponse
    {
        try {
            $order = $this->orderForLicenseCode($request->input('licenseCode'));

            if ($order instanceof Order) {// If the license code that is sent in the request exists in billing
                $licCode = (string) $order->serial_key;
                $serial_key = substr($licCode, 0, 12).$this->agentDigits($order, $licCode); // The new License Code
                $licExpiry = $this->getLicenseExpiryDate($order);
                DB::transaction(function () use ($order, $licenseService, $licCode, $serial_key, $licExpiry): void {
                    // Delete the installations for the current license so that no Faveo installation exists on the user domain/IP path and the install slots are freed
                    resolve(InstallationService::class)->deleteByLicenseCode($licCode, keepBlocked: true);

                    // Rename the existing license row rather than adding a second one,
                    // which left the old code active alongside the new.
                    $licenseService->updateLicenseCode($licCode, $serial_key);
                    $ipAndDomain = LicenseService::parseIpAndDomain($order->domain ?? '');
                    $licenseService->update((int) $licenseService->findByCode($serial_key)?->id, [
                        'license_domain' => $ipAndDomain['domain'],
                        'license_ip' => $ipAndDomain['ip'],
                        'license_require_domain' => $ipAndDomain['requireDomain'],
                        'license_expire_date' => ($licExpiry != '') ? Date::parse($licExpiry)->toDateString() : null,
                    ]);
                    // Update the old license code with new one in billing.
                    $order->serial_key = Crypt::encrypt($serial_key);
                    $order->save();
                });

                // send the newly updated license code in response
                return response()->json(['status' => 'success', 'updatedLicenseCode' => $serial_key]);
            }
        } catch (Exception $exception) {
            \Logger::exception($exception);
            $result = ['status' => 'fails', 'error' => __('message.sorry_something_wrong')];

            return response()->json($result);
        }

        return null;
    }

    /** The last four digits of the order's license code: its agents, 0000 = unlimited. */
    private function agentDigits(Order $order, string $licenseCode): string
    {
        $agents = resolve(AgentCountService::class)->total($order);
        $current = substr($licenseCode, -4);
        if ($agents < 1 && ctype_digit($current)) {
            return $current; // no count to write: the digits it has stay
        }
        if ($agents < 0 || $agents > 9999 || ! $order->subscription) {
            throw new Exception(sprintf('No agent count for the license of order %d', $order->id));
        }

        return sprintf('%04d', $agents); // a plan without agents, or with unlimited ones, is 0000
    }

    public function getLicenseExpiryDate(Order $existingLicense): Carbon|string
    {
        $licenseDate = Date::parse(Subscription::where('order_id', $existingLicense->id)->value('ends_at'));
        if (strtotime($licenseDate) < 0) {
            return '';
        }

        return $licenseDate;
    }
}
