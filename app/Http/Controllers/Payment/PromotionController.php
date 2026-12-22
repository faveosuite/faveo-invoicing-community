<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Order\InvoiceController;
use App\Http\Requests\Payment\PromotionRequest;
use App\Model\Order\Invoice;
use App\Model\Payment\PromoProductRelation;
use App\Model\Payment\Promotion;
use App\Model\Payment\PromotionType;
use App\Model\Product\Product;
use DB;
use Exception;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;

class PromotionController extends BasePromotionController
{
    private const DB_DATETIME = 'Y-m-d H:i:s';

    /**
     * @var Promotion
     */
    public $promotion;

    /**
     * @var Product
     */
    public $product;

    /**
     * @var PromoProductRelation
     */
    public $promoRelation;

    /**
     * @var PromotionType
     */
    public $type;

    /**
     * @var Invoice
     */
    public $invoice;

    public function __construct()
    {
        $promotion = new Promotion;
        $this->promotion = $promotion;

        $product = new Product;
        $this->product = $product;

        $promoRelation = new PromoProductRelation;
        $this->promoRelation = $promoRelation;

        $type = new PromotionType;
        $this->type = $type;

        $invoice = new Invoice;
        $this->invoice = $invoice;
    }

    public function checkNumberOfUses(mixed $code): string
    {
        try {
            /** @var Promotion $promotion */
            $promotion = $this->promotion->where('code', $code)->first();

            return $promotion->isUsedUp() ? 'fails' : 'success';
        } catch (Exception) {
            throw new Exception(__('message.find-cost-error'));
        }
    }

    public function checkExpiry(mixed $code): ?string
    {
        try {
            /** @var Promotion $promotion */
            $promotion = $this->promotion->where('code', $code)->first();
            $start = $promotion->start;
            $end = $promotion->expiry;
            $now = Date::now()->format(self::DB_DATETIME);
            $inv_cont = new InvoiceController;

            return $inv_cont->getExpiryStatus($start, $end, $now);
        } catch (Exception) {
            throw new Exception(__('message.check-expiry'));
        }
    }

    public function getAllPromotions(Request $request): JsonResponse
    {
        $searchQuery = $request->input('search-query', '');
        $sortOrder = $request->input('sort-order') === 'asc' ? 'asc' : 'desc';
        $sortField = $request->input('sort-field', 'created_at');
        $limit = $request->input('limit', 10);

        // type holds the promotion type's id, and products live in a pivot — sort both by name.
        $sortColumns = [
            'code' => 'promotions.code',
            'uses' => 'promotions.uses',
            'start' => 'promotions.start',
            'expiry' => 'promotions.expiry',
            'created_at' => 'promotions.created_at',
            'type' => PromotionType::select('name')->whereColumn('promotion_types.id', 'promotions.type'),
            'products' => Product::selectRaw('MIN(products.name)')
                ->join('promo_product_relations', 'promo_product_relations.product_id', '=', 'products.id')
                ->whereColumn('promo_product_relations.promotion_id', 'promotions.id'),
        ];
        $sortBy = $sortColumns[$sortField] ?? 'promotions.created_at';

        $promotions = Promotion::with([
            'promotionType:id,name',
            'products' => function ($q): void {
                $q->select('products.id', 'products.name');
            },
        ])
            ->when($searchQuery, function ($q) use ($searchQuery): void {
                $q->where(function (Builder $query) use ($searchQuery): void {
                    $query->where('code', 'like', likePattern($searchQuery))
                        ->orWhereHas('products', function (Builder $q) use ($searchQuery): void {
                            $q->where('name', 'like', likePattern($searchQuery));
                        })
                        ->orWhereHas('promotionType', function (Builder $q) use ($searchQuery): void {
                            $q->where('name', 'like', likePattern($searchQuery));
                        });
                });
            })
            ->when($request->filled('type'), fn ($q) => $q->where('promotions.type', $request->input('type')))
            ->when($request->filled('product_id'), fn ($q) => $q->whereHas('relation', fn ($r) => $r->where('product_id', $request->input('product_id'))))
            ->when($request->filled('state'), fn ($q) => $this->inState($q, (string) $request->input('state')))
            ->orderBy($sortBy, $sortOrder)
            ->paginate($limit);

        $promotions->getCollection()->each(fn (Promotion $promotion) => $promotion->setAttribute('state', $promotion->state()));

        return successResponse('', $promotions);
    }

