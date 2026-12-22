<?php

namespace App\Http\Controllers\User;

use App\Events\UserOrderDelete;
use App\Model\Order\CreditTransaction;
use App\Model\Order\Order;
use App\Model\Order\Payment;
use App\Model\Order\UserCreditBalance;
use App\Model\Product\Subscription;
use App\User;
use DB;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SoftDeleteController extends ClientController
{
    public function softDeletedUsers(Request $request): JsonResponse
    {
        $searchQuery = $request->input('search-query', '');
        $sortOrder = $request->input('sort-order', 'asc');
        $sortField = $request->input('sort-field', 'created_at');
        $limit = $request->input('limit', 10);

        $users = User::select('id', 'first_name', 'last_name', 'email', 'mobile', 'mobile_code', 'country', 'created_at', 'deleted_at')
            ->where(function ($query) use ($searchQuery): void {
                $query->where('email', 'like', '%'.$searchQuery.'%')
                    ->orWhere(DB::raw('CONCAT(first_name, " ", last_name)'), 'like', '%'.$searchQuery.'%')
                    ->orWhere('mobile', 'like', '%'.$searchQuery.'%')
                    ->orWhere('country', 'like', '%'.$searchQuery.'%')
                    ->orWhere('created_at', 'like', '%'.$searchQuery.'%');
            })
            ->when($request->filled('country'), fn ($q) => $q->where('country', $request->input('country')))
            ->when($request->filled('from'), fn ($q) => $q->where('deleted_at', '>=', userDayStart((string) $request->input('from'))))
            ->when($request->filled('till'), fn ($q) => $q->where('deleted_at', '<=', userDayEnd((string) $request->input('till'))))
            ->when($sortField === 'name', function ($query) use ($sortOrder): void {
                $query->orderBy('first_name', $sortOrder)->orderBy('last_name', $sortOrder);
            }, function ($query) use ($sortField, $sortOrder): void {
                $query->orderBy($sortField, $sortOrder);
            })
            ->onlyTrashed()
            ->paginate($limit);

        $users->getCollection()->transform(function ($user) {
            if ($user->country) {
                $name = getCountryByCode($user->country) ?? $user->country;
                $user->setRawAttributes(array_merge($user->getAttributes(), ['country' => $name]), true);
            }

            return $user;
        });

        return successResponse('', $users);
    }

    public function restoreUser(mixed $id): JsonResponse
    {
        /** @var User|null $user */
        $user = User::onlyTrashed()->find($id);

        if (! $user) {
            return errorResponse(__('message.user_not_found'), 404);
        }

        $user->restore();

        return successResponse(__('message.user_restored_successfully'));
    }

    public function permanentDeleteUser(Request $request): JsonResponse
    {
        $ids = $request->input('user_ids', []);

        if (empty($ids)) {
            return errorResponse(__('message.select-a-row'));
        }

        try {
            User::onlyTrashed()->whereIn('id', $ids)->get()->each(function ($user): void {
                // cloud tenants to destroy once the DB delete has committed
                $tenants = $user->order()->whereIn('product', cloudPopupProducts())->get()
                    ->reject(fn (Order $order) => Subscription::where('order_id', $order->id)->where('is_deleted', 1)->exists())
                    ->flatMap(fn (Order $order) => $order->installedDomains()->map(fn ($domain): array => [$domain, $order->id]));

                DB::transaction(function () use ($user): void {
                    // Model deletes, not query deletes: Invoice::delete()/Order::delete() clean up items,
                    // tax lines, links, licenses and gateway auto-renewal.
                    $user->order()->get()->each->delete();
                    $user->invoice()->get()->each->delete();
                    Payment::where('user_id', $user->id)->get()->each(function ($payment): void {
                        $payment->invoices()->detach();
                        $payment->delete();
                    });
                    CreditTransaction::where('user_id', $user->id)->delete();
                    UserCreditBalance::where('user_id', $user->id)->delete();
                    DB::table('free_trial_allowed')->where('user_id', $user->id)->delete();
                    DB::table('third_party_tokens')->where('user_id', $user->id)->delete();
                    DB::table('verification_attempts')->where('user_id', $user->id)->delete();
                    $user->tokens()->delete();
                    $user->subscription()->delete();
                    $user->comments()->delete();
                    \App\Billing\Payments\PaymentMethod::where('user_id', $user->id)->delete();
                    $user->export_details()->delete();
                    $user->userLinkReports()->delete();
                    $user->whatsappUsers()->delete();

                    $user->forceDelete();
                });

                foreach ($tenants as [$domain, $orderId]) {
                    event(new UserOrderDelete($domain, $orderId));
                }
            });

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }
}
