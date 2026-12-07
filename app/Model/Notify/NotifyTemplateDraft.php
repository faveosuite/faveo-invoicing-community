<?php

declare(strict_types=1);

namespace App\Model\Notify;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One kind of notification (welcome mail, invoice mail, ...) with its default text. Every
 * template set has a template made from it; "reset to default" puts this text back.
 *
 * @property int $id
 * @property string $template key the code sends by, e.g. welcome_mail
 * @property string $desc_lang_key
 * @property string $subject
 * @property string $long_message
 * @property string $short_message
 * @property int $category_id
 * @property bool $active admins can turn the email off
 * @property string $audience customer or admin: who the email is for
 * @property-read NotifyTemplateCategory|null $templateCategory
 */
class NotifyTemplateDraft extends Model
{
    protected $fillable = ['template', 'desc_lang_key', 'subject', 'long_message', 'short_message', 'category_id', 'active', 'audience'];

    protected $casts = ['active' => 'boolean'];

    /**
     * @return BelongsTo<NotifyTemplateCategory, $this>
     */
    public function templateCategory(): BelongsTo
    {
        return $this->belongsTo(NotifyTemplateCategory::class, 'category_id');
    }

    /**
     * @return BelongsToMany<NotifyShortcode, $this>
     */
    public function shortcodes(): BelongsToMany
    {
        return $this->belongsToMany(NotifyShortcode::class, 'notify_shortcode_notify_template_draft', 'template_id', 'shortcode_id')->withTimestamps();
    }

    /**
     * @return HasMany<NotifyTemplate, $this>
     */
    public function templates(): HasMany
    {
        return $this->hasMany(NotifyTemplate::class, 'template_id');
    }
}
