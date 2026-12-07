<?php

declare(strict_types=1);

namespace App\Model\Notify;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A placeholder admins can put in a template, e.g. {{name}}. The sender fills it from the
 * value passed under key_name.
 *
 * @property int $id
 * @property string $key_name
 * @property string $shortcode
 * @property string $desc_lang_key
 * @property string|null $plugin_name
 */
class NotifyShortcode extends Model
{
    protected $fillable = ['key_name', 'shortcode', 'desc_lang_key', 'plugin_name'];

    /**
     * @return BelongsToMany<NotifyTemplateDraft, $this>
     */
    public function templateDrafts(): BelongsToMany
    {
        return $this->belongsToMany(NotifyTemplateDraft::class, 'notify_shortcode_notify_template_draft', 'shortcode_id', 'template_id')->withTimestamps();
    }
}
