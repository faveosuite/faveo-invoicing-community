<?php

declare(strict_types=1);

namespace App\Model\Notify;

use App\Model\Common\Setting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A full copy of a channel's templates in one language. Several sets may share a language;
 * only one of them is active at a time. The default set is the last fallback.
 *
 * @property int $id
 * @property string $name
 * @property bool $active
 * @property bool $is_default
 * @property string $template_language
 * @property int $channel_id
 * @property-read NotifyChannel|null $channel
 */
class NotifyTemplateSet extends Model
{
    protected $fillable = ['name', 'active', 'is_default', 'template_language', 'channel_id'];

    protected $casts = ['active' => 'boolean', 'is_default' => 'boolean'];

    /**
     * @return BelongsTo<NotifyChannel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(NotifyChannel::class, 'channel_id');
    }

    /**
     * @return HasMany<NotifyTemplate, $this>
     */
    public function templatesOfSet(): HasMany
    {
        return $this->hasMany(NotifyTemplate::class, 'set_id');
    }

    /**
     * The set to send from: the active set in the recipient's language, else the active set in
     * the site's default language, else the channel's default set. Latest set wins a tie.
     */
    public static function forLanguage(?string $language, string $channel = NotifyChannel::EMAIL): ?self
    {
        $ofChannel = fn () => static::whereHas('channel', fn ($q) => $q->where('channel', $channel));
        $activeIn = fn (?string $lang): ?self => $lang ? $ofChannel()->where('active', true)->where('template_language', $lang)->latest('id')->first() : null;

        return $activeIn($language)
            ?? $activeIn(Setting::where('id', 1)->value('content'))
            ?? $ofChannel()->where('is_default', true)->first();
    }
}
