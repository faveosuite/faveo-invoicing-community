<?php

namespace App\Http\Controllers\Common;

use App\Http\Controllers\Controller;
use App\Model\Common\ChatScript;
use Closure;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Log;
use Logger;

class ChatScriptController extends Controller
{
    public function __construct()
    {
        $script = new ChatScript;
        $this->script = $script; // @phpstan-ignore property.notFound
    }

    public function getScriptList(Request $request): JsonResponse
    {
        try {
            $searchString = $request->input('search-query', '');
            $sortOrder = $request->input('sort-order', 'desc');
            $sortField = $request->input('sort-field', 'created_at');
            $limit = $request->input('limit', 10);

            $scripts = $this->script // @phpstan-ignore property.notFound
                ->select('id', 'name')
                ->when($searchString, function ($query) use ($searchString): void {
                    $query->where('name', 'like', likePattern($searchString));
                })
                ->orderBy($sortField, $sortOrder)
                ->paginate($limit);

            $scripts->getCollection()->transform(fn ($script): array => [
                'id' => $script->id,
                'name' => $script->name,
                'checkbox' => $script->id,
                'action' => hyperLinkGenerator('chat/show/'.$script->id),
            ]);

            return successResponse(__('message.scripts_fetched'), $scripts);
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function createScript(Request $request): JsonResponse
    {
        $request->validate([
            'name' => ['required', 'max:50'],
            'script' => ['required'],
            'allowed_domains' => ['nullable', 'string', $this->domainRule(...)],
        ], [
            'name.required' => __('validation.widget.name_required'),
            'script.required' => __('message.script_required'),
        ]);
        try {
            $request['on_every_page'] = $request->on_registration ? 0 : 1;

            $this->script->fill($this->input($request))->save(); // @phpstan-ignore property.notFound

            return successResponse(__('message.saved-successfully'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     */
    public function getScript($id): JsonResponse
    {
        try {
            $chat = $this->script->find($id); // @phpstan-ignore property.notFound

            if (! $chat) {
                return errorResponse(__('message.no-record'), 404);
            }

            return successResponse(__('message.chat_fetched'), $chat);
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'));
        }
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  int  $id
     */
    public function updateScript(Request $request, $id): JsonResponse
    {
        $request->validate([
            'name' => ['required', 'max:50'],
            'script' => ['required'],
            'allowed_domains' => ['nullable', 'string', $this->domainRule(...)],
        ], [
            'script.required' => __('message.script_required'),
        ]);

        try {
            $script = $this->script->find($id); // @phpstan-ignore property.notFound

            if (! $script) {
                return errorResponse(__('message.record_not_found'), 404);
            }

            // Set on_every_page value
            $script->on_every_page = $request->on_registration ? 0 : 1;

            $script->fill($this->input($request));
            $script->save();

            return successResponse(__('message.updated-successfully'), $script);
        } catch (Exception $exception) {
            Log::error($exception->getMessage());

            return errorResponse(__('message.sorry_something_wrong'), 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function deleteScript(Request $request): JsonResponse
    {
        try {
            $ids = $request->input('select', []);

            $ids = array_filter(array_unique(array_map(intval(...), array_map(trim(...), $ids))));

            if ($ids === []) {
                return errorResponse(__('message.select-a-row'), 400);
            }

            $scriptIds = $this->script->whereIn('id', $ids)->get(); // @phpstan-ignore property.notFound

            if ($scriptIds->isEmpty()) {
                return errorResponse(__('message.no-record'), 404);
            }

            foreach ($scriptIds as $script) {
                $script->delete();
            }

            $this->script->whereIn('id', $ids)->delete(); // @phpstan-ignore property.notFound

            return successResponse(__('message.deleted-successfully'));
        } catch (Exception $exception) {
            Logger::exception($exception);

            return errorResponse(__('message.sorry_something_wrong'), 500);
        }
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $input = $request->all();

        if ($request->has('allowed_domains')) {
            $input['allowed_domains'] = ChatScript::splitDomains($request->input('allowed_domains'));
        }

        return $input;
    }

    private function domainRule(string $attribute, mixed $value, Closure $fail): void // NOSONAR - Laravel passes the attribute first to every rule
    {
        $domains = ChatScript::splitDomains($value);

        // Every domain is sent in a header with each page, and servers limit how big that may be.
        if (count($domains) > 15) {
            $fail(__('message.allowed_domains_too_many', ['max' => 15]));
        }

        foreach ($domains as $domain) {
            if (! ChatScript::isDomain($domain)) {
                $fail(__('message.allowed_domains_invalid', ['domain' => $domain]));

                return;
            }
        }
    }
}
