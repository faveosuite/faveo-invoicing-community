<?php

declare(strict_types=1);

namespace App\Model\Common;

use App\Traits\SystemActivityLogsTrait;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

/**
 * @property int $id
 * @property string|null $name
 * @property string|null $script
 * @property list<string>|null $allowed_domains
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $on_registration
 * @property int $on_every_page
 * @property int $non_authenticated
 * @property-read Collection<int, Activity> $activitiesAsSubject
 * @property-read int|null $activities_as_subject_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript whereNonAuthenticated($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript whereOnEveryPage($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript whereOnRegistration($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript whereScript($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ChatScript whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class ChatScript extends Model
{
    use SystemActivityLogsTrait;

    /** A domain, or every subdomain of one: static.example.com, *.example.com, example.com:8443 */
    private const string DOMAIN = '(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}(?::\d{1,5})?';

    protected $table = 'chat_scripts';

    protected $fillable = ['name', 'script', 'allowed_domains', 'on_registration', 'on_every_page'];

    protected $casts = ['allowed_domains' => 'array'];

    protected string $logName = 'chat-script';

    protected string $logNameColumn = 'name';

    /**
     * @var array<mixed>
     */
    protected array $logAttributes = [
        'name', 'script', 'allowed_domains', 'on_registration', 'on_every_page',
    ];

    /**
     * @var array<mixed>
     */
    protected array $logUrl = [
        'segments' => ['admin', 'settings', 'widgets', 'analytics', ':id', 'edit'],
    ];

    /**
     * @return array<mixed>
     */
    protected function getMappings(): array
    {
        return [
            'name' => ['Name', fn ($value) => $value],
            'script' => ['Script', fn ($value) => $value],
            'allowed_domains' => ['Allowed Domains', fn ($value): string => implode(', ', (array) $value)],
            'on_registration' => ['On Registration', fn ($value): array|string => (int) $value === 1 ? __('message.active') : __('message.inactive')],
            'on_every_page' => ['On Every Page', fn ($value): array|string => (int) $value === 1 ? __('message.active') : __('message.inactive')],
        ];
    }

    /**
     * The domains typed by the admin, one per line or separated by commas. A pasted link is cut
     * down to its domain; anything else is returned as typed, for isDomain() to refuse.
     *
     * @return list<string>
     */
    public static function splitDomains(?string $text): array
    {
        $domains = preg_split('/[\s,]+/', strtolower((string) $text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(preg_replace('#^(?:(?:https?|wss?):)?//([^/?\#]+).*$#', '$1', $domains)));
    }

    public static function isDomain(string $domain): bool
    {
        return preg_match('/^(?:\*\.)?'.self::DOMAIN.'$/D', $domain) === 1;
    }

    /**
     * Every domain this script may load from: those in its own code, plus the ones the admin added.
     *
     * @return list<string>
     */
    public function cspDomains(): array
    {
        $code = strtolower(str_replace('\\/', '/', (string) $this->script));
        preg_match_all('#//('.self::DOMAIN.')(?![a-z0-9.-])#', $code, $found);

        return array_values(array_unique([
            ...$found[1],
            ...array_filter($this->allowed_domains ?? [], self::isDomain(...)),
        ]));
    }
}
