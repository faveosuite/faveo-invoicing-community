<?php

declare(strict_types=1);

namespace App\Http\Controllers\Common;

use App\Billing\Collections\BillingSettings;
use App\Http\Controllers\Controller;
use App\Model\Common\Setting;
use App\Model\Common\StatusSetting;
use App\Model\Mailjob\Condition;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Settings → Billing → Renewals & reminders: the auto-renewal master switch, the renewal schedule, and the customer reminder and deletion tasks (on/off and days; they run daily). */
class RenewalSettingsController extends Controller
{
    public function show(BillingSettings $settings): JsonResponse
    {
        return successResponse('', [
            'autorenewal_status' => (bool) Setting::find(1)?->autorenewal_status,
            'billing_reminder_days' => $settings->reminderDays(),
            'billing_retry_days' => implode(',', $settings->retryDays()),
            'billing_max_attempts' => $settings->maxAttempts(),
            'auto_renewal_grace_days' => $settings->graceDays(),
            'billing_cancel_days' => $settings->cancelDays(),
            // Reminders and what happens after an order ends: on/off and days set here; they run daily (Kernel).
            'tasks' => Condition::whereIn('job', Condition::BILLING_JOBS)->get()
                ->mapWithKeys(fn (Condition $task): array => [$task->job => ['active' => (bool) $task->active, 'days' => $task->days]]),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'autorenewal_status' => ['sometimes', 'boolean'],
            'billing_reminder_days' => ['nullable', 'integer', 'min:0', 'max:60'],
            'billing_retry_days' => ['nullable', 'string', 'max:32', 'regex:/^\s*\d{1,2}(\s*,\s*\d{1,2})*\s*$/'],
            'billing_max_attempts' => ['nullable', 'integer', 'min:1', 'max:8'],
            'auto_renewal_grace_days' => ['nullable', 'integer', 'min:8', 'max:60'],
            'billing_cancel_days' => ['nullable', 'integer', 'min:9', 'max:120', 'gt:auto_renewal_grace_days'],
            'tasks' => ['sometimes', 'array'],
            'tasks.*.active' => ['sometimes', 'boolean'],
            'tasks.*.days' => ['nullable'],
            'tasks.*.days.*' => ['integer', 'min:0', 'max:3650'],
        ]);

        try {
            if ($request->has('autorenewal_status')) {
                Setting::where('id', 1)->update(['autorenewal_status' => (int) $request->boolean('autorenewal_status')]);
            }
            $schedule = array_filter($request->only(['billing_reminder_days', 'billing_max_attempts', 'auto_renewal_grace_days', 'billing_cancel_days']),
                fn ($v): bool => $v !== null && $v !== '');
            if ($request->has('billing_retry_days')) {
                // Empty is saved as '' (no retries); null in the column means "never set" and gives the default days.
                $schedule['billing_retry_days'] = implode(',', array_map(intval(...), array_filter(explode(',', (string) $request->input('billing_retry_days')), is_numeric(...))));
            }
            $schedule === [] || StatusSetting::query()->update($schedule);
            foreach (array_intersect_key((array) $request->input('tasks', []), array_flip(Condition::BILLING_JOBS)) as $job => $task) {
                Condition::where('job', $job)->update(['active' => (bool) ($task['active'] ?? false)]);
                Condition::saveDays((string) $job, $task['days'] ?? null);
            }

            return successResponse(__('message.updated-successfully'));
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }
}
