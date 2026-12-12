<?php

namespace App\Http\Controllers\Front\Cart\Resources;

use App\Model\Payment\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

class CartResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        // Set cart relation on each item so CartItemResource can reach cart->currency
        $this->items?->each(fn ($item) => $item->setRelation('cart', $this->resource)); // @phpstan-ignore property.notFound

        return [
            'id' => $this->id, // @phpstan-ignore property.notFound
            'currency' => $this->currency, // @phpstan-ignore property.notFound
            'currency_symbol' => Currency::where('code', $this->currency)->value('symbol'), // @phpstan-ignore property.notFound
            'items' => CartItemResource::collection($this->whenLoaded('items')),
            'item_count' => $this->itemCount(), // @phpstan-ignore method.notFound
            'subtotal' => currencyFormat($this->subtotal(), $this->currency, includeSymbol: false), // @phpstan-ignore method.notFound,property.notFound
            'coupon_code' => $this->coupon_code, // @phpstan-ignore property.notFound
            'coupon_discount' => currencyFormat($this->coupon_discount, $this->currency, includeSymbol: false), // @phpstan-ignore property.notFound, property.notFound
            'total' => currencyFormat($this->total(), $this->currency, includeSymbol: false), // @phpstan-ignore method.notFound,property.notFound
            // What the plans' offers take off today ("You're saving ₹X today"); null when nothing
            'savings' => ($saving = $this->savings()) > 0 ? currencyFormat($saving, $this->currency, includeSymbol: false) : null, // @phpstan-ignore property.notFound
            'items_removed' => $this->itemsRemoved, // @phpstan-ignore property.notFound
        ];
    }

    private function savings(): float
    {
        return (float) ($this->items?->sum(function ($item): float {
            $offer = $item->plan?->offer($this->currency); // @phpstan-ignore property.notFound

            return $offer && $offer['original_raw'] !== null ? ($offer['original_raw'] - $offer['price_raw']) * (int) $item->quantity : 0.0;
        }) ?? 0);
    }
}
