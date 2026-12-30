<?php

namespace App\Http\Controllers;

use App\Model\CloudDataCenters;
use App\Model\Payment\Plan;
use App\Model\Product\Product;
use App\Services\Payment\FreeTrialService;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Logger;
use RuntimeException;
use Throwable;

/** Starting a free trial: the same endpoint for the menu, the home page and the store card. */
class FreeTrailController extends Controller
{
    public function __construct(
        private readonly FreeTrialService $freeTrialService,
    ) {
    }

    public function startTrial(Request $request): JsonResponse
    {
        $request->validate([
            'domain' => ['nullable', 'regex:/^[a-zA-Z0-9]([a-zA-Z0-9-]*[a-zA-Z0-9])?$/'],
            'product_id' => ['required', 'integer'],
        ], [
            'domain.regex' => __('validation.special_characters_not_allowed'),
        ]);

        $product = Product::find($request->integer('product_id'));
        if (! $product instanceof Product) {
            return errorResponse(__('message.cannot_find_product'));
        }

        /** @var User $user */
        $user = auth()->user();

        try {
            $result = $this->freeTrialService->start($user, $product, $request->input('domain'));
            $cloud = $result['cloud'];
            if ($cloud === null) {
                return successResponse(__('message.free_trial_started'), ['order_id' => $result['order_id']]);
            }

            // The cloud sends installationUrl as a ready-made <a> tag — keep only the address.
            $siteUrl = trim(strip_tags((string) ($cloud['installationUrl'] ?? '')));

            return successResponse(__('message.free_trial_started'), array_merge($cloud, [
                'order_id' => $result['order_id'],
                // Site is up either way; on "success_with_warning" the license install failed.
                'warning' => ($cloud['status'] ?? '') === 'success_with_warning',
                'site_url' => $siteUrl === '' || preg_match('#^https?://#i', $siteUrl) ? $siteUrl : 'https://'.$siteUrl,
                'reason' => trim(strip_tags((string) ($cloud['reason'] ?? ''))),
            ]));
        } catch (RuntimeException $e) {
            return errorResponse($e->getMessage());
        } catch (Throwable $e) {
            Logger::exception($e);

            return errorResponse(__('message.cannot_generate_freetrial_cloud_instance'));
        }
    }

    /** The products offering a free trial, for the trial window. */
    public function trialProducts(): JsonResponse
    {
        $trials = Plan::query()->activeTrial()->with('productRelation:id,name')->orderBy('product')->get();
        $cloud = cloudPopupProducts();
        $userId = auth()->id();

        $products = $trials->map(fn (Plan $plan): array => [
            'id' => (int) $plan->product,
            'name' => $plan->productRelation->name ?? '',
            'days' => (int) $plan->days,
            'is_cloud' => in_array($plan->product, $cloud),
            'used' => $userId !== null && FreeTrialService::used((int) $userId, (int) $plan->product),
        ])->values();

        return successResponse('', [
            'cloud_subdomain' => cloudSubDomain() ?? '',
            'data_centers' => $products->contains('is_cloud', true)
                ? CloudDataCenters::select('id', 'cloud_countries', 'cloud_state', 'cloud_city')->get()
                    ->map(fn ($dc): array => [
                        'id' => $dc->id,
                        'name' => implode(', ', array_filter([$dc->cloud_city, $dc->cloud_state, $dc->cloud_countries])),
                    ])->values()
                : [],
            'products' => $products,
        ]);
    }
}
