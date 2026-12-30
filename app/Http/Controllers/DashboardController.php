<?php

namespace App\Http\Controllers;

use App\Model\Common\Setting;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Payment\Currency;
use App\Model\Product\Product;
use App\Model\Product\ProductUpload;
use App\Model\Product\Subscription;
use App\User;
use DB;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;

class DashboardController extends Controller
{
    /** Dashboard cards show the top rows only; each card's "View all" opens the full list. */
    private const LIST_LIMIT = 10;

    /**
     * The currencies the sales boxes show: the default one, then the dashboard one if it differs.
     *
     * @return list<string>
     */
    private function dashboardCurrencies(): array
    {
        $default = Setting::where('id', 1)->value('default_currency');
        $dashboard = Currency::where('dashboard_currency', 1)->value('code');

        return array_values(array_unique(array_filter([$default, $dashboard])));
    }

    /**
     * @param  list<string>  $currencies
     * @param  array<mixed>  $totals
     * @return array<mixed>
     */
    private function formatCurrencyTotals(array $currencies, array $totals): array
    {
        $result = [];
        foreach ($currencies as $currency) {
            $result[$currency] = $totals[$currency] ?? 0;
        }

        return $result;
    }

    /**
     * @return array<mixed>
     */
    public function dashboard(): array
    {
        $currencies = $this->dashboardCurrencies();

        return [
            'totalSales' => $this->formatCurrencyTotals($currencies, $this->getTotalSalesByCurrency()->toArray()),
            'yearlySales' => $this->formatCurrencyTotals($currencies, $this->getYearlySalesByCurrency()->toArray()),
            'monthlySales' => $this->formatCurrencyTotals($currencies, $this->getMonthlySalesByCurrency()->toArray()),
            'pendingPayments' => $this->formatCurrencyTotals($currencies, $this->getAllPendingPayments()->toArray()),
            'productInstalledRate' => $this->getLastNoOfDaysInstallation(30),
            'paidOrderRate' => $this->getConversionRateByDays(30),

            'clientWithMobileAndEmailActivation' => $this->getUsersWithMobileAndEmailActivation(30),
            'recentInvoices' => $this->getAllRecentInvoices(30),
            'expiringOrders' => $this->getExpiringOrders(30),
            'expiredOrders' => $this->getExpiredOrders(30),
            'clientWithOutdatedProducts' => $this->getClientsUsingOldVersion(),
            'recentPaidOrders' => $this->getRecentPaidOrders(30),
            'productSoldInLast30Days' => $this->getSoldProduct(30),
            'totalProductsSold' => $this->getSoldProduct(),
        ];
    }

