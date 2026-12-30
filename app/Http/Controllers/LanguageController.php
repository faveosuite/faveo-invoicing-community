<?php

namespace App\Http\Controllers;

use App\Model\Common\Language;
use App\Model\Common\Setting;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;

class LanguageController extends Controller
{
    public function __construct()
    {
        // getLanguageFile serves the public translation strings (window.translator)
        // consumed by every SPA page, including the guest login/register/verify
        // pages — so it must not require auth/admin.
    }

    /**
     * Translation groups only staff ever see (organisations, Helpdesk integration). They are left out
     * of the translator served to clients and guests, so the client panel never carries them.
     */
    public const ADMIN_ONLY_GROUPS = ['organizations', 'helpdesk', 'webhooks'];

    public function getLanguageFile(Request $request): Response
    {
        $languageArray = $this->translatorArray(auth()->user()?->role === 'admin');

        // Every page loads this large file: the browser keeps its copy and asks each time whether it
        // changed (another language, an edited text), so an unchanged one costs an empty 304.
        $script = 'translator = '.json_encode($languageArray).';';
        $response = response($script, 200, ['Content-Type' => 'text/javascript', 'Cache-Control' => 'private, no-cache'])
            ->setEtag(hash('sha256', $script));
        // Apache's gzip adds "-gzip" to the tag it sends out, so the browser returns it that way.
        $request->headers->set('If-None-Match', str_replace('-gzip"', '"', (string) $request->headers->get('If-None-Match')));
        $response->isNotModified($request);

        return $response;
    }

    /**
     * @return array<mixed>
     */
    private function translatorArray(bool $isAdmin): array
    {
        $languages = array_unique([Lang::getFallback(), App::getLocale()]);

        $languageArray = [];

        foreach ($languages as $lang) {
            $this->appendCoreLanguage($lang, $languageArray);
            $this->appendPackageLanguage('BillingLog', $lang, 'log', $languageArray);
            $this->appendRecaptchaLanguage($lang, $languageArray);
            $this->appendLicenseLanguage($lang, $languageArray);
        }

        return $isAdmin ? $languageArray : array_diff_key($languageArray, array_flip(self::ADMIN_ONLY_GROUPS));
    }

    /**
     * @param  array<mixed>  $languageArray
     */
    private function appendCoreLanguage(string $languageName, array &$languageArray): void
    {
        $path = base_path('lang/'.$languageName);
        $this->updateLanguageArray($path, $languageArray);
    }

    /**
     * @param  array<mixed>  $languageArray
     */
    private function appendRecaptchaLanguage(string $locale, array &$languageArray): void
    {
        $path = app_path(sprintf('Plugins/Recaptcha/resources/lang/%s/recaptcha.php', $locale));

        if (! is_file($path)) {
            return;
        }

        $languageArray['recaptcha'] = array_merge($languageArray['recaptcha'] ?? [], require $path);
    }

    /**
     * @param  array<mixed>  $languageArray
     */
    private function appendLicenseLanguage(string $locale, array &$languageArray): void
    {
        $path = app_path('License/Lang/'.$locale);
        foreach ($this->getLanguageFileArray($path) as $file) {
            $content = require $file;
            $languageArray['lang'] = array_merge($languageArray['lang'] ?? [], $content);
        }
    }

    /**
     * @param  array<mixed>  $languageArray
     */
    private function appendPackageLanguage(string $package, string $locale, string $namespace, array &$languageArray): void
    {
        $path = app_path(sprintf('%s/lang/%s', $package, $locale));
        foreach ($this->getLanguageFileArray($path) as $file) {
            $content = require $file;
            $languageArray[$namespace] = array_merge($languageArray[$namespace] ?? [], $content);
        }
    }

    /**
     * @param  array<mixed>  $languageArray
     */
    private function updateLanguageArray(string $path, array &$languageArray): void
    {
        $files = $this->getLanguageFileArray($path);
        foreach ($files as $file) {
            $name = basename((string) $file, '.php');
            if (array_key_exists($name, $languageArray)) {
                $languageArray[$name] = array_merge($languageArray[$name], require $file);
            } else {
                $languageArray[$name] = require $file;
            }
        }
    }

    /**
     * @return array<mixed>
     */
    private function getLanguageFileArray(string $path): array
    {
        if (! is_dir($path)) {
            return [];
        }

        return glob($path.DIRECTORY_SEPARATOR.'*.php') ?: [];
    }

    public function viewLanguage(Request $request): JsonResponse
    {
        try {
            $searchString = $request->input('search-query', '');
            $sortOrder = $request->input('sort-order', 'asc');
            $sortField = $request->input('sort-field', 'name');
            $limit = $request->input('limit', 10);

            $languages = Language::when($searchString, function ($query) use ($searchString): void {
                $query->where('name', 'like', likePattern($searchString))
                    ->orWhere('locale', 'like', likePattern($searchString));
            })
                ->orderBy($sortField, $sortOrder)
                ->paginate($limit);

            $defaultLocale = Setting::value('content') ?: 'en';
            $result = $languages->toArray();
            $result['data'] = array_map(function (array $lang) use ($defaultLocale): array {
                $lang['is_default'] = $lang['locale'] === $defaultLocale;

                return $lang;
            }, $result['data']);

            return successResponse(__('message.language_fetched'), $result);
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function toggleLanguageStatus(Request $request): JsonResponse
    {
        try {
            $request->validate([
                'locale' => ['required', 'string', 'exists:languages,locale'],
                'status' => ['required', 'boolean'],
            ]);

            $language = Language::where('locale', $request->input('locale'))->firstOrFail();
            $language->status = (int) $request->boolean('status');
            $language->save();

            return successResponse(__('message.language_status_updated_successfully'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (ValidationException $exception) {
            return errorResponse($exception->getMessage());
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    public function setDefaultLanguage(Request $request): JsonResponse
    {
        try {
            $request->validate(['locale' => ['required', 'string', 'exists:languages,locale']]);

            /** @var Setting $setting */
            $setting = Setting::firstOrFail();
            $setting->content = $request->input('locale');
            $setting->save();

            return successResponse(__('message.language_set_as_default'));
        } catch (ModelNotFoundException $exception) {
            return errorResponse(__('message.record_not_found'));
        } catch (ValidationException $exception) {
            return errorResponse($exception->getMessage());
        } catch (Exception $exception) {
            \Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }
}
