<?php

declare(strict_types=1);

namespace App\Model\Notify;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A way notifications go out. Billing only has email today; SMS or in-app would be new rows
 * with their own template sets.
 *
 * @property int $id
 * @property string $channel
 * @property string $lang_key
 * @property string $desc_lang_key
 * @property string $icon
 * @property bool $system_default
 * @property string $template_types short or long: which draft message a new set of this channel starts from
 * @property string $event_listener_class
 * @property string|null $plugin_name
 */
class NotifyChannel extends Model
{
    public const EMAIL = 'email';

    protected $fillable = ['channel', 'lang_key', 'desc_lang_key', 'icon', 'system_default', 'template_types', 'event_listener_class', 'plugin_name'];

    protected $casts = ['system_default' => 'boolean'];

    /**
     * @return HasMany<NotifyTemplateSet, $this>
     */
    public function templateSets(): HasMany
    {
        return $this->hasMany(NotifyTemplateSet::class, 'channel_id');
    }
}
