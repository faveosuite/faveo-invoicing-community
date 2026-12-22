<?php

declare(strict_types=1);

namespace App\Services\Organization;

use App\Model\Organization\Organization;
use App\User;
use Illuminate\Validation\Rule;

/**
 * An organisation's sales manager: who may be one (staff only), and the activity line written
 * when it changes. The line keeps the names as they were, so it still reads right after a
 * staff member is renamed or deleted.
 */
final class SalesManagerChange
{
    public const DESCRIPTION = 'Organisation sales manager changed';

    /** The organisation column (and request field) holding the sales manager's user id. */
    public const FIELD = Organization::SALES_MANAGER_ID;

    /**
     * Rules for sales_manager_id on create and update: absent, null (none) or a staff user's id.
     *
     * @return list<mixed>
     */
    public static function rules(): array
    {
        return ['sometimes', 'nullable', 'integer', Rule::exists('users', 'id')->where('role', 'admin')];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        $message = (string) __('organizations.sales_manager_not_staff');

        return [self::FIELD.'.integer' => $message, self::FIELD.'.exists' => $message];
    }

    /**
     * Activity properties for a change from one sales manager to another (either may be none).
     *
     * @return array{from: array{id: int, name: string, email: string}|null, to: array{id: int, name: string, email: string}|null}
     */
    public static function properties(?int $fromId, ?int $toId): array
    {
        $users = User::withTrashed()->whereIn('id', array_filter([$fromId, $toId]))->get(['id', 'first_name', 'last_name', 'email'])->keyBy('id');

        return [
            'from' => OrganizationPresenter::staff($fromId !== null ? $users->get($fromId) : null),
            'to' => OrganizationPresenter::staff($toId !== null ? $users->get($toId) : null),
        ];
    }

    /**
     * The activity line staff read ("Sales manager changed: A → B"), or null for any other entry.
     *
     * @param  array<string, mixed>  $properties
     */
    public static function summary(string $description, array $properties): ?string
    {
        if ($description !== self::DESCRIPTION) {
            return null;
        }
        $from = self::label($properties['from'] ?? null);
        $to = self::label($properties['to'] ?? null);
        $key = match (true) {
            $from === null => 'organizations.activity_sales_manager_set',
            $to === null => 'organizations.activity_sales_manager_cleared',
            default => 'organizations.activity_sales_manager_changed',
        };

        return (string) __($key, ['from' => (string) $from, 'to' => (string) $to]);
    }

    private static function label(mixed $staff): ?string
    {
        if (! is_array($staff)) {
            return null;
        }
        $name = trim((string) ($staff['name'] ?? ''));
        $email = (string) ($staff['email'] ?? '');

        return trim(($name !== '' ? $name.' ' : '').'<'.$email.'>');
    }
}
