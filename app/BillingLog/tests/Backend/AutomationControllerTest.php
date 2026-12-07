<?php

namespace App\BillingLog\tests\Backend;

use App\BillingLog\Controllers\AutomationController;
use App\BillingLog\Model\CronLog;
use App\BillingLog\Model\ExceptionLog;
use App\BillingLog\Model\LogCategory;
use App\BillingLog\Model\MailLog;
use App\Http\Controllers\Common\PhpMailController;
use App\Model\Notify\NotifyTemplateCategory;
use App\Model\Notify\NotifyTemplateDraft;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Date;
use Mail;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AutomationControllerTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware();
    }

    #[Test]
    #[Group('validation')]
    public function test_validation_fails_when_required_fields_missing(): void
    {
        $response = $this->getJson('/log-category-list');

        $response->assertStatus(412);
        $response->assertJsonValidationErrors(['date', 'log_type'], 'message');
    }

    #[Test]
    #[Group('validation')]
    public function test_validation_fails_when_invalid_log_type(): void
    {
        $response = $this->getJson('/log-category-list?date=2023-01-01&log_type=invalid');

        $response->assertStatus(412);
        $response->assertJsonValidationErrors(['log_type'], 'message');
    }

    #[Test]
    #[Group('cron')]
    public function test_get_cron_commands_success(): void
    {
        $date = '2023-01-01';
        $command = 'TestCommand';

        CronLog::create([
            'command' => $command,
            'status' => 'success',
            'created_at' => Date::parse($date)->startOfDay(),
        ]);

        $response = $this->getJson(sprintf('/log-category-list?date=%s&log_type=cron', $date));

        $response->assertStatus(200);

        $data = $response->json('data')[0];

        $this->assertEquals($command, $data['command']);
        $this->assertArrayHasKey('success', $data);
    }

    #[Test]
    #[Group('mail')]
    public function test_get_mail_category_log_success(): void
    {
        $date = '2023-01-01';

        $category = LogCategory::create(['name' => 'test_category']);

        NotifyTemplateDraft::create([
            'template' => $category->name,
            'desc_lang_key' => 'x',
            'subject' => 'Test Template',
            'long_message' => '',
            'short_message' => '',
            'category_id' => NotifyTemplateCategory::firstOrCreate(['category' => 'other'], ['lang_key' => 'x', 'desc_lang_key' => 'x'])->id,
        ]);

        MailLog::create([
            'log_category_id' => $category->id,
            'status' => 'sent',
            'created_at' => Date::parse($date)->startOfDay(),
        ]);

        $response = $this->getJson(sprintf('/log-category-list?date=%s&log_type=mail', $date));

        $response->assertStatus(200);

        $data = $response->json('data')[0];

        $this->assertEquals($category->id, $data['id']);
        $this->assertEquals('Test Template', $data['name']); // From the template draft
        $this->assertArrayHasKey('sent', $data);
    }

    #[Test]
    #[Group('exception')]
    public function test_get_exception_category_log_success(): void
    {
        $date = '2023-01-01';

        $category = LogCategory::create(['name' => 'exception_category']);

        ExceptionLog::create([
            'log_category_id' => $category->id,
            'created_at' => Date::parse($date)->startOfDay(),
        ]);

        $response = $this->getJson(sprintf('/log-category-list?date=%s&log_type=exception', $date));

        $response->assertStatus(200);

        $data = $response->json('data')[0];

        $this->assertEquals($category->id, $data['id']);
        $this->assertEquals('exception_category', $data['name']);
        $this->assertEquals(1, $data['count']);
    }

    #[Test]
    #[Group('mail-dispatch')]
    public function test_dispatch_payload_success(): void
    {
        Mail::fake();

        $controller = new PhpMailController;
        $controller->sendEmail(
            from: 'test@example.com',
            to: 'user@example.com',
            content: 'Sample data',
            subject: 'welcome_email',
            category: 'test_category'
        );

        $mailLog = MailLog::latest()->firstOrFail();
        $response = $this->getJson('retry/mail-log/'.$mailLog->id);

        // Assert response structure
        $response->assertStatus(200);
        $response->assertJsonStructure([
            'success',
            'message',
        ]);

        // Assert values
        $this->assertTrue($response['success']);
        $this->assertEquals(
            trans('log::lang.queued_dispatch_successfully'),
            $response['message']
        );

        // Assert database record exists and payload is not null
        $this->assertNotNull($mailLog->job_payload);
        $this->assertEquals('test_category', $mailLog->category?->name);
    }

    #[Test]
    #[Group('mail-dispatch')]
    public function test_dispatch_payload_not_found(): void
    {
        $response = $this->getJson('retry/mail-log/999999'); // Non-existent ID

        $response->assertStatus(400);
        $this->assertFalse($response['success']);
        $this->assertSame(__('message.record_not_found'), $response['message']);
    }

    #[Test]
    #[Group('controller-methods')]
    public function test_attempts_returns_default_value(): void
    {
        $controller = new AutomationController;
        $this->assertEquals(5, $controller->attempts());
    }

    #[Test]
    #[Group('controller-methods')]
    public function test_get_job_id_returns_null(): void
    {
        $controller = new AutomationController;
        $this->assertNull($controller->getJobId());
    }

    #[Test]
    #[Group('controller-methods')]
    public function test_get_raw_body_returns_set_value(): void
    {
        $controller = new AutomationController;
        $controller->rawBody = 'test raw body';
        $this->assertEquals('test raw body', $controller->getRawBody());
    }

    #[Test]
    #[Group('mail-dispatch')]
    public function test_job_payload_is_encrypted_at_rest_and_read_back_as_is(): void
    {
        $log = MailLog::create(['status' => 'queued']);
        $log->update(['job_payload' => '{"job":"x"}']);

        $raw = \DB::table('mail_logs')->where('id', $log->id)->value('job_payload');
        $this->assertStringNotContainsString('"job"', (string) $raw);
        $this->assertSame('{"job":"x"}', $log->fresh()?->job_payload);
    }
}
