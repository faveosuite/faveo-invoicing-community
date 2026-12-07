<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notify;

use App\Http\Controllers\Controller;
use App\Model\Notify\NotifyTemplateCategory;
use App\Model\Notify\NotifyTemplateDraft;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Notification alerts: which emails are sent. One switch per email, applied in every template set.
 * Who receives an email is fixed by the email itself (customer or admin).
 */
class NotifyAlertController extends Controller
{
    /** Every email by category, with who receives it and whether it is sent. */
    public function getAlerts(): JsonResponse
    {
        $categories = NotifyTemplateCategory::with(['drafts' => fn ($q) => $q->orderBy('template')])->orderBy('id')->get()
            ->filter(fn (NotifyTemplateCategory $category): bool => $category->drafts->isNotEmpty())
            ->map(fn (NotifyTemplateCategory $category): array => $category->only(['category', 'lang_key']) + [
                'alerts' => $category->drafts->map(fn (NotifyTemplateDraft $draft): array => $draft->only([
                    'id', 'template', 'subject', 'desc_lang_key', 'audience', 'active',
                ]))->values()->all(),
            ])
            ->values();

        return successResponse('', $categories);
    }

    /** Saves the whole page at once: which recipients get each alert's email. */
    public function updateAlerts(Request $request): JsonResponse
    {
        $request->validate([
            'alerts' => ['required', 'array'],
            'alerts.*.id' => ['required', 'integer', 'exists:notify_template_drafts,id'],
            'alerts.*.active' => ['required', 'boolean'],
        ]);

        foreach ($request->input('alerts') as $alert) {
            NotifyTemplateDraft::whereKey($alert['id'])->update(['active' => (bool) $alert['active']]);
        }

        return successResponse(__('message.alert_saved'));
    }
}
