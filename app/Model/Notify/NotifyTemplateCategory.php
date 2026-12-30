<?php

declare(strict_types=1);

namespace App\Model\Notify;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Groups drafts on the templates page (Account, Payments, ...).
 *
 * @property int $id
 * @property string $category
 * @property string $lang_key
 * @property string $desc_lang_key
 */
class NotifyTemplateCategory extends Model
{
    protected $fillable = ['category', 'lang_key', 'desc_lang_key'];

    /**
     * @return HasMany<NotifyTemplateDraft, $this>
     */
    public function drafts(): HasMany
    {
        return $this->hasMany(NotifyTemplateDraft::class, 'category_id');
    }
}
