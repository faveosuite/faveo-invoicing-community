<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Middleware;

use App\Http\Middleware\CaptureSignupSource;
use App\Http\Middleware\Install;
use App\Model\Common\Setting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CaptureSignupSourceTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::query()->update(['website' => 'https://www.example-company.com']);
    }

    public function test_the_company_website_link_is_saved(): void
    {
        $this->visit('traffic_source=referral&ref_source=google.com&ref_medium=referral&ref_domain=google.com&first_referrer=https%3A%2F%2Fwww.google.com%2F&first_entry_page=%2Fcontact-us%2F&first_entry_url=https%3A%2F%2Fwww.example-company.com%2Fcontact-us%2F&other=x', 'https://www.example-company.com/');

        $saved = CaptureSignupSource::forNewUser();
        $this->assertSame('google.com', $saved['referrer']);
        $this->assertSame('/contact-us/', $saved['signup_source']['first_entry_page']);
        $this->assertArrayNotHasKey('other', $saved['signup_source']);
    }

    #[DataProvider('visits')]
    public function test_the_source_is_named(string $query, ?string $referrer, string $expected): void
    {
        $this->visit($query, $referrer);

        $this->assertSame($expected, CaptureSignupSource::forNewUser()['referrer']);
    }

    /** @return array<string, array{string, string|null, string}> */
    public static function visits(): array
    {
        return [
            'google ad through the website' => ['traffic_source=google_ads&utm_campaign=diwali', null, 'google_ads'],
            'google ad straight to us' => ['gclid=abc', 'https://www.google.com/', 'google_ads'],
            'chatgpt link' => ['utm_source=chatgpt.com', null, 'chatgpt.com'],
            'other site, no parameters' => ['', 'https://www.perplexity.ai/search', 'perplexity.ai'],
            'typed address' => ['', null, 'direct'],
            'our website' => ['', 'https://www.example-company.com/pricing', ''],
            'our subdomain' => ['', 'https://docs.example-company.com/', ''],
            'array instead of text' => ['utm_source[]=x', null, 'direct'],
            'broken text' => ['utm_source=%ff%fe', null, 'direct'],
        ];
    }

    public function test_login_provider_and_direct_visits_do_not_replace_the_source(): void
    {
        $this->visit('utm_source=newsletter');
        $this->visit('', 'https://accounts.google.com/');
        $this->visit('traffic_source=direct&utm_source=direct');
        $this->assertSame('newsletter', CaptureSignupSource::forNewUser()['referrer']);

        $this->visit('utm_source=linkedin');
        $this->assertSame('linkedin', CaptureSignupSource::forNewUser()['referrer']);
    }

    public function test_coming_back_from_a_login_provider_is_not_a_source(): void
    {
        $this->visit('', 'https://www.example-company.com/');
        $this->visit('', 'https://accounts.google.com/');

        $this->assertSame(['referrer' => '', 'signup_source' => null], CaptureSignupSource::forNewUser());
    }

    public function test_long_values_are_cut_to_fit(): void
    {
        $this->visit('utm_source='.str_repeat('a', 5000));

        $this->assertSame(150, strlen(CaptureSignupSource::forNewUser()['referrer']));
    }

    public function test_a_broken_link_does_not_break_the_login_page(): void
    {
        $this->withoutMiddleware(Install::class)->get('/login?utm_source[]=x')->assertOk();
    }

    private function visit(string $query, ?string $referrer = null): void
    {
        $request = Request::create('https://store.example-company.com/login?'.$query);
        $request->setLaravelSession(session()->driver());

        if ($referrer !== null) {
            $request->headers->set('referer', $referrer);
        }

        (new CaptureSignupSource)->handle($request, fn (): Response => new Response);
    }
}
