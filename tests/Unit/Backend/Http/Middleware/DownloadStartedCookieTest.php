<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Middleware;

use App\Http\Middleware\DownloadStartedCookie;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class DownloadStartedCookieTest extends TestCase
{
    public function test_a_file_response_sets_the_cookie_with_the_files_name(): void
    {
        $file = new StreamedResponse(fn () => null, 200, ['Content-Disposition' => 'attachment; filename="my-product-1.0.zip"']);

        $cookie = $this->cookieFor('/download?dl=abc12345', $file);

        $this->assertNotNull($cookie);
        $this->assertSame('my-product-1.0.zip', $cookie->getValue());
        $this->assertFalse($cookie->isHttpOnly()); // the tray reads it from JavaScript
        $this->assertSame('/', $cookie->getPath());
    }

    public function test_a_json_error_sets_no_cookie(): void
    {
        $this->assertNull($this->cookieFor('/download?dl=abc12345', new JsonResponse(['message' => 'nope'], 400)));
    }

    public function test_a_failed_response_sets_no_cookie(): void
    {
        $this->assertNull($this->cookieFor('/download?dl=abc12345', new Response('error', 500)));
    }

    public function test_without_a_valid_id_no_cookie_is_set(): void
    {
        $file = new Response('bytes');

        $this->assertNull($this->cookieFor('/download', $file));
        $this->assertNull($this->cookieFor('/download?dl=short', $file));
        $this->assertNull($this->cookieFor('/download?dl=bad;id=1234', $file));
    }

    private function cookieFor(string $uri, Response $response): ?Cookie
    {
        $request = Request::create($uri);
        $id = (string) $request->query('dl');
        $result = (new DownloadStartedCookie)->handle($request, fn () => $response);

        foreach ($result->headers->getCookies() as $cookie) {
            if ($cookie->getName() === 'download_'.$id) {
                return $cookie;
            }
        }

        return null;
    }
}
