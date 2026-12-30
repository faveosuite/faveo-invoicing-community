<?php

namespace App\Http\Controllers\Order;

use App\Http\Controllers\Tenancy\CloudExtraActivities;
use App\Http\Controllers\Tenancy\TenantController;
use App\Http\Requests\InvoiceRequest;
use App\Jobs\ReportExport;
use App\Model\Cart\CartItem;
use App\Model\Common\FaveoCloud;
use App\Model\Common\Setting;
use App\Model\Mailjob\QueueService;
use App\Model\Order\Invoice;
use App\Model\Order\InvoiceItem;
use App\Model\Order\InvoiceTaxLine;
use App\Model\Order\Order;
use App\Model\Order\OrderInvoiceRelation;
use App\Model\Order\Payment;
use App\Model\Payment\Currency;
use App\Model\Payment\Plan;
use App\Model\Payment\Promotion;
use App\Model\Payment\Tax;
use App\Model\Payment\TaxByState;
use App\Model\Payment\TaxOption;
use App\Model\Product\CloudProducts;
use App\Model\Product\Price;
use App\Model\Product\Product;
use App\Services\EntitlementService;
use App\Services\Notifier;
use App\Services\Payment\ProcessingFee;
use App\Traits\CoupCodeAndInvoiceSearch;
use App\Traits\PaymentsAndInvoices;
use App\Traits\TaxCalculation;
use App\User;
use Auth;
use Exception;
use GuzzleHttp\Client;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Logger;
use Session;
use Spatie\LaravelPdf\Enums\Format;
use Spatie\LaravelPdf\Facades\Pdf;
use Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class InvoiceController extends TaxRatesAndCodeExpiryController
{
    use CoupCodeAndInvoiceSearch;
    use PaymentsAndInvoices;
    use TaxCalculation;

    private const PARTIALLY_PAID = 'partially paid';

    /**
     * @var Invoice
     */
    public $invoice;

    /**
     * @var InvoiceItem
     */
    public $invoiceItem;

    /**
     * @var User
     */
    public $user;

    /**
     * @var Setting
     */
    public $setting;

    /**
     * @var Payment
     */
    public $payment;

    /**
     * @var Product
     */
    public $product;

    /**
     * @var Price
     */
    public $price;

    /**
     * @var Promotion
     */
    public $promotion;

    /**
     * @var Currency
     */
    public $currency;

    /**
     * @var Tax
     */
    public $tax;

    /**
     * @var TaxOption
     */
    public $tax_option;

    /**
     * @var Order
     */
    public $order;

    public function __construct()
    {
        $invoice = new Invoice;
        $this->invoice = $invoice;

        $invoiceItem = new InvoiceItem;
        $this->invoiceItem = $invoiceItem;

        $user = new User;
        $this->user = $user;

        $seting = new Setting;
        $this->setting = $seting;

        $payment = new Payment;
        $this->payment = $payment;

        $product = new Product;
        $this->product = $product;

        $price = new Price;
        $this->price = $price;

        $promotion = new Promotion;
        $this->promotion = $promotion;

        $currency = new Currency;
        $this->currency = $currency;

        $tax = new Tax;
        $this->tax = $tax;

        $tax_option = new TaxOption;
        $this->tax_option = $tax_option;

        $order = new Order;
        $this->order = $order;

        $tax_by_state = new TaxByState;
        $this->tax_by_state = new $tax_by_state; // @phpstan-ignore property.notFound
    }

    public function getInvoices(Request $request): JsonResponse
    {
        try {
            $searchQuery = $request->input('search-query', '');
            $sortOrder = $request->input('sort-order', 'desc');
            $sortField = $request->input('sort-field', 'created_at');
            $limit = $request->input('limit', 10);

            $allowedSorts = ['created_at', 'number', 'grand_total', 'status', 'user', 'email', 'mobile', 'country'];
            if (! in_array($sortField, $allowedSorts, strict: true)) {
                $sortField = 'created_at';
            }

            $query = $this->advanceSearch($request);

            $invoice = $query->withCount('orderRelation')->when($searchQuery, function ($query, $search): void {
                $statusMapping = [
                    'paid' => 'success',
                    'unpaid' => 'pending',
                    self::PARTIALLY_PAID => self::PARTIALLY_PAID,
                    'partially' => self::PARTIALLY_PAID,
                ];

                $status = array_key_exists($search, $statusMapping) ? $statusMapping[$search] : $search;
                $query->where(function (Builder $q) use ($search, $status): void {
                    $q->whereHas('user', function (Builder $q2) use ($search): void {
                        $q2->whereRaw('CONCAT(first_name, " ", last_name) LIKE ?', [likePattern($search)])
                            ->orWhere('email', 'like', likePattern($search))
                            ->orWhere('mobile', 'like', likePattern($search))
                            ->orWhere('country', 'like', likePattern($search));
                    })
                        ->orWhereHas('invoiceItem', function (Builder $q2) use ($search): void {
                            $q2->where('product_name', 'like', likePattern($search));
                        })
                        ->orWhere('number', 'like', likePattern($search))
                        ->orWhere('status', 'like', likePattern($status))
                        ->orWhere('currency', 'like', likePattern($search))
                        ->orWhere('grand_total', 'like', likePattern($search));
                });
            });

            // user/email/mobile/country live on `users`, not `invoices` — the list is
            // eager-loaded (`with`), not joined, so sort each via a correlated subquery.
            $relatedSort = match ($sortField) {
                // withTrashed: matches the list, which shows soft-deleted customers too.
                // TRIM: many names have stray spaces the list trims on display.
                'user' => User::withTrashed()->selectRaw("TRIM(CONCAT(TRIM(first_name), ' ', TRIM(last_name)))")->whereColumn('users.id', 'invoices.user_id')->limit(1),
                'email' => User::withTrashed()->select('email')->whereColumn('users.id', 'invoices.user_id')->limit(1),
                'mobile' => User::withTrashed()->select('mobile')->whereColumn('users.id', 'invoices.user_id')->limit(1),
                'country' => User::withTrashed()->select('country')->whereColumn('users.id', 'invoices.user_id')->limit(1),
                default => null,
            };

            $invoice = $relatedSort
                ? $invoice->orderBy($relatedSort, $sortOrder)->paginate($limit)
                : $invoice->orderByField($sortField, $sortOrder)->paginate($limit);

            $invoice->getCollection()->transform(function ($invoice): array {
                $statusMapping = [
                    'success' => 'Paid',
                    'pending' => 'Unpaid',
                    self::PARTIALLY_PAID => 'Partially Paid',
                ];
                $status = Str::lower($invoice->status);

                $products = $invoice->invoiceItem->map(fn ($item): array => ['name' => $item->product_name, 'product_id' => $item->product_id])->toArray();

                return [
                    'id' => $invoice->id,
                    'user' => $invoice->user,
                    'number' => $invoice->number,
                    'products' => $products,
                    'created_at' => $invoice->created_at,
                    'grand_total' => currencyFormat($invoice->grand_total, $invoice->currency),
                    'status' => $statusMapping[$status] ?? $invoice->status,
                    // Same rule as executeInvoice(): only an unfulfilled purchase.
                    'is_executed' => $invoice->order_relation_count > 0 || $invoice->type !== 'purchase',
                    'type' => $invoice->type,
                    'currency' => $invoice->currency,
                    'updated_at' => $invoice->updated_at,
                ];
            });

            return successResponse('', $invoice);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw $exception; // 412 with the field error (e.g. a bad updated_since)
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Generate invoice from admin panel.
     *
     * @throws Exception
     */
    public function invoiceGenerateByForm(InvoiceRequest $request, int|string $user_id = ''): JsonResponse
    {
        try {
            $cloud_domain = '';
            $status = 'pending';
            $qty = $request->input('quantity');
            if ($user_id == '') {
                $user_id = $request->input('user');
            }

            if ($request->filled('cloud_domain')) {
                $cloud_domain = $request->input('cloud_domain');

                $cloud_domain = $cloud_domain.'.'.cloudSubDomain();

                if (! new CloudExtraActivities(new Client, new FaveoCloud)->checkDomain($cloud_domain)) {
                    return errorResponse([trans('message.domain_taken')]);
                }
            }

            $productid = $request->input('product');

            $plan = $request->input('plan');
            $qty = $this->getQuantity($qty);

            $code = $request->input('code');
            $total = (float) str_replace(',', '', $request->input('price'));
            $description = $request->input('description');
            if ($request->filled('domain')) {
                $domain = $request->input('domain');
                $this->setDomain($productid, $domain);
            }

            $planObj = Plan::where('id', $plan)->first();
            $userCurrency = userCurrencyAndPrice($user_id, $planObj);
            $currency = $userCurrency['currency'];
            // The extras the admin picked, as on a cart line: charged on the line and given to the
            // order once paid. Agents = what the plan includes + the Agents extra (the license code's count).
            $line = new CartItem(['plan_id' => $planObj?->id]);
            $line->setRelation('plan', $planObj);
            $line->extras = $line->cleanExtras((array) $request->input('extras', []), (string) $currency);
            $extras = $line->chosenExtras((string) $currency) ?: null;
            $agents = $line->totalAgents((string) $currency);
            // A plan including no agents needs at least one sold on the line; 0 would be a 0000 (unlimited) license.
            if ($agents === 0 && EntitlementService::includedAgents($planObj) === 0) {
                return errorResponse([__('message.entitlement_agents_price_required')]);
            }
            $number = random_int(11111111, 99999999);
            $date = Date::parse($request->input('date'));
            $product = Product::find($productid);
            if (! $product instanceof Product) {
                throw new Exception('Product not found.');
            }

            $baseCost = $userCurrency['plan']?->add_price;
            $offer = $userCurrency['plan']['offer_price'] ?? 0;
            $cost = $offer > 0 ? $baseCost * (1 - $offer / 100) : $baseCost;
            Session::put('plan', $plan);
            $couponTotal = $this->getGrandTotal($code, $total, $cost, $productid, $currency, $user_id);
            $grandTotalAfterCoupon = $qty * $couponTotal['total'];
            if (! $grandTotalAfterCoupon) {
                $status = 'success';
            }

            $user = User::where('id', $user_id)->select('state', 'country', 'zip', 'town', 'is_tax_exempt')->first();
            if (! $user instanceof User) {
                throw new Exception('User not found.');
            }

            $user_state = (string) ($user->state ?? '');
            $user_country = (string) ($user->country ?? '');
            $tax = $this->calculateTax($product->id, $user_state, $user_country, taxCaluculationFromAdminPanel: true, customer: $user);
            $grand_total = rounding($this->calculateTotal($tax['value'], $grandTotalAfterCoupon));
            $subtotal = $qty * $total;
            $coupon = $subtotal * (intval($couponTotal['value']) / 100);
            $invoice = Invoice::create(['user_id' => $user_id, 'number' => $number, 'date' => $date,
                'coupon_code' => $couponTotal['code'], 'discount' => $coupon, 'discount_mode' => $couponTotal['mode'], 'grand_total' => $grand_total,  'currency' => $currency, 'status' => $status, 'description' => $description, 'cloud_domain' => str_replace('.'.cloudSubDomain(), '', $cloud_domain)]);

            $items = $this->createInvoiceItemsByAdmin($invoice->id, $productid,
                $total, $currency, $qty, $agents, $plan, $user_id, $tax['name'], (float) $tax['value'], $total);
            Session::forget('plan');

            if (! $items instanceof InvoiceItem) {
                return errorResponse([__('message.can-not-generate-invoice')]);
            }
            $items->update(['extras' => $extras]);
            if ($status === 'pending') {
                $this->sendMail((int) $user_id, $invoice->id);
            }

            return successResponse(__('message.invoice-generated-successfully'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse([$exception->getMessage()]);
        }
    }

    public function executeInvoice(int $id): JsonResponse
    {
        try {
            $invoice = Invoice::findOrFail($id);
            // 'Paid' (checkout/cart flow) and 'Success' (manual payment recording,
            // client renewals) both mean "fully paid" — see ExtendedBaseInvoiceController
            // and RenewController::successRenew().
            if (! in_array($invoice->status, ['Paid', 'Success'], strict: true)) {
                return errorResponse(__('message.invoice-not-paid'));
            }

            // executeOrder() mints a brand-new order + serial key. That is only ever
            // right for a first purchase: renewals/upgrades/agent changes attach to an
            // order that already exists and are fulfilled by PostPaymentService.
            if ($invoice->orders()->exists()) {
                return errorResponse(__('message.invoice_order_already_executed'));
            }

            // Renewals/upgrades/agent changes are fulfilled when their payment is recorded, and
            // nothing marks them done — "executing" one again would e.g. extend a renewal again.
            if ($invoice->type !== 'purchase') {
                return errorResponse(__('message.invoice_execute_purchase_only'));
            }

            (new OrderController)->executeOrder($id);

            if (! empty($invoice->cloud_domain)) {
                $cloudProductIds = CloudProducts::pluck('cloud_product');
                $orderIds = OrderInvoiceRelation::where('invoice_id', $id)->pluck('order_id');
                $orderNumber = Order::whereIn('id', $orderIds)
                    ->whereIn('product', $cloudProductIds)
                    ->value('number');
                if ($orderNumber) {
                    new TenantController(new Client, new FaveoCloud)->createTenant(
                        new Request(['orderNo' => $orderNumber, 'domain' => $invoice->cloud_domain, 'userInfo' => $invoice->user_id])
                    );
                }
            }

            return successResponse(__('message.order-executed-successfully'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse([__('message.sorry_something_wrong')]);
        }
    }

    public function createInvoiceItemsByAdmin(int $invoiceid, string $productid, mixed $price,
        string $currency, int $qty, mixed $agents, ?int $planid, int $userid, ?string $tax_name, float|int $tax_rate, mixed $grandTotalAfterCoupon): InvoiceItem|JsonResponse|RedirectResponse
    {
        try {
            $product = $this->product->findOrFail($productid);
            $subtotal = $qty * (float) $grandTotalAfterCoupon; // was intval(): dropped paise/cents off pro-rata prices

            $domain = $this->domain($productid);
            $items = $this->invoiceItem->create([
                'invoice_id' => $invoiceid,
                'product_name' => $product->name,
                'product_id' => $productid,
                'regular_price' => $price,
                'quantity' => $qty,
                'subtotal' => rounding($subtotal),
                'tax_name' => $tax_name,
                'tax_percentage' => $tax_rate,
                'domain' => $domain,
                'plan_id' => $planid,
                'agents' => $agents,
            ]);

            // Persist the tax breakdown so admin- and renewal-created invoices
            // expose tax via invoice_tax_lines like cart invoices do.
            $percent = $this->sumPercent($tax_rate); // @phpstan-ignore argument.type
            if ($tax_name && strtolower($tax_name) !== 'null' && $percent > 0) {
                InvoiceTaxLine::create([
                    'invoice_id' => $invoiceid,
                    'invoice_item_id' => $items->id,
                    'tax_rate_id' => null,
                    'label' => $tax_name,
                    'rate' => $percent,
                    'compound' => 0,
                    'amount' => round((float) $items->subtotal * $percent / 100, 4),
                ]);
            }

            return $items;
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function setDomain(string $productid, string $domain): void
    {
        try {
            if (Session::has('domain'.$productid)) {
                Session::forget('domain'.$productid);
            }

            Session::put('domain'.$productid, $domain);
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    /**
     * Tells the customer about an invoice they didn't start themselves (an admin made it), so they can pay it.
     * $to sends it to another address and $url replaces the link (e.g. a signed guest payment link).
     *
     * @return bool whether the email was handed to the mailer
     */
    public function sendMail(int $userid, int $invoiceid, ?string $to = null, ?string $url = null): bool
    {
        $user = User::find($userid);
        $invoice = Invoice::find($invoiceid);
        if (! $user instanceof User || ! $invoice instanceof Invoice) {
            return false;
        }
        $other = $to !== null && strcasecmp($to, (string) $user->email) !== 0;

        $currency = (string) $invoice->currency;

        return Notifier::send('invoice_created', $other ? $to : $user, [
            'number' => $invoice->number,
            'total' => currencyFormat($invoice->grand_total, $currency),
            'content' => $invoice->invoiceItem()->get()
                ->map(fn (InvoiceItem $item): string => '<tr><td>'.e((string) $item->product_name).'</td><td>'.e((string) currencyFormat($item->subtotal, $currency)).'</td></tr>')
                ->implode(''),
            'invoiceurl' => $url ?? url('my-invoice/'.$invoice->id),
        ], $other ? ['language' => $user->language] : []);
    }

    public function pdf(Request $request): JsonResponse|Response
    {
        try {
            $id = $request->input('invoiceid');
            if (! $id) {
                return errorResponse(__('message.no-invoice-id'));
            }

            $invoice = $this->invoice->find($id);
            if (! $invoice instanceof Invoice) {
                return errorResponse(__('message.invalid-invoice-id'));
            }

            $authUser = Auth::user();
            if (! $authUser instanceof User) {
                return errorResponse(__('message.unauthorized_action'), 401);
            }

            if ($invoice->user_id != $authUser->id && $authUser->role != 'admin') {
                return errorResponse(__('message.invalid_user'));
            }

            $totals = self::calculateInvoice($id, formatCurrency: true);

            $set = Setting::select(
                'id', 'company', 'address', 'state', 'zip', 'city', 'country',
                'phone_code', 'phone', 'logo', 'company_email', 'gstin', 'cin_no'
            )->first();

            $invoiceUser = $invoice->user;
            if ($invoiceUser instanceof User) {
                $userCountry = (string) ($invoiceUser->country ?? '');
                $userState = (string) ($invoiceUser->state ?? '');
                $invoiceUser->state = array_key_exists('name', getStateByCode($userCountry, $userState))
                    ? getStateByCode($userCountry, $userState)['name']
                    : $invoiceUser->state;
            }

            // Same renewal fallback as the invoice page: renewal items own no order.
            $linkedOrder = $invoice->orders()->count() === 1 ? $invoice->orders()->first() : null;
            $invoiceItems = $invoice->invoiceItem()->with(['order:id,number,invoice_item_id', 'plan:id,name'])->get()
                ->each(fn ($item) => $item->setRelation('order', $item->order ?? $linkedOrder));

            return Pdf::view('themes.default1.invoice.newpdf', [
                'invoice' => $invoice,
                'invoiceItems' => $invoiceItems,
                'user' => $invoiceUser,
                'set' => $set,
                'logo' => $this->pdfLogo($set?->logo),
                'date' => getDateHtml($invoice->date),
                'symbol' => $invoice->currency,
                'totals' => $totals,
                'allocations' => $invoice->allocations()->with('payment')->get(),
            ])
                ->format(Format::A4)
                ->margins(10, 10, 10, 10)
                ->download(($invoiceUser->first_name ?? $authUser->first_name).'-invoice.pdf')
                // Render here, inside the try: the builder alone defers Chrome until Laravel sends the
                // response, where a missing/wrong Chrome path escapes this catch as a bare 500.
                ->toResponse($request);
        } catch (Throwable $throwable) {
            Logger::exception($throwable);

            // Only an admin can fix the Chrome path, so only they get pointed at it.
            return errorResponse(Auth::user()?->role === 'admin'
                ? __('message.invoice_pdf_failed')
                : __('message.sorry_something_wrong'));
        }
    }

    /**
     * The logo as a data URI for the invoice PDF. One of our own public files is read from
     * disk: fetching it over HTTP from ourselves breaks on a bad/expired local SSL cert.
     * Null when it can't be loaded, so a broken logo never stops the PDF.
     */
    private function pdfLogo(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        try {
            $base = rtrim(asset(''), '/').'/';
            $local = str_starts_with($url, $base) ? public_path(rawurldecode(substr($url, strlen($base)))) : null;
            $content = $local !== null && is_file($local)
                ? (string) file_get_contents($local)
                : Http::get($url)->throw()->body();

            return 'data:'.((new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: 'image/png').';base64,'.base64_encode($content);
        } catch (Throwable $throwable) {
            Logger::exception($throwable);

            return null;
        }
    }

    public function exportInvoices(Request $request): JsonResponse
    {
        try {
            ini_set('memory_limit', '-1');
            $selectedColumns = $request->input('selected_columns', []);
            $searchParams = $request->input('search_params', []);
            $authUser = Auth::user();
            if (! $authUser instanceof User) {
                return errorResponse(__('message.unauthorized_action'), 401);
            }

            $email = $authUser->email;
            $driver = QueueService::where('status', '1')->first();
            if (! $driver instanceof QueueService) {
                return errorResponse(__('message.queue_driver_not_configured'));
            }

            if ($driver->name == 'Sync') {
                return errorResponse(__('message.cannot_sync_queue_driver'));
            }

            resolve('queue')->setDefaultDriver($driver->short_name);
            dispatch(new ReportExport('invoices', $selectedColumns, $searchParams, $email))->onQueue('reports');

            return successResponse(__('message.report_generation_in_progress'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function getInvoice(int $id): JsonResponse
    {
        try {
            $query = Invoice::with([
                'user:id,first_name,last_name,email,company,address,town,state,country,zip,mobile_code,mobile,gstin',
                'invoiceItem.order:id,number,invoice_item_id',
                'invoiceItem.plan:id,name',
                'orders:id,number',
                'allocations.payment',
            ])->findOrFail($id);

            // Shared with the client panel — a client may only read their own invoice.
            $authUser = Auth::user();
            if (! $authUser instanceof User || ($query->user_id != $authUser->id && $authUser->role != 'admin')) {
                return errorResponse(__('message.invalid_user'), 403);
            }

            if (! $query->user || User::onlyTrashed()->find($query->user->id)) {
                throw new Exception(__('message.user_suspended'));
            }

            // Company settings
            $setting = Setting::select(
                'id', 'company', 'address', 'state', 'zip', 'city', 'country',
                'phone_code', 'phone', 'logo', 'company_email'
            )->first();
            if (! $setting instanceof Setting) {
                throw new Exception('Company settings not configured.');
            }

            $settingCountry = (string) ($setting->country ?? '');
            $settingState = (string) ($setting->state ?? '');
            $setting->state = array_key_exists('name', getStateByCode($settingCountry, $settingState))
                ? getStateByCode($settingCountry, $settingState)['name']
                : $setting->state;

            $userCountry = (string) ($query->user->country ?? '');
            $userState = (string) ($query->user->state ?? '');
            $query->user->state = array_key_exists('name', getStateByCode($userCountry, $userState))
                ? getStateByCode($userCountry, $userState)['name']
                : $query->user->state;

            // Show "India", not "IN" — after the state lookups, which need the code.
            $setting->setAttribute('country', getCountryByCode($settingCountry) ?? $settingCountry);
            // Raw write: User's country mutator upper-cases it ("INDIA").
            $query->user->setRawAttributes(['country' => getCountryByCode($userCountry) ?? $userCountry] + $query->user->getAttributes());

            $result = static::calculateInvoice($id, formatCurrency: true);

            // Renewal items own no order — `orders.invoice_item_id` stays on the original
            // purchase — so fall back to the invoice's order when there's exactly one.
            // ponytail: single-order invoices only; match by product if multi-order needs it.
            $linkedOrder = $query->orders->count() === 1 ? $query->orders->first() : null;

            $invoice = [
                'invoice' => [
                    'id' => $query->id,
                    'number' => $query->number,
                    'date' => $query->date,
                    'status' => $query->status,
                    'grand_total' => $query->grand_total,
                    'currency' => $query->currency,
                    'coupon_code' => $query->coupon_code,
                    'processing_fee_label' => $query->processing_fee,
                    // Paid so far and still owed, formatted here: the page never does money maths.
                    'paid_formatted' => currencyFormat($query->paidTotal(), $query->currency),
                    'balance_formatted' => currencyFormat($query->outstanding(), $query->currency),
                    'has_balance' => $query->outstanding() > 0,
                    'refund_status' => $query->refundStatus(),
                    'refunded_formatted' => currencyFormat($query->refundedTotal(), $query->currency),
                ],
                'from' => $setting,
                'to' => $query->user,
                'items' => $query->invoiceItem->each(function ($item) use ($linkedOrder, $query): void {
                    $item->setRelation('order', $item->order ?? $linkedOrder);
                    $item->setAttribute('regular_price_formatted', currencyFormat($item->regular_price, $query->currency));
                    $item->setAttribute('subtotal_formatted', currencyFormat($item->subtotal, $query->currency));
                    // varchar column; JS sees "0" as truthy, so hand the view an int.
                    $item->setAttribute('agents', agentCount($item->agents));
                }),
                'totals' => $result,
                // Each payment with the slice of itself that landed here — a
                // payment covering three invoices must not show its full amount
                // against this one.
                'payments' => $query->allocations->map(fn ($allocation): array => [
                    'id' => $allocation->payment_id,
                    'amount' => (float) $allocation->amount,
                    'amount_formatted' => currencyFormat($allocation->amount, $query->currency),
                    'payment_method' => $allocation->payment?->payment_method,
                    'payment_status' => $allocation->payment?->payment_status,
                    'created_at' => $allocation->payment?->created_at,
                ])->values(),
            ];

            return successResponse('', $invoice);
        } catch (Exception $exception) {
            return errorResponse($exception->getMessage());
        }
    }

    /**
     * Get dynamic invoice totals for a given invoice ID.
     *
     * @param  bool  $formatCurrency  - whether to format currency strings or return numeric
     * @return array<mixed>
     */
    public static function calculateInvoice(int $invoiceId, bool $formatCurrency = false): array // NOSONAR - invoice totals (money), kept as is
    {
        $invoice = Invoice::with(['invoiceItem', 'user'])->findOrFail($invoiceId);

        $itemSubtotal = 0;
        foreach ($invoice->invoiceItem as $item) {
            $itemSubtotal += $item->subtotal;
        }

        // Tax breakdown from the persisted invoice_tax_lines, grouped per tax.
        $taxes = [];
        $taxTotal = 0.0;
        foreach (InvoiceTaxLine::where('invoice_id', $invoice->id)->get()->groupBy('label') as $name => $lines) {
            $value = (float) $lines->sum('amount');
            $taxTotal += $value;
            $taxes[$name] = $formatCurrency
                ? currencyFormat($value, $invoice->currency)
                : round($value, 2);
        }

        // Tax-inclusive or not, and the processing fee, are both read off the invoice's own
        // numbers — not today's TaxOption (flipping it would mis-state older invoices) and not
        // "the fee % of the whole total": the fee is charged only on what went through the
        // gateway, so when credit paid part, that overstated it (2% of 81,310 = 1,594 shown,
        // 475.59 actually charged on the gateway's 23,779.72).
        // ponytail: credits ignored (no taxed invoice uses them yet); add them to the
        // adjustment if credits turn out to reduce grand_total.
        $grandTotal = (float) $invoice->grand_total;
        $netOfDiscount = $itemSubtotal - (float) ($invoice->discount ?? 0);
        if ($invoice->processing_fee) {
            // Exclusive: grand = items − discount + tax + fee. Inclusive: grand = items − discount + fee.
            $pricesIncludeTax = $taxTotal > 0 && $grandTotal - ($netOfDiscount + $taxTotal) < -0.01;
            $derivedFee = $grandTotal - $netOfDiscount - ($pricesIncludeTax ? 0 : $taxTotal);
            // Never more than the fee on the whole total — bounds odd legacy invoices.
            $feeAmount = max(0.0, min($derivedFee, ProcessingFee::fromInclusive($grandTotal, $invoice->processing_fee)));
        } else {
            $feeAmount = 0.0;
            $pricesIncludeTax = $taxTotal > 0
                && abs($netOfDiscount - $grandTotal) < abs($netOfDiscount + $taxTotal - $grandTotal);
        }

        $processingFee = $formatCurrency ? currencyFormat($feeAmount, $invoice->currency) : round($feeAmount, 2);

        // Subtotal shown ex-tax: for tax-inclusive pricing the item subtotal is
        // gross, so strip the tax out so subtotal + tax + fee reconciles to total.
        $netSubtotal = $pricesIncludeTax ? ($itemSubtotal - $taxTotal) : $itemSubtotal;
        $subtotal = $formatCurrency ? currencyFormat($netSubtotal, $invoice->currency) : round($netSubtotal, 2);

        // Credits and discounts
        $credits = $invoice->credits ?? 0;
        $discount = $invoice->discount ?? 0;
        if ($formatCurrency) {
            $credits = $credits ? currencyFormat($credits, $invoice->currency) : null;
            $discount = $discount ? currencyFormat($discount, $invoice->currency) : null;
        } else {
            $credits = round((float) $credits, 2);
            $discount = round((float) $discount, 2);
        }

        // Grand total (numeric)
        $grandTotal = $formatCurrency ? currencyFormat($invoice->grand_total, $invoice->currency) : round((float) $invoice->grand_total, 2);

        return [
            'subtotal' => $subtotal,
            // Line items show gross prices when tax is inclusive, so say why this differs.
            'subtotal_label' => __($pricesIncludeTax ? 'message.sub_total_excl_tax' : 'message.sub_total'),
            'tax' => $taxes,
            'processing_fee' => $processingFee,
            'credits' => $credits,
            'discount' => $discount,
            'total' => $grandTotal,
        ];
    }
}
