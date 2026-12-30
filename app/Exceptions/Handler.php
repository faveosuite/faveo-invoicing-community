<?php

namespace App\Exceptions;

use App\Enums\FaveoStatusCode;
use App\Services\Helpdesk\HelpdeskScopes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Log;
use Logger;
use Override;
use PDOException;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * Exceptions that should not be reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        AuthenticationException::class,
        AuthorizationException::class,
        HttpException::class,
        ModelNotFoundException::class,
        TokenMismatchException::class,
        ValidationException::class,
        PDOException::class,
        NotFoundHttpException::class,
        MethodNotAllowedHttpException::class,
    ];

    #[Override]
    public function report(Throwable $exception): void
    {
        if ($this->shouldReport($exception)) {
            $this->logException($exception);
            $this->reportToSentry($exception);
            $this->reportToApplicationLogger($exception);
        }

        parent::report($exception);
    }

    #[Override]
    public function render($request, Throwable $exception)
    {
        // Already carries the finished response (abort(response(...)), a throttle limiter's
        // custom ->response()): return it as Laravel does, not as a generic 500.
        if ($exception instanceof HttpResponseException) {
            return $exception->getResponse();
        }

        if ($this->isApiRequest($request)) {
            return $this->responseForApi($request, $exception);
        }

        return parent::render($request, $exception);
    }

    /**
     * Determine whether the request expects an API response. Everything under /v3 is the API,
     * including a path it does not know (404 JSON, code not_found), whatever the Accept header says.
     */
    private function isApiRequest(Request $request): bool
    {
        return $request->is('api/*', 'v3', 'v3/*')
            || $request->ajax()
            || $request->wantsJson();
    }

    /**
     * Log the exception to the application log.
     */
    private function logException(Throwable $exception): void
    {
        Log::channel('daily')->error($exception);
    }

    /**
     * Report the exception to Sentry when enabled.
     */
    private function reportToSentry(Throwable $exception): void
    {
        if (config('app.sentry_reporting') && app()->environment('production')) {
            Integration::captureUnhandledException($exception);
        }
    }

    /**
     * Report the exception to the application's logger.
     */
    private function reportToApplicationLogger(Throwable $exception): void
    {
        if (isInstall()) {
            Logger::exception($exception);
        }
    }

    /**
     * Build an API response for the given exception.
     */
    protected function responseForApi(Request $request, Throwable $exception): JsonResponse
    {
        return match (true) {
            $exception instanceof AuthenticationException => $this->unauthenticatedResponse(),

            $exception instanceof MethodNotAllowedHttpException => $this->methodNotAllowedResponse(),

            $exception instanceof ModelNotFoundException => $this->notFoundResponse(),

            $exception instanceof NotFoundHttpException => $this->invalidEndpointResponse(),

            $exception instanceof ValidationException => $this->invalidJson($request, $exception),

            $exception instanceof ThrottleRequestsException => $this->throttleResponse($exception),

            $exception instanceof PostTooLargeException => $this->requestTooLargeResponse(),

            // Covers abort($code, $message) calls (e.g. abort_if(..., 403, 'Forbidden')) not
            // already special-cased above — preserves the exception's own status and message.
            $exception instanceof HttpException => $this->httpExceptionResponse($exception),

            default => $this->exceptionResponse($exception),
        };
    }

    /**
     * Response for an unauthenticated API request (no token, or one that is invalid, expired or
     * revoked). Same body as unauthenticated()'s JSON branch: the usual success/message/code error
     * shape, so an integration can tell a revoked token by its `unauthenticated` code. `error` is
     * kept for clients written against the older body.
     */
    private function unauthenticatedResponse(): JsonResponse
    {
        $message = __('message.unauthenticated');

        return response()->json(['success' => false, 'message' => $message, 'code' => 'unauthenticated', 'error' => $message], 401);
    }

    /**
     * Response for a generic HTTP exception (e.g. abort($code, $message)) not already
     * special-cased above — preserves the exception's own status code and message.
     */
    private function httpExceptionResponse(HttpException $exception): JsonResponse
    {
        return errorResponse($exception->getMessage() ?: 'Forbidden', $exception->getStatusCode());
    }

    /**
     * Response for an invalid HTTP method.
     */
    private function methodNotAllowedResponse(): JsonResponse
    {
        return errorResponse(__('message.method_not_allowed'), FaveoStatusCode::InvalidMethod->value);
    }

    /**
     * Response for a missing record. Carries the machine-readable code every 404 of the
     * Helpdesk API documents, alongside the usual success/message pair.
     */
    private function notFoundResponse(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => __('message.record_not_found'), 'code' => 'not_found'], FaveoStatusCode::NotFound->value);
    }

    /**
     * Response for an invalid API endpoint (or abort(404)).
     */
    private function invalidEndpointResponse(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => __('message.invalid-api-endpoint'), 'code' => 'not_found'], FaveoStatusCode::NotFound->value);
    }

    /**
     * Response when API rate limit is exceeded.
     */
    private function throttleResponse(ThrottleRequestsException $exception): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $exception->getMessage(),
        ], $exception->getStatusCode())->withHeaders($exception->getHeaders());
    }

    /**
     * Response when the request exceeds PHP's POST limit.
     */
    private function requestTooLargeResponse(): JsonResponse
    {
        return errorResponse(__('message.request_entity_too_large_maxsize', ['maxsize' => (int) ini_get('post_max_size')]), 422);
    }

    /**
     * Response for an unhandled exception.
     */
    private function exceptionResponse(Throwable $exception): JsonResponse
    {
        return config('app.debug')
            ? exceptionResponse($exception)
            : errorResponse(__('message.internal-server-error'), FaveoStatusCode::Exception->value);
    }

    /**
     * Response for a failed FormRequest/$request->validate() call on a JSON request.
     * Mirrors RequestJsonValidation::failedValidation() so every validation failure —
     * whether the Request class uses that trait or not — gets the same shape.
     */
    #[Override]
    protected function invalidJson($request, ValidationException $exception)
    {
        $formattedErrors = [];
        foreach ($exception->errors() as $key => $messages) {
            $formattedErrors[$key] = $messages[0];
        }

        return errorResponse($formattedErrors, FaveoStatusCode::ValidationError->value);
    }

    #[Override]
    protected function unauthenticated($request, AuthenticationException $exception)
    {
        // The Helpdesk integration endpoints are machine-to-machine: a missing or bad token is a
        // 401, never a redirect to the login page, whatever the client's Accept header says.
        if ($request->expectsJson() || HelpdeskScopes::isHelpdeskApiPath($request)) {
            return $this->unauthenticatedResponse();
        }

        return redirect()->guest(route('login'));
    }
}
