<?php

declare(strict_types=1);

namespace App\Services;

use App\Model\Order\Order;
use App\Model\Product\Product;
use App\User;

/** Emails about one order: the order's customer, its number, product and page come with every one. */
final class OrderEmails
{
    /** @param  array<string, mixed>  $data  this email's own values */
    public static function send(string $template, Order $order, array $data = []): bool
    {
        $user = User::find($order->client);

        return $user instanceof User && Notifier::send($template, $user, [
            'number' => (string) $order->number,
            'product' => e((string) Product::whereKey($order->product)->value('name')),
            'url' => url('my-order/'.$order->id),
            ...$data,
        ]);
    }
}
