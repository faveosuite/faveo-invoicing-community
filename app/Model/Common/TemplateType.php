<?php

namespace App\Model\Common;

use App\BaseModel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property int|null $selected_template_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Template|null $selectedTemplate
 * @property-read Collection<int, Template> $templates
 * @property-read int|null $templates_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TemplateType newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TemplateType newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TemplateType query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TemplateType whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TemplateType whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TemplateType whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TemplateType whereSelectedTemplateId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TemplateType whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class TemplateType extends BaseModel
{
    /**
     * @return BelongsTo<Template, $this>
     */
    public function selectedTemplate(): BelongsTo
    {
        return $this->belongsTo(Template::class, 'selected_template_id');
    }

    /**
     * @return HasMany<Template, $this>
     */
    public function templates(): HasMany
    {
        return $this->hasMany(Template::class, 'type');
    }

    public static function getSelectedTemplate(string $name): ?Template
    {
        $type = static::where('name', $name)->first(['id', 'selected_template_id']);
        if (! $type) {
            return null;
        }

        $selected = $type->selected_template_id ? Template::find($type->selected_template_id) : null;
        $ownFirst = Template::where('type', $type->id)->orderBy('id')->first();

        // A selection that belongs to another type (the settings page lists every template) would
        // send the wrong mail, e.g. an "instance ready" mail as the invoice. Use the type's own
        // template instead; a selection is only kept across types when the type has none of its own.
        // The column "type" is shadowed by the type() relation on Template, so read the raw value.
        if ($selected !== null && (int) $selected->getRawOriginal('type') !== $type->id && $ownFirst !== null) {
            return $ownFirst;
        }

        // Fresh installs seed templates after the migration that fills selected_template_id,
        // so a type can have templates but no selection; fall back to its first template.
        return $selected ?? $ownFirst;
    }
}
