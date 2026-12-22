<?php

namespace App\Http\Controllers\User;

use App\Comment;
use App\ExportDetail;
use App\Http\Controllers\Common\PhpMailController;
use App\Http\Requests\User\ClientRequest;
use App\Jobs\AddUserToExternalService;
use App\Jobs\ReportExport;
use App\Model\Common\Bussiness;
use App\Model\Common\Country;
use App\Model\Common\Setting;
use App\Model\Common\State;
use App\Model\Common\TemplateType;
use App\Model\Mailjob\QueueService;
use App\Model\Order\CreditTransaction;
use App\Model\Order\Invoice;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Order\PaymentInvoice;
use App\Model\Organization\Organization;
use App\Model\Order\UserCreditBalance;
use App\Model\Product\Product;
use App\Model\User\AccountActivate;
use App\ReportColumn;
use App\Services\Helpdesk\HelpdeskActor;
use App\Services\Helpdesk\HelpdeskScopes;
use App\Services\Organization\DomainNormalizer;
use App\Services\Payment\CreditBalanceService;
use App\Services\Payment\UnappliedPaymentService;
use App\Traits\PaymentsAndInvoices;
use App\User;
use App\UserLinkReport;
use Auth;
use Carbon\CarbonImmutable;
use DB;
use Exception;
use Hash;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Log;
use Logger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

class ClientController extends AdvanceSearchController
{
    /** comments.description is a varchar(2000). */
    private const COMMENT_RULES = ['description' => ['required', 'string', 'max:2000']];

    use PaymentsAndInvoices;

    /**
     * @var User
     */
    public $user;

    /**
     * @var AccountActivate
     */
    public $activate;

    /**
     * @var Product
     */
    public $product;

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('admin');
        $user = new User;
        $this->user = $user;

        $activate = new AccountActivate;
        $this->activate = $activate;

