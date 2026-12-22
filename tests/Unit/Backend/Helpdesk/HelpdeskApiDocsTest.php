<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Helpdesk;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\InteractsWithV3Api;
use Tests\TestCase;

/**
 * routes/ApiDocs/helpdeskapi.yaml must match the routes: every documented operation exists under
 * /v3, and every /v3/helpdesk/* route is documented.
 */
class HelpdeskApiDocsTest extends TestCase
{
    use InteractsWithV3Api;

    private const DOC = 'routes/ApiDocs/helpdeskapi.yaml';

    /** Opened by a browser through a signed link, not called with a token. */
    private const UNDOCUMENTED = ['GET helpdesk/invoice-pdf/{id}'];

    /**
     * @return list<string> "METHOD path" with {params} normalised to {}
     */
    private function documented(): array
    {
        $lines = file(base_path(self::DOC), FILE_IGNORE_NEW_LINES) ?: [];
        $operations = [];
        $path = null;
        $inPaths = false;

        foreach ($lines as $line) {
            if ($line === 'paths:') {
                $inPaths = true;

                continue;
            }
            if ($inPaths && preg_match('/^\S/', $line)) {
                break;
            }
            if (preg_match('#^  (/\S+):$#', $line, $m)) {
                $path = ltrim($m[1], '/');
            } elseif ($path !== null && preg_match('/^    (get|post|put|patch|delete):$/', $line, $m)) {
                $operations[] = strtoupper($m[1]).' '.$this->normalise($path);
            }
        }

        return $operations;
    }

    /**
     * @return list<string>
     */
    private function registered(): array
    {
        $this->registerV3Routes();

        $operations = [];
        /** @var RoutingRoute $route */
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'v3/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $operations[] = $method.' '.$this->normalise(substr($uri, 3));
            }
        }

        return $operations;
    }

    private function normalise(string $path): string
    {
        return (string) preg_replace('/\{[^}]+\}/', '{}', $path);
    }

    public function test_the_document_is_openapi_3(): void
    {
        $content = (string) file_get_contents(base_path(self::DOC));

        $this->assertMatchesRegularExpression('/^openapi: 3\.0\.\d+$/m', $content);
        $this->assertStringNotContainsString("\t", $content);
        $this->assertGreaterThan(30, count($this->documented()));
    }

    public function test_every_documented_operation_exists(): void
    {
        $missing = array_values(array_diff($this->documented(), $this->registered()));

        $this->assertSame([], $missing, 'Documented but not routed: '.implode(', ', $missing));
    }

    public function test_every_helpdesk_route_is_documented(): void
    {
        $skip = array_map($this->normalise(...), self::UNDOCUMENTED);
        $helpdesk = array_filter($this->registered(), fn (string $op): bool => str_contains($op, ' helpdesk/') && ! in_array($op, $skip, true));

        $undocumented = array_values(array_diff($helpdesk, $this->documented()));

        $this->assertSame([], $undocumented, 'Routed but not documented: '.implode(', ', $undocumented));
    }

    /**
     * The first (success) status code documented for one operation.
     */
    private function documentedSuccessStatus(string $method, string $path): ?string
    {
        $lines = file(base_path(self::DOC), FILE_IGNORE_NEW_LINES) ?: [];
        $inPath = false;
        $inOperation = false;

        foreach ($lines as $line) {
            if (preg_match('#^  (/\S+):$#', $line, $m)) {
                $inPath = $m[1] === $path;
                $inOperation = false;
            } elseif ($inPath && preg_match('/^    (get|post|put|patch|delete):$/', $line, $m)) {
                $inOperation = $m[1] === $method;
            } elseif ($inOperation && preg_match('/^        "(\d{3})":$/', $line, $m)) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * PATCH /organizations/{id} refuses external_refs (412), so its documented body must not offer them.
     */
    public function test_organisation_update_body_does_not_offer_external_refs(): void
    {
        $content = (string) file_get_contents(base_path(self::DOC));
        $this->assertMatchesRegularExpression('#summary: Update an organisation\n(?:.*\n){1,10}?\s+\$ref: "\#/components/schemas/OrganizationUpdate"#', $content);

        preg_match('/^    OrganizationUpdate:\n((?: {6,}.*\n)+)/m', $content, $m);
        $this->assertNotEmpty($m, 'OrganizationUpdate schema missing');
        $this->assertStringContainsString('name:', $m[1]);
        $this->assertStringNotContainsString('external_refs:', $m[1]);
    }

    /**
     * Create endpoints answer 201 (HelpdeskResponses::ok(..., 201)); the document must say so.
     */
    public function test_create_endpoints_document_201(): void
    {
        $this->assertSame('201', $this->documentedSuccessStatus('post', '/organizations'));
        $this->assertSame('201', $this->documentedSuccessStatus('post', '/helpdesk/webhooks'));
    }
}
