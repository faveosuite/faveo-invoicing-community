<?php

declare(strict_types=1);

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Services\GeoLocation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Settings → Third-Party Integrations → Geolocation: the MaxMind licence key and the country database it downloads. */
class GeoLocationSettingsController extends Controller
{
    public function show(GeoLocation $geo): JsonResponse
    {
        return successResponse('', $this->state($geo));
    }

    /** Save a key MaxMind accepts; a rejected one is not saved. */
    public function save(Request $request, GeoLocation $geo): JsonResponse
    {
        $key = trim((string) $request->validate(['license_key' => ['required', 'string', 'max:100']])['license_key']);

        $error = $geo->checkKey($key);
        if ($error !== '') {
            throw ValidationException::withMessages(['license_key' => $error]);
        }
        GeoLocation::saveSetting('license_key', $key);

        return successResponse(__('message.maxmind_key_saved'), $this->state($geo));
    }

    /** Forget the key; a downloaded database is kept until it is 30 days old. */
    public function destroy(GeoLocation $geo): JsonResponse
    {
        GeoLocation::saveSetting('license_key', null);

        return successResponse(__('message.maxmind_key_removed'), $this->state($geo));
    }

    /** Download the database now, as the weekly geo:update-database does. */
    public function update(GeoLocation $geo): JsonResponse
    {
        $key = GeoLocation::licenseKey();
        if ($key === '') {
            return errorResponse(__('message.maxmind_key_missing'));
        }

        set_time_limit(300); // the City database is about 60 MB
        $error = $geo->update($key);
        GeoLocation::recordUpdate($error);

        return $error === ''
            ? successResponse(__('message.geo_database_updated'), $this->state($geo))
            : errorResponse($error, 400, $this->state($geo));
    }

    /** @return array<string, mixed> */
    private function state(GeoLocation $geo): array
    {
        $key = GeoLocation::licenseKey();
        $file = $geo->file();
        $built = $geo->built($file);

        return [
            'has_key' => $key !== '',
            'key_hint' => $key !== '' ? '••••'.substr($key, -4) : '',
            'database' => [
                'exists' => $built !== null,
                'built_at' => $built !== null ? date('c', $built) : null,
                'fresh' => $geo->isFresh($file),
                'size' => is_file($file) ? filesize($file) : null,
            ],
            'last_update_at' => commonSettings(GeoLocation::SETTING, 'last_update_at'),
            'last_update_error' => commonSettings(GeoLocation::SETTING, 'last_update_error'),
        ];
    }
}