    /**
     * Promotion::state() as a query. An expiry before 1000-01-01 is the old "no expiry" zero date.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Promotion>  $query
     */
    private function inState(\Illuminate\Database\Eloquent\Builder $query, string $state): void
    {
        $now = Date::now();

        if ($state === 'expired') {
            $query->where('expiry', '>', '1000-01-01')->where('expiry', '<', $now);

            return;
        }

        $query->where(fn ($q) => $q->whereNull('expiry')->orWhere('expiry', '<', '1000-01-01')->orWhere('expiry', '>=', $now))
            ->when($state === 'upcoming', fn ($q) => $q->where('start', '>', $now))
            ->when($state === 'active', fn ($q) => $q->where(fn ($s) => $s->whereNull('start')->orWhere('start', '<=', $now)));
    }

    public function getPromotion(mixed $promotionId, Request $request): JsonResponse
    {
        try {
            $promotion = Promotion::with([
                'promotionType:id,name',
                'products' => function ($q): void {
                    $q->select('products.id', 'products.name');
                },
            ])
                ->findOrFail($promotionId);

            return successResponse('', $promotion);
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function updatePromotionCode(mixed $promotionId, PromotionRequest $request): JsonResponse
    {
        try {
            /** @var Promotion $promotion */
            $promotion = Promotion::findOrFail($promotionId);

            $start = Date::parse($request->input('start'))->format(self::DB_DATETIME);
            $expiry = Date::parse($request->input('expiry'))->format(self::DB_DATETIME);

            // Update promotion fields
            $promotion->update([
                'code' => $request->input('code'),
                'type' => $request->input('type'),
                'value' => $request->input('type') == 2
                    ? intval($request->input('value'))
                    : intval($request->input('value')).'%',
                'currency' => $request->input('type') == 2 ? $request->input('currency') : null,
                'uses' => $request->input('uses'),
                'start' => $start,
                'expiry' => $expiry,
            ]);

            // Delete old product relation
            PromoProductRelation::where('promotion_id', $promotion->id)->delete();

            // Create new product relation
            PromoProductRelation::create([
                'promotion_id' => $promotion->id,
                'product_id' => $request->input('applied'),
            ]);

            return successResponse(__('message.updated-successfully'));
        } catch (UniqueConstraintViolationException) {
            return errorResponse(__('message.coupon-code-exists'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function promotionCodeCreate(PromotionRequest $request): JsonResponse
    {
        try {
            // Format start and expiry dates
            $start = Date::parse($request->input('start'))->format(self::DB_DATETIME);
            $expiry = Date::parse($request->input('expiry'))->format(self::DB_DATETIME);

            // Create the promotion
            $promotion = Promotion::create([
                'code' => $request->input('code'),
                'type' => $request->input('type'),
                'value' => $request->input('type') == 1
                    ? intval($request->input('value')).'%'
                    : intval($request->input('value')),
                'currency' => $request->input('type') == 2 ? $request->input('currency') : null,
                'uses' => $request->input('uses'),
                'start' => $start,
                'expiry' => $expiry,
            ]);

            // Create the product relation
            PromoProductRelation::create([
                'promotion_id' => $promotion->id,
                'product_id' => $request->input('applied'),
            ]);

            return successResponse(__('message.created-successfully'));
        } catch (UniqueConstraintViolationException) {
            return errorResponse(__('message.coupon-code-exists'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function deleteBulkPromotions(Request $request): JsonResponse
    {
        $ids = $request->input('select', []);

        if (empty($ids)) {
            return errorResponse(__('message.select-a-row'));
        }

        try {
            DB::transaction(function () use ($ids): void {
                $promotions = Promotion::whereIn('id', $ids)->get();

                foreach ($promotions as $promotion) {
                    $promotion->delete();
                }
            });

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }
}
