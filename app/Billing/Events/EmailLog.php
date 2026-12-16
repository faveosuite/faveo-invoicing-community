<?php

declare(strict_types=1);

namespace App\Billing\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/** Billing emails already sent, keyed so the same email for the same fact is sent once. */
class EmailLog extends Model
{
    public $timestamps = false;

    protected $table = 'billing_email_log';

    protected $fillable = ['template', 'dedupe_key', 'user_id', 'sent_at'];

    /** True when this caller may send the email (first claim); false when it was already sent. */
    public static function claim(string $template, string $dedupeKey, int $userId): bool
    {
        try {
            self::create(['template' => $template, 'dedupe_key' => $dedupeKey, 'user_id' => $userId, 'sent_at' => now()]);

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }
}