    private function getUsersWithMobileAndEmailActivation(int $days): mixed
    {
        // Only what the card shows; email feeds the avatar fallback in User::profilePic()
        return User::select('id', 'first_name', 'last_name', 'email', 'profile_pic', 'created_at')
            ->where('mobile_verified', 1)
            ->where('email_verified', 1)
            ->whereBetween('created_at', [
                Date::now()->subDays($days)->startOfDay(),
                Date::now()->endOfDay(),
            ])
            ->orderByDesc('created_at')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    /** When the subscription's term ends, as the cards read it. */
    private function termEndColumn(): Expression
    {
        return DB::raw(Subscription::termEndSql().' as term_ends_at');
    }

    private function getExpiredOrders(int $days): mixed
    {
        return Subscription::select(
            'id',
            'order_id',
            $this->termEndColumn(),
            'user_id',
            'product_id',
            DB::raw('DATEDIFF(NOW(), '.Subscription::termEndSql().') as days_expired')
        )
            ->with([
                'user:id,first_name,last_name', // NOSONAR - Laravel column/cast list, repeated by design
                'order:id,number',
                'product:id,name', // NOSONAR - Laravel column/cast list, repeated by design
            ])
            ->whereRaw(Subscription::termEndSql().' between ? and ?', [
                Date::now()->subDays($days)->startOfDay(),
                Date::now()->subDay()->endOfDay(),
            ])
            ->orderBy('days_expired')
            ->orderBy('id')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    private function getExpiringOrders(int $days): mixed
    {
        return Subscription::select(
            'id',
            'order_id',
            $this->termEndColumn(),
            'user_id',
            'product_id',
            DB::raw('DATEDIFF('.Subscription::termEndSql().', NOW()) as days_to_expire')
        )
            ->with([
                'user:id,first_name,last_name',
                'order:id,number',
                'product:id,name',
            ])
            ->whereRaw(Subscription::termEndSql().' between ? and ?', [
                Date::now()->startOfDay(),
                Date::now()->addDays($days)->endOfDay(),
            ])
            ->orderBy('days_to_expire')
            ->orderBy('id')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    public function getClientsUsingOldVersion(): mixed
    {
        // The newest upload of each product, looked up once rather than once per subscription
        $latestUploads = ProductUpload::groupBy('product_id')->selectRaw('MAX(id) as id')->pluck('id');

        // Fetch subscriptions whose product/version exists in outdated uploads
        return Subscription::select(
            'id',
            'order_id',
            $this->termEndColumn(),
            'user_id',
            'product_id',
            'version'
        )
            ->whereExists(function ($query) use ($latestUploads): void {
                $query->selectRaw('1')
                    ->from('product_uploads as pu')
                    ->whereColumn('pu.product_id', 'subscriptions.product_id')
                    ->whereColumn('pu.version', 'subscriptions.version')
                    ->whereNotIn('pu.id', $latestUploads);
            })
            ->with([
                'user:id,first_name,last_name',
                'product:id,name',
            ])
            ->whereHas('order', function ($query): void {
                $query->where('price_override', '>', 0);
            })
            ->orderBy('id', 'desc')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    public function getRecentPaidOrders(int $days): mixed
    {
        return Order::select(
            'id',
            'number',
            'price_override',
            'client',
            'product',
            'created_at'
        )
            ->with([
                'user:id,first_name,last_name',
                'productRelation:id,name',
            ])
            ->where('price_override', '>', 0)
            ->whereBetween('created_at', [
                Date::now()->subDays($days)->startOfDay(),
                Date::now()->subDay()->endOfDay(),
            ])
            ->orderBy('id', 'desc')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    public function getTotalSalesByCurrency(): mixed
    {
        return Invoice::join('payment_invoice', 'invoices.id', '=', 'payment_invoice.invoice_id')
            ->where('invoices.status', '!=', 'pending')
            ->groupBy('invoices.currency')
            ->selectRaw('invoices.currency, SUM(payment_invoice.amount) as total') // NOSONAR - Laravel column/cast list, repeated by design
            ->pluck('total', 'currency');
    }

    public function getYearlySalesByCurrency(): mixed
    {
        return Invoice::join('payment_invoice', 'invoices.id', '=', 'payment_invoice.invoice_id')
            ->where('invoices.status', '!=', 'pending')
            ->whereYear('invoices.date', Date::now()->year)
            ->groupBy('invoices.currency')
            ->selectRaw('invoices.currency, SUM(payment_invoice.amount) as total')
            ->pluck('total', 'currency');
    }

    public function getMonthlySalesByCurrency(): mixed
    {
        return Invoice::join('payment_invoice', 'invoices.id', '=', 'payment_invoice.invoice_id')
            ->where('invoices.status', '!=', 'pending')
            ->whereBetween('invoices.date', [now()->startOfMonth(), now()->endOfMonth()])
            ->groupBy('invoices.currency')
            ->selectRaw('invoices.currency, SUM(payment_invoice.amount) as total')
            ->pluck('total', 'currency');
    }

    public function getAllPendingPayments(): mixed
    {
        return DB::table(
            Invoice::leftJoin('payment_invoice', 'invoices.id', '=', 'payment_invoice.invoice_id')
                ->where('invoices.status', '!=', 'success')
                ->groupBy('invoices.id', 'invoices.currency', 'invoices.grand_total')
                ->selectRaw('invoices.currency, invoices.grand_total - COALESCE(SUM(payment_invoice.amount), 0) as remaining')
                ->toBase(),
            'sub'
        )
            ->groupBy('currency')
            ->selectRaw('currency, SUM(remaining) as total')
            ->pluck('total', 'currency');
    }

    /**
     * @return array<mixed>
     */
    public function getLastNoOfDaysInstallation(int $days): array
    {
        // Slow (it walks every installation) and changes slowly: cache it briefly.
        return Cache::remember("dashboard.installed_rate.$days", now()->addMinutes(10), fn (): array => $this->installedRate($days));
    }

    /**
     * @return array<mixed>
     */
    private function installedRate(int $days): array
    {
        $startDate = Date::now()->subDays($days)->startOfDay();
        $endDate = Date::now()->subDay()->endOfDay();

        // Total subscriptions in the period
        $totalSubscription = Subscription::whereBetween('created_at', [$startDate, $endDate])->count();

        // Inactive subscriptions (no installation detail)
        $inactiveSubscription = Subscription::whereBetween('created_at', [$startDate, $endDate])
            ->whereDoesntHave('order.licensedInstallations')
            ->count();

        // Calculate rate
        $rate = $totalSubscription ? (($totalSubscription - $inactiveSubscription) / $totalSubscription * 100) : 0;

        return [
            'total_subscription' => $totalSubscription,
            'inactive_subscription' => $inactiveSubscription,
            'rate' => $rate,
        ];
    }

    /**
     * @return array<mixed>
     */
    private function getConversionRateByDays(int $days): array
    {
        $startDate = Date::now()->subDays($days)->startOfDay();
        $endDate = Date::now()->subDay()->endOfDay();

        // All orders in the period, and the paid ones among them, in one pass
        $counts = Order::whereBetween('created_at', [$startDate, $endDate])
            ->selectRaw('COUNT(*) as all_orders, COALESCE(SUM(price_override > 0), 0) as paid_orders')
            ->toBase()
            ->first();
        $allOrders = (int) $counts?->all_orders;
        $paidOrders = (int) $counts?->paid_orders;

        $rate = $allOrders ? ($paidOrders / $allOrders * 100) : 0;

        return [
            'all_orders' => $allOrders,
            'paid_orders' => $paidOrders,
            'rate' => $rate,
        ];
    }

    private function getAllRecentInvoices(int $days): mixed
    {
        $fromDate = Date::now()->subDays($days)->startOfDay();
        $toDate = Date::now()->subDay()->endOfDay();

        // Fetch invoices with user info and payment sum
        $invoices = Invoice::with([
            'user:id,first_name,last_name',
        ])
            // Sum the allocations, not the payments — a payment covering three
            // invoices must only count here for the slice that landed on each.
            ->withSum('allocations', 'amount')
            ->whereBetween('date', [$fromDate, $toDate])
            ->orderByDesc('date')
            ->limit(self::LIST_LIMIT)
            ->get([
                'id',
                'number',
                'date',
                'user_id',
                'grand_total',
                'currency',
                'status',
                'is_renewed',
                'metadata',
            ]);

        return $invoices->map(function ($invoice): array {
            $paidAmount = $invoice->allocations_sum_amount ?? 0;
            $balance = $invoice->grand_total - $paidAmount;

            return [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'date' => $invoice->date,
                'grand_total' => currencyFormat($invoice->grand_total, $invoice->currency),
                'currency' => $invoice->currency,
                'status' => getStatusLabel($invoice->status),
                'type' => $invoice->type,
                'paid_amount' => currencyFormat($paidAmount, $invoice->currency),
                'balance' => currencyFormat($balance, $invoice->currency),
                'user' => $invoice->user,
            ];
        });
    }

    public function getSoldProduct(?int $days = null): mixed
    {
        $fromDate = $days ? Date::now()->subDays($days)->startOfDay() : null;
        $toDate = Date::now()->subDay()->endOfDay();

        return Product::select('id', 'name', 'image')
            ->withCount(['order as order_count' => function ($query) use ($fromDate, $toDate): void {
                $query->where('order_status', 'executed');
                if ($fromDate) {
                    $query->whereBetween('created_at', [$fromDate, $toDate]);
                }
            }])
            ->withMax(['order as latest_order_created_at' => function ($query) use ($fromDate, $toDate): void {
                $query->where('order_status', 'executed');
                if ($fromDate) {
                    $query->whereBetween('created_at', [$fromDate, $toDate]);
                }
            }], 'created_at')
            ->having('order_count', '>', 0)
            ->orderByDesc('order_count')
            ->orderByDesc('latest_order_created_at')
            ->limit(self::LIST_LIMIT)
            ->get();
    }
}
