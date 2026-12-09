<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notify;

use App\Http\Controllers\Controller;
use App\Model\Common\Language;
use App\Model\Common\Setting;
use App\Model\Notify\NotifyShortcode;
use App\Model\Notify\NotifyTemplate;
use App\Model\Notify\NotifyTemplateCategory;
use App\Services\EmailLayout;
use App\Services\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The templates inside one template set: list by category, view and edit. */
class NotifyTemplateController extends Controller
{
    /** The set's templates grouped by category, each with its name and description keys. */
    public function getTemplateList(Request $request): JsonResponse
    {
        $request->validate(['set_id' => ['required', 'integer', 'exists:notify_template_sets,id']]);

        $templates = NotifyTemplate::with('draft')->where('set_id', $request->integer('set_id'))->get();

        $categories = NotifyTemplateCategory::orderBy('id')->get()
            ->map(fn (NotifyTemplateCategory $category): array => $category->only(['category', 'lang_key', 'desc_lang_key']) + [
                'templates' => $templates->filter(fn (NotifyTemplate $t): bool => $t->draft?->category_id === $category->id)
                    ->sortBy(fn (NotifyTemplate $t) => $t->draft?->template)
                    ->map(fn (NotifyTemplate $t): array => [
                        'id' => $t->id,
                        'template' => $t->draft?->template,
                        'subject' => $t->subject,
                        'desc_lang_key' => $t->draft?->desc_lang_key,
                    ])->values(),
            ])
            ->filter(fn (array $category): bool => $category['templates']->isNotEmpty())
            ->values();

        return successResponse('', $categories);
    }

    /** A template with its set, its shortcodes (with descriptions) and the draft's default text. */
    public function getTemplateDetails(int $id): JsonResponse
    {
        $template = NotifyTemplate::with(['set', 'draft.shortcodes'])->find($id);
        if (! $template || ! $template->draft) {
            return errorResponse(__('message.template_not_found'));
        }

        $set = $template->set;

        return successResponse('', [
            'template' => $template->only(['id', 'subject', 'content', 'set_id']) + ['template' => $template->draft->template],
            'set' => $set ? $set->only(['id', 'name', 'template_language']) + ['language_name' => trim((string) Language::where('locale', $set->template_language)->value('name'))] : null,
            'shortcodes' => $template->draft->shortcodes->map(fn (NotifyShortcode $code): array => $code->only(['shortcode', 'desc_lang_key']))->values(),
            'default' => ['subject' => $template->draft->subject, 'content' => $template->draft->long_message],
        ]);
    }

    /**
     * The email as it will be sent: the typed (unsaved) subject and content in the shared layout,
     * filled with the site's own values and a sample name. Placeholders only known when the email
     * is sent (order number, amount...) stay as {{placeholder}}.
     */
    public function previewTemplate(int $id, Request $request): JsonResponse
    {
        $request->validate(['subject' => ['required', 'string', 'max:255'], 'content' => ['required', 'string']]);

        $template = NotifyTemplate::with('draft')->find($id);
        if (! $template || ! $template->draft) {
            return errorResponse(__('message.template_not_found'));
        }

        $setting = Setting::firstOrFail();
        $values = Notifier::commonValues($setting, 'Ann Lee', 'ann@example.com', firstName: 'Ann');

        $subject = Notifier::fill((string) $request->input('subject'), $values);
        $title = html_entity_decode($subject, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return successResponse('', [
            'subject' => $title,
            'html' => EmailLayout::render(Notifier::fill((string) $request->input('content'), $values), $values, $template->draft->audience === 'admin', $setting, $title)['html'],
        ]);
    }

    public function updateTemplate(int $id, Request $request): JsonResponse
    {
        $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
        ]);

        $template = NotifyTemplate::find($id);
        if (! $template) {
            return errorResponse(__('message.template_not_found'));
        }

        $template->update($request->only(['subject', 'content']));

        return successResponse(__('message.template_saved'), $template);
    }
}
