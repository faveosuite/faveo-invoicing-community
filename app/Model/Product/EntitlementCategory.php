<?php

declare(strict_types=1);

namespace App\Model\Product;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A group admins put features under (Core, Channels, Plugins…), in their chosen order.
 * Features hold the name in entitlements.category.
 *
 * @property int $id
 * @property string $name
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class EntitlementCategory extends Model
{
    protected $fillable = ['name', 'sort'];

    /** The category with this name (any case), added at the end of the list when it's new. */
    public static function named(string $name): self
    {
        return self::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
            ?? self::create(['name' => $name, 'sort' => (int) self::max('sort') + 1]);
    }
}