        $product = new Product;
        $this->product = $product;
    }

    public function sendWelcomeMail(User $user, string $password): void
    {
        // Retrieve necessary data
        $contact = getContactData();
        $settings = Setting::find(1);
        $template = TemplateType::getSelectedTemplate('registration_mail');

        // Check if settings or template is missing
        if (! $settings || ! $template) {
            return;
        }

        // Prepare dynamic data for email template
        $replace = [
            'name' => $user->first_name.' '.$user->last_name,
            'username' => $user->email,
            'password' => e($password), // template is raw HTML; symbols like '<' would hide the rest
            'website_url' => url('/'),
            'contact' => $contact['contact'] ?? '',
            'logo' => $contact['logo'] ?? '',
            'company_email' => $settings->company_email,
            'reply_email' => $settings->company_email,
        ];

        // Get template type name

        $type = $template->type ? TemplateType::find($template->type)->name : ''; // @phpstan-ignore property.notFound

        // Send the email
        $mail = new PhpMailController;
        $mail->SendEmail($settings->email, $user->email, $template->data, $template->name, $template->type()->value('name'), $replace, $type);
    }

    public function exportUsers(Request $request): JsonResponse
    {
        try {
            ini_set('memory_limit', '-1');

            $selectedColumns = $request->input('selected_columns', []);
            $searchParams = $request->input('search_params', []);
            $authUser = Auth::user();
            $email = $authUser instanceof User ? $authUser->email : '';

            /** @var QueueService $driver */
            $driver = QueueService::where('status', '1')->firstOrFail();

            if ($driver->name === 'Sync') {
                return errorResponse(__('message.cannot_sync_queue_driver'));
            }

            // Set the queue driver dynamically
            resolve('queue')->setDefaultDriver($driver->short_name);

            dispatch(new ReportExport('users', $selectedColumns, $searchParams, $email))
                ->onQueue('reports');

            return successResponse(__('message.system_generating_report'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function downloadExportedFile(int $id): BinaryFileResponse|JsonResponse
    {
        try {
            $exportDetail = ExportDetail::findOrFail($id);

            $expirationTime = $exportDetail->created_at?->addHours(6);
            if ($expirationTime && now()->gt($expirationTime)) {
                return errorResponse(__('message.download_link_expired'));
            }

            $filePath = $exportDetail->file_path;
            if (! file_exists($filePath)) {
                return errorResponse(__('message.file_not_found'));
            }

            $zipFileName = $exportDetail->file.'.zip';
            $zipFilePath = storage_path('app/exports/'.$zipFileName);
            if (! $this->zipExport($filePath, $zipFilePath)) {
                return errorResponse(__('message.failed_create_zip_file'));
            }

            return response()->download($zipFilePath, $zipFileName)->deleteFileAfterSend(shouldDelete: true);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            Log::error('Report Export Failure'.$exception->getMessage());

            return errorResponse(__('message.export_failed').__('message.sorry_something_wrong'));
        }
    }

    /**
     * Zips an export (a folder, keeping its relative paths, or a single file) to $zipFilePath.
     * False when the zip can't be opened.
     */
    private function zipExport(string $sourcePath, string $zipFilePath): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($zipFilePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return false;
        }

        if (is_dir($sourcePath)) {
            // Add directory and its files to the zip
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourcePath), RecursiveIteratorIterator::LEAVES_ONLY);
            foreach ($files as $file) {
                if (! $file->isDir()) {
                    $realPath = $file->getRealPath();
                    $zip->addFile($realPath, substr((string) $realPath, strlen($sourcePath) + 1));
                }
            }
        } else {
            $zip->addFile($sourcePath, basename($sourcePath));
        }

        $zip->close();

        return true;
    }

    public function saveColumns(Request $request): JsonResponse
    {
        $userId = auth()->id();
        $entityType = $request->input('entity_type');
        $selectedKeys = $request->input('selected_columns', []);

        // Always ensure the locked checkbox & action columns exist, while
        // preserving the incoming display order (drag-and-drop reordering).
        if (! in_array('checkbox', $selectedKeys, strict: true)) {
            array_unshift($selectedKeys, 'checkbox');
        }

        if (! in_array('action', $selectedKeys, strict: true)) {
            $selectedKeys[] = 'action';
        }

        // De-dupe while keeping the first occurrence's position.
        $selectedKeys = array_values(array_unique($selectedKeys));

        // Map column keys to IDs
        $reportColumns = ReportColumn::where('type', $entityType)
            ->whereIn('key', $selectedKeys)
            ->pluck('id', 'key');

        UserLinkReport::where('user_id', $userId)
            ->where('type', $entityType)
            ->delete();

        $insertData = [];
        $order = 1;
        foreach ($selectedKeys as $key) {
            if (isset($reportColumns[$key])) {
                $insertData[] = [
                    'user_id' => $userId,
                    'column_id' => $reportColumns[$key],
                    'type' => $entityType,
                    'order' => $order++,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        if ($insertData !== []) {
            UserLinkReport::insert($insertData);
        }

        return successResponse(__('message.columns_saved_successfully.'), [
            'selected_columns' => $selectedKeys,
        ]);
    }

    public function getColumns(Request $request): JsonResponse
    {
        $userId = auth()->id();
        $entityType = $request->input('entity_type');

        // All available columns for this entity, in their canonical order.
        $allColumns = ReportColumn::where('type', $entityType)
            ->orderBy('id')
            ->get(['id', 'key', 'label', 'default']);

        // The user's saved selection + display order (keyed by column id).
        $saved = UserLinkReport::where('user_id', $userId)
            ->where('type', $entityType)
            ->orderBy('order')
            ->get(['column_id', 'order'])
            ->keyBy('column_id');

        $hasSaved = $saved->isNotEmpty();

        // Merge availability with the user's preference. New columns that the
        // user has never seen sink to the bottom and stay hidden by default.
        $columns = $allColumns->map(function ($col) use ($saved, $hasSaved): array {
            $savedRow = $saved->get($col->id);

            return [
                'id' => $col->id,
                'key' => $col->key,
                'label' => $col->label,
                'is_visible' => $hasSaved ? (bool) $savedRow : (bool) $col->default,
                'order' => $savedRow->order ?? (1000 + $col->id),
            ];
        })->sortBy('order')->values();

        return successResponse('', [
            // Kept flat for the legacy blade lists (they read selected keys only).
            'selected_columns' => $columns->where('is_visible', true)->pluck('key')->values(),
            // Full ordered metadata consumed by the Vue ColumnSelector.
            'columns' => $columns,
        ]);
    }

    public function getAllUsers(Request $request): JsonResponse
    {
        $searchQuery = $request->input('search-query', '');
        $sortOrder = $request->input('sort-order', 'desc');
        $sortField = $request->input('sort-field', 'created_at');
        $limit = $request->input('limit', 10);

        $query = User::select('id', 'first_name', 'last_name', 'email', 'mobile', 'mobile_code', 'country', 'created_at', 'email_verified', 'mobile_verified', 'is_2fa_enabled');

        // Exact lookups (Helpdesk) may include suspended clients; they then carry deleted_at.
        if ($request->boolean('with_trashed')) {
            $query->withTrashed()->addSelect('deleted_at');
        }

        $query = $this->applyUsersFilters($query, $request); // @phpstan-ignore argument.type

        $query = $this->applyUsersSearch($query, $searchQuery);

        if ($sortField === 'name') {
            $query->orderBy('first_name', $sortOrder)->orderBy('last_name', $sortOrder);
        } else {
            $query->orderBy($sortField, $sortOrder);
        }

        $users = $query->paginate($limit);
        // Staff client list asks for each client's organisations; other callers keep the old shape.
        $withOrganizations = $request->boolean('with_organizations');
        $organizations = $withOrganizations ? $this->organizationsOf($users->getCollection()->pluck('id')->all()) : [];

        $users->getCollection()->transform(function ($user) use ($organizations, $withOrganizations) {
            if ($user->country) {
                $name = getCountryByCode($user->country) ?? $user->country;
                $user->setRawAttributes(array_merge($user->getAttributes(), ['country' => $name]), true);
            }
            if ($withOrganizations) {
                $user->setAttribute('organizations', $organizations[(int) $user->id] ?? []);
            }

            return $user;
        });

        return successResponse('', $users);
    }

    /**
     * {user id: [{id, name, is_primary}]} for the clients on one page of the list.
     *
     * @param  array<int, mixed>  $userIds
     * @return array<int, list<array{id: int, name: string, is_primary: bool}>>
     */
    private function organizationsOf(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $byUser = [];
        $rows = DB::table('organization_user')
            ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
            ->whereNull('organizations.deleted_at')
            ->whereIn('organization_user.user_id', $userIds)
            ->orderByDesc('organization_user.is_primary')
            ->orderBy('organizations.name')
            ->get(['organization_user.user_id', 'organizations.id', 'organizations.name', 'organization_user.is_primary']);
        foreach ($rows as $row) {
            $byUser[(int) $row->user_id][] = ['id' => (int) $row->id, 'name' => (string) $row->name, 'is_primary' => (bool) $row->is_primary];
        }

        return $byUser;
    }

    public function deleteBulkUsers(Request $request): JsonResponse
    {
        $ids = $request->input('user_ids', []);

        if (empty($ids)) {
            return errorResponse(__('message.select-a-row'));
        }

        $accountManagers = User::whereIn('id', $ids)
            ->where('position', 'account_manager')
            ->get(['first_name', 'last_name']);

        $salesManagers = User::whereIn('id', $ids)
            ->where('position', 'manager')
            ->get(['first_name', 'last_name']);

        if ($accountManagers->isNotEmpty() || $salesManagers->isNotEmpty()) {
            $usersInfo = collect([
                'account_manager' => $accountManagers,
                'sales_manager' => $salesManagers,
            ])
                ->flatMap(fn ($collection, $role) => $collection->map(fn ($u): string => $u->first_name.' '.$u->last_name.' ('.__('message.'.$role).')'))
                ->implode(', ');

            return errorResponse(__('message.deletion_blocked', [
                'names' => $usersInfo,
            ]));
        }

        User::whereIn('id', $ids)->get()->each->delete();

        return successResponse(__('message.user-suspend-successfully'));
    }

    public function userCreate(ClientRequest $request): JsonResponse
    {
        try {
            $plainPassword = Str::password(12);
            $password = Hash::make($plainPassword);

            $mobile_code = str_replace('+', '', $request->input('mobile_code') ??
                Country::where('country_code_char2', $request->input('country'))->value('phonecode'));

            $location = getLocation();

            $userData = $request->only([
                'user_name', 'first_name', 'last_name', 'email', 'company',
                'bussiness', 'role', 'position', 'mobile_country_iso',
                'company_type', 'company_size', 'address', 'town', 'state',
                'zip', 'timezone_id', 'mobile', 'skype', 'manager', 'account_manager',
            ]);

            // A Helpdesk connection (scoped token) creates clients only (ClientRequest refuses
            // role=admin) and cannot vouch for an address: its clients verify their e-mail and
            // mobile as any new client does.
            $trusted = ! HelpdeskScopes::isRestricted($request);

            $userData = array_merge($userData, [
                'password' => $password,
                'active' => 1,
                'email_verified' => $trusted && $request->boolean('email_verified'),
                'mobile_verified' => $trusted && $request->boolean('mobile_verified'),
                'country' => strtoupper((string) $request->input('country')),
                'mobile_code' => $mobile_code,
                'ip' => $location['ip'] ?? null,
            ]);
            if (! $trusted) {
                $userData['role'] = 'user';
            }

            // role, position, manager, account_manager and active aren't $fillable, so
            // create() would silently drop them; $userData is already a fixed whitelist.
            $user = (new User)->forceFill($userData);
            $user->save();

            if (emailSendingStatus()) {
                $this->sendWelcomeMail($user, $plainPassword);
            }

            dispatch(new AddUserToExternalService($user));

            return successResponse(__('message.user-create-successfully'), $user);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function getEditUser(int $id): JsonResponse
    {
        $user = User::with([
            'timezone',
            'manager:id,first_name,last_name,email',
            'accountManager:id,first_name,last_name,email',
        ])->find($id);

        if (! $user) {
            return errorResponse(__('message.user_not_found'), 404);
        }

        $bussinessShort = $user->getRawOriginal('bussiness');
        $bussinessObj = null;
        if ($bussinessShort) {
            $b = Bussiness::where('short', $bussinessShort)->first();
            $bussinessObj = $b ? ['id' => $b->short, 'name' => $b->name] : null;
        }

        $countryObj = null;
        if ($user->country) {
            $c = Country::where('country_code_char2', $user->country)->first();
            $countryObj = $c ? ['id' => $c->country_id, 'name' => $c->country_name, 'code' => $c->country_code_char2] : null;
        }

        $stateObj = null;
        if ($user->state) {
            $s = State::where('country_code', $user->country)->where('iso2', $user->state)->first();
            $stateObj = $s ? ['id' => $s->state_subdivision_id, 'name' => $s->state_subdivision_name, 'iso2' => $s->iso2] : null;
        }

        $timezoneObj = $user->timezone
            ? ['id' => $user->timezone->id, 'name' => $user->timezone->timezone_name]
            : null;

        // The `manager` column shadows the relation of the same name, so read the eager-loaded relation directly.
        $mgr = $user->getRelationValue('manager');
        $managerObj = $mgr instanceof User ? [
            'id' => $mgr->id,
            'name' => trim($mgr->first_name.' '.$mgr->last_name),
            'email' => $mgr->email,
        ] : null;

        $acm = $user->accountManager instanceof User ? $user->accountManager : null;
        $accountManagerObj = $acm instanceof User ? [
            'id' => $acm->id,
            'name' => trim($acm->first_name.' '.$acm->last_name),
            'email' => $acm->email,
        ] : null;

        return successResponse('', [
            'id' => $user->id,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'full_name' => trim($user->first_name.' '.$user->last_name),
            'email' => $user->email,
            'user_name' => $user->user_name,
            'profile_pic' => $user->profile_pic,
            'company' => $user->company ?? '',
            'bussiness' => $bussinessObj,
            'active' => $user->active ?? 1,
            'email_verified' => $user->email_verified ?? 0,
            'mobile_verified' => $user->mobile_verified ?? 0,
            'is_2fa_enabled' => $user->is_2fa_enabled ?? 0,
            'role' => $user->role,
            'position' => $user->position,
            'company_type' => $user->getRawOriginal('company_type'),
            'company_size' => $user->getRawOriginal('company_size'),
            'address' => $user->address ?? '',
            'town' => $user->town ?? '',
            'country' => $countryObj,
            'state' => $stateObj,
            'zip' => $user->zip ?? '',
            'timezone_id' => $timezoneObj,
            'mobile' => $user->mobile ?? '',
            'mobile_code' => $user->mobile_code ?? '',
            'mobile_country_iso' => $user->mobile_country_iso ?? '',
            'skype' => $user->skype ?? '',
            'manager' => $managerObj,
            'account_manager' => $accountManagerObj,
        ]);
    }

    public function userUpdate(int $id, ClientRequest $request): JsonResponse
    {
        try {
            $user = User::find($id);

            if (! $user) {
                return errorResponse(__('message.user_not_found'), 404);
            }

            // fill() only mass-assigns $fillable columns — role, position, manager,
            // and account_manager aren't in that list, so they're set explicitly here.
            $user->fill($request->only([
                'first_name', 'last_name', 'user_name', 'company', 'zip', 'state', 'town',
                'mobile', 'mobile_country_iso', 'email', 'address', 'timezone_id',
                'mobile_code', 'bussiness', 'company_type', 'company_size',
                'mobile_verified', 'email_verified', 'skype',
            ]));

            if ($request->filled('country')) {
                $user->country = strtoupper((string) $request->input('country'));
            }
            $user->role = $request->input('role');
            $user->position = $request->input('position');
            $user->manager = $request->input('manager');
            $user->account_manager = $request->input('account_manager');

            $user->save();

            return successResponse(__('message.updated-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function getUserSummary(int $id): JsonResponse
    {
        try {
            $user = User::find($id);
            if (! $user) {
                return errorResponse(__('message.user_not_found'), 404);
            }

            $invoices = Invoice::where('user_id', $id)->get();
            $invoiceSum = $this->getTotalInvoice($invoices); // @phpstan-ignore argument.type
            $amountPaid = $this->getAmountPaid($id);
            $balance = $invoiceSum - $amountPaid;
            $currency = getCurrencyForClient($user->country);

            return successResponse('', [
                'invoice_total' => $invoiceSum,
                'amount_paid' => $amountPaid,
                'balance' => $balance,
                'currency' => $currency,
                // Summed across every currency the client holds credit in, to
                // match the tiles beside it (which also total mixed-currency
                // invoices). The Credits tab shows the honest per-currency split.
                'credit_balance' => app(CreditBalanceService::class)->balance($id),
                'credit_balances' => UserCreditBalance::where('user_id', $id)
                    ->orderBy('currency')
                    ->get()
                    ->map(fn ($row): array => ['currency' => $row->currency, 'balance' => (float) $row->balance])
                    ->values(),
                // Kept apart from credit on purpose: this is the client's own
                // money waiting to be allocated, not something we granted them.
                'unapplied_balance' => app(UnappliedPaymentService::class)->balance($id),
                'unapplied_balances' => app(UnappliedPaymentService::class)->balances($id),
                'invoice_count' => $invoices->count(),
                'payment_count' => Payment::where('user_id', $id)->count(),
                'order_count' => Order::where('client', $id)->count(),
                'credit_count' => CreditTransaction::where('user_id', $id)->count(),
            ]);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function getUserInvoices(int $id, Request $request): JsonResponse
    {
        try {
            $limit = $request->input('limit', 15);
            $page = $request->input('page', 1);
            $sortField = $request->input('sort-field', 'date');
            $sortOrder = $request->input('sort-order', 'desc');
            $searchQuery = $request->input('search-query', '');

            $allowedSorts = ['date', 'number', 'grand_total', 'status'];
            if (! in_array($sortField, $allowedSorts, strict: true)) {
                $sortField = 'date';
            }

            $invoices = Invoice::where('user_id', $id)
                ->withCount('orderRelation')
                ->when($searchQuery, function ($query, $search): void {
                    $query->where(function ($q) use ($search): void {
                        $q->where('number', 'like', likePattern($search))
                            ->orWhere('status', 'like', likePattern($search))
                            ->orWhere('currency', 'like', likePattern($search));
                    });
                })
                ->orderByField($sortField, $sortOrder)
                ->paginate($limit, ['*'], 'page', $page);

            $invoices->getCollection()->transform(function ($invoice): array {
                return [
                    'id' => $invoice->id,
                    'number' => $invoice->number,
                    'date' => $invoice->date,
                    'grand_total' => $invoice->grand_total,
                    'paid' => $invoice->paidTotal(),
                    'balance' => $invoice->outstanding(),
                    'currency' => $invoice->currency,
                    'status' => $invoice->status,
                    'type' => $invoice->type,
                    // Same rule as InvoiceController::executeInvoice(): only an
                    // unfulfilled purchase can be executed.
                    'is_executed' => $invoice->order_relation_count > 0 || $invoice->type !== 'purchase',
                ];
            });

            return successResponse('', $invoices);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * The client's credit ledger: the per-currency balances they can actually
     * spend, plus every movement behind them. Without this the ledger is
     * write-only — a receipt banked with no invoice attached writes no payment
     * row, so this is the only screen it ever appears on.
     */
    public function getUserCredits(int $id, Request $request): JsonResponse
    {
        try {
            $limit = $request->input('limit', 15);
            $page = $request->input('page', 1);
            $sortField = $request->input('sort-field', 'created_at');
            $sortOrder = $request->input('sort-order', 'desc');

            $allowedSorts = ['created_at', 'type', 'currency']; // not 'amount' — it is a varchar column, so it would sort lexicographically
            if (! in_array($sortField, $allowedSorts, strict: true)) {
                $sortField = 'created_at';
            }

            $transactions = CreditTransaction::where('user_id', $id)
                ->orderBy($sortField, $sortOrder)
                // Ledger rows land in the same second often enough (a spend
                // right after the grant that funded it) that without this the
                // order between them is whatever the DB feels like.
                ->orderBy('id', $sortOrder)
                ->paginate($limit, ['*'], 'page', $page);

            $invoiceNumbers = Invoice::whereIn('id', $transactions->getCollection()->pluck('invoice_id')->filter())
                ->pluck('number', 'id');

            $transactions->getCollection()->transform(fn ($transaction): array => [
                'id' => $transaction->id,
                'date' => $transaction->created_at,
                'type' => CreditTransaction::typeLabel($transaction->type),
                'amount' => (float) $transaction->amount,
                'currency' => $transaction->currency,
                'invoice_id' => $transaction->invoice_id,
                'invoice_number' => $invoiceNumbers[$transaction->invoice_id] ?? null,
                'note' => $transaction->note,
            ]);

            return successResponse('', $transactions);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Which invoices a payment settled, and how much went to each.
     *
     * @return array<int, array{id: int, number: string, amount: float}>
     */
    private function allocationsOf(Payment $payment): array
    {
        return $payment->allocations
            ->map(fn (PaymentInvoice $allocation): array => [
                'id' => (int) $allocation->invoice_id,
                'number' => (string) ($allocation->invoice->number ?? ''),
                'amount' => (float) $allocation->amount,
            ])
            ->values()
            ->all();
    }

    public function getUserPayments(int $id, Request $request): JsonResponse
    {
        try {
            $limit = $request->input('limit', 15);
            $page = $request->input('page', 1);
            $sortField = $request->input('sort-field', 'created_at');
            $sortOrder = $request->input('sort-order', 'desc');
            $searchQuery = $request->input('search-query', '');

            $allowedSorts = ['created_at', 'amount', 'payment_method', 'payment_status'];
            if (! in_array($sortField, $allowedSorts, strict: true)) {
                $sortField = 'created_at';
            }

            $payments = Payment::where('user_id', $id)
                ->with('allocations.invoice:id,number,currency')
                ->when($searchQuery, function ($query, $search): void {
                    $query->where(function ($q) use ($search): void {
                        $q->where('payment_method', 'like', likePattern($search))
                            ->orWhere('payment_status', 'like', likePattern($search))
                            ->orWhere('amount', 'like', likePattern($search));
                    });
                })
                ->orderBy($sortField, $sortOrder)
                ->paginate($limit, ['*'], 'page', $page);

            // One row per payment, whatever it settled. A payment split across
            // three invoices is still one row — the invoices it paid are listed
            // on it, and anything no invoice claimed shows as unapplied.
            $payments->getCollection()->transform(fn ($payment): array => [
                'id' => $payment->id,
                'invoices' => $this->allocationsOf($payment),
                'date' => $payment->created_at,
                'payment_method' => $payment->payment_method,
                'amount' => $payment->amount,
                'unapplied' => $payment->unapplied(),
                'currency' => $payment->currency ?: $payment->allocations->first()?->invoice?->currency,
                'status' => $payment->payment_status,
            ]);

            return successResponse('', $payments);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function getUserComments(int $id): JsonResponse
    {
        try {
            // the note's writer (updated_by_user_id), not the client it is about
            $comments = Comment::with('author:id,first_name,last_name')
                ->where('user_id', $id)->latest()
                ->get()
                ->map(fn ($c): array => [
                    'id' => $c->id,
                    'description' => $c->description,
                    'meta' => $c->meta,
                    'created_at' => $c->created_at,
                    'updated_at' => $c->updated_at,
                    'author' => HelpdeskActor::noteAuthor($c->author ? trim($c->author->first_name.' '.$c->author->last_name) : null, $c->meta),
                ]);

            return successResponse('', $comments);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function storeUserComment(int $id, Request $request): JsonResponse
    {
        // An empty note is never saved (a 412 names the missing field), nor a link that is not http(s).
        $request->validate([...self::COMMENT_RULES, ...HelpdeskActor::REFERENCE_URL_RULES]);

        try {
            $user = User::find($id);
            // a helpdesk token writes notes on clients only, never on a staff account (as its lookups never return one)
            if (! $user || (HelpdeskScopes::tokenId($request) !== null && $user->role === 'admin')) {
                return errorResponse(__('message.user_not_found'), 404);
            }

            // Optional origin of the note, e.g. {"source": "faveo_helpdesk", "reference": "Ticket #123"},
            // and the helpdesk agent who wrote it (X-Faveo-Agent) when it comes through a helpdesk token.
            $meta = array_filter([
                'source' => $request->filled('source') ? Str::limit(trim((string) $request->input('source')), 64, '') : null,
                'reference' => $request->filled('reference') ? Str::limit(trim((string) $request->input('reference')), 255, '') : null,
                'reference_url' => filter_var($request->input('reference_url'), FILTER_VALIDATE_URL) && preg_match('#^https?://#i', (string) $request->input('reference_url'))
                    ? Str::limit((string) $request->input('reference_url'), 512, '') : null,
                'agent' => HelpdeskScopes::tokenId($request) !== null ? HelpdeskActor::agent($request) : null,
            ]);

            $comment = Comment::create([
                'user_id' => $id,
                'updated_by_user_id' => auth()->id(),
                'description' => $request->input('description'),
                'meta' => $meta === [] ? null : $meta,
            ]);

            if (isset($meta['agent'])) {
                HelpdeskActor::audit($request, 'note_added', $user, ['comment_id' => $comment->id]);
            }

            return successResponse(__('message.saved-successfully'), [
                'id' => $comment->id,
                'description' => $comment->description,
                'meta' => $comment->meta,
                'created_at' => $comment->created_at,
                'updated_at' => $comment->updated_at,
                'author' => HelpdeskActor::noteAuthor(trim(auth()->user() instanceof User ? auth()->user()->first_name.' '.auth()->user()->last_name : ''), $comment->meta),
            ]);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function updateUserComment(int $id, int $commentId, Request $request): JsonResponse
    {
        $request->validate(self::COMMENT_RULES);

        try {
            $comment = Comment::where('id', $commentId)->where('user_id', $id)->firstOrFail();
            $comment->description = $request->input('description');
            $comment->updated_by_user_id = (int) auth()->id();
            $comment->save();

            return successResponse(__('message.updated-successfully'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function deleteUserComment(int $id, int $commentId): JsonResponse
    {
        try {
            Comment::where('id', $commentId)->where('user_id', $id)->firstOrFail()->delete();

            return successResponse(__('message.deleted-successfully'));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function applyUsersFilters(Builder $query, Request $request): Builder
    {
        return $query
            ->when($request->filled('company'), fn ($q) => $q->where('company', 'like', '%'.$request->company.'%')
            )
            ->when($request->filled('country'), fn ($q) => $q->where('country', $request->country)
            )
            ->when($request->filled('industry'), fn ($q) => $q->where('bussiness', $request->industry)
            )
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->role)
            )
            ->when($request->filled('position'), fn ($q) => $q->where('position', $request->position)
            )
            ->when($request->filled('actmanager'), fn ($q) => $q->where('account_manager', $request->actmanager)
            )
            ->when($request->filled('salesmanager'), fn ($q) => $q->where('manager', $request->salesmanager)
            )
            ->when($request->filled('mobile_verified'), fn ($q) => $q->where('mobile_verified', $request->mobile_verified)
            )
            ->when($request->filled('email_verified'), fn ($q) => $q->where('email_verified', $request->email_verified)
            )
            ->when($request->filled('is_2fa_enabled'), fn ($q) => $q->where('is_2fa_enabled', $request->is_2fa_enabled)
            )
            // Exact lookups for integrations; search-query stays a substring search.
            ->when($request->filled('email'), fn ($q) => $q->where(DB::raw('LOWER(email)'), Str::lower(trim((string) $request->input('email')))))
            // clients only: staff and admin accounts are never a helpdesk's customers
            ->when($request->boolean('clients_only'), fn ($q) => $q->where('role', '!=', 'admin'))
            ->when($request->filled('email_domain'), function ($q) use ($request): void {
                $domain = DomainNormalizer::normalize((string) $request->input('email_domain'));
                $domain === null
                    ? $q->whereRaw('1 = 0')
                    : $q->where('email', 'like', '%@'.addcslashes($domain, '%_\\'));
            })
            ->when($request->filled('mobile'), function ($q) use ($request): void {
                $digits = (string) preg_replace('/\D+/', '', (string) $request->input('mobile'));
                if (strlen($digits) < 6) {
                    $q->whereRaw('1 = 0');

                    return;
                }
                $q->where(fn ($q) => $q
                    ->whereRaw("REGEXP_REPLACE(mobile, '[^0-9]', '') = ?", [$digits])
                    ->orWhereRaw("CONCAT(REGEXP_REPLACE(COALESCE(mobile_code, ''), '[^0-9]', ''), REGEXP_REPLACE(mobile, '[^0-9]', '')) = ?", [$digits]));
            })
            ->when($request->filled('organization_id'), fn ($q) => $q->whereIn('id', Organization::liveMemberIdsQuery((int) $request->input('organization_id'))))
            ->when($request->hasAny(['reg_from', 'reg_till']), function ($q) use ($request): void {
                $from = $request->filled('reg_from')
                    ? userDayStart($request->input('reg_from'))
                    : CarbonImmutable::startOfTime();

                $till = $request->filled('reg_till')
                    ? userDayEnd($request->input('reg_till'))
                    : Date::now()->endOfDay();

                $q->whereBetween('created_at', [$from, $till]);
            });
    }

    /**
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function applyUsersSearch(Builder $query, string $search): Builder
    {
        return $query->when($search, function ($q) use ($search): void {
            $q->where(function (\Illuminate\Contracts\Database\Query\Builder $subQuery) use ($search): void {
                $subQuery->where('email', 'like', '%'.$search.'%')
                    ->orWhere(DB::raw('CONCAT(first_name, " ", last_name)'), 'like', '%'.$search.'%')
                    ->orWhere('mobile', 'like', '%'.$search.'%')
                    ->orWhere('country', 'like', '%'.$search.'%');
            });
        });
    }
}
