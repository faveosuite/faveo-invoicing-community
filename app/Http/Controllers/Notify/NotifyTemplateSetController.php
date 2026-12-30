<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notify;

use App\Http\Controllers\Controller;
use App\Model\Common\Language;
use App\Model\Notify\NotifyChannel;
use App\Model\Notify\NotifyTemplateSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Template sets of the email channel: one full copy of every email per set, in one language.
 * Rules follow Faveo Helpdesk's Notify module: one active set per language; the default set
 * and active sets can't be deleted; turning the last active set off turns the default back on.
 */
class NotifyTemplateSetController extends Controller
{
    public function getTemplateSetList(Request $request): JsonResponse
    {
        $search = (string) $request->input('search-query', '');
        $sortField = in_array($request->input('sort-field'), ['name', 'active', 'template_language'], true) ? $request->input('sort-field') : 'name';
        $sortOrder = $request->input('sort-order') === 'desc' ? 'desc' : 'asc';

        $sets = $this->emailSets()
            ->when($search, fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', likePattern($search))->orWhere('template_language', 'like', likePattern($search))))
            ->orderBy($sortField, $sortOrder)
            ->paginate((int) $request->input('limit', 10));

        $languages = Language::pluck('name', 'locale');
        $sets->getCollection()->transform(fn (NotifyTemplateSet $set): array => $set->only(['id', 'name', 'active', 'is_default', 'template_language'])
            + ['language_name' => trim((string) ($languages[$set->template_language] ?? $set->template_language))]);

        return successResponse('', $sets);
    }

    /** What the create form offers: the enabled languages, and the sets a new one can copy. */
    public function getTemplateSetOptions(): JsonResponse
    {
        return successResponse('', [
            'languages' => Language::where('status', 1)->orderBy('name')->get(['locale', 'name']),
            'sets' => $this->emailSets()->orderByDesc('is_default')->orderBy('name')->get(['id', 'name', 'template_language']),
        ]);
    }

    /** A new set is a copy of an existing one; it starts active when its language has no active set yet. */
    public function createTemplateSet(Request $request): JsonResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:50'],
            'template_language' => ['required', 'string', 'exists:languages,locale'],
            'parent_template_set' => ['required', 'integer', 'exists:notify_template_sets,id'],
        ]);

        $parent = NotifyTemplateSet::findOrFail($request->integer('parent_template_set'));
        $language = (string) $request->input('template_language');

        $set = DB::transaction(function () use ($request, $parent, $language): NotifyTemplateSet {
            $set = NotifyTemplateSet::create([
                'name' => $request->input('name'),
                'template_language' => $language,
                'channel_id' => $parent->channel_id,
                'active' => ! $this->emailSets()->where('template_language', $language)->where('active', true)->exists(),
            ]);
            foreach ($parent->templatesOfSet as $template) {
                $template->replicate()->fill(['set_id' => $set->id])->save();
            }

            return $set;
        });

        return successResponse(__('message.template_set_created'), $set);
    }

    /** Toggles the set. Activating turns off the other sets of its language. */
    public function activateTemplateSet(int $id): JsonResponse
    {
        $set = NotifyTemplateSet::findOrFail($id);

        if (! $set->active) {
            DB::transaction(function () use ($set): void {
                $set->update(['active' => true]);
                $this->emailSets()->where('id', '<>', $set->id)->where('template_language', $set->template_language)->update(['active' => false]);
            });

            return successResponse(__('message.template_set_activated'));
        }

        $set->update(['active' => false]);
        if (! $this->emailSets()->where('active', true)->exists()) {
            $this->emailSets()->where('is_default', true)->update(['active' => true]);

            return successResponse(__('message.template_set_deactivated_default_active'));
        }

        return successResponse(__('message.template_set_deactivated'));
    }

    public function deleteTemplateSet(int $id): JsonResponse
    {
        $set = NotifyTemplateSet::findOrFail($id);
        if ($set->is_default || $set->active) {
            return errorResponse(__('message.template_set_delete_blocked'));
        }

        $set->delete(); // its templates go with it (cascade)

        return successResponse(__('message.template_set_deleted'));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<NotifyTemplateSet>
     */
    private function emailSets(): \Illuminate\Database\Eloquent\Builder
    {
        return NotifyTemplateSet::whereHas('channel', fn ($q) => $q->where('channel', NotifyChannel::EMAIL));
    }
}
