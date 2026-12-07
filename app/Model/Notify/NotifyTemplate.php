<?php

declare(strict_types=1);

namespace App\Model\Notify;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A draft's text inside one template set: what is actually sent.
 *
 * @property int $id
 * @property string $subject
 * @property string $content
 * @property string|null $reply_to
 * @property int $template_id
 * @property int $set_id
 * @property-read NotifyTemplateDraft|null $draft
 * @property-read NotifyTemplateSet|null $set
 */
class NotifyTemplate extends Model
{
    protected $fillable = ['subject', 'content', 'reply_to', 'template_id', 'set_id'];

    /**
     * @return BelongsTo<NotifyTemplateDraft, $this>
     */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(NotifyTemplateDraft::class, 'template_id');
    }

    /**
     * @return BelongsTo<NotifyTemplateSet, $this>
     */
    public function set(): BelongsTo
    {
        return $this->belongsTo(NotifyTemplateSet::class, 'set_id');
    }

    /**
     * The template to send for $template (a draft key such as welcome_mail) to someone using
     * $language: from their language's set, else the default set when that set lacks it.
     */
    public static function for(string $template, ?string $language = null): ?self
    {
        $inSet = fn (?NotifyTemplateSet $set): ?self => $set
            ? $set->templatesOfSet()->whereHas('draft', fn ($q) => $q->where('template', $template))->first()
            : null;

        return $inSet(NotifyTemplateSet::forLanguage($language))
            ?? $inSet(NotifyTemplateSet::where('is_default', true)->whereHas('channel', fn ($q) => $q->where('channel', NotifyChannel::EMAIL))->first());
    }
}
