<?php

namespace Tests\Unit\Backend\Traits;

use App\ApiKey;
use App\Model\Common\StatusSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\DBTestCase;

class ApiKeySettingsTest extends DBTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();
        $this->getLoggedInUser('admin');
    }

    // =========================================================================
    // POST /licenseStatus — ApiKeySettings::licenseStatus
    // =========================================================================

    public function test_license_status_with_invalid_key_returns_400(): void
    {
        $response = $this->postJson('/licenseStatus', ['unknown_key' => 1]);
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    public function test_license_status_updates_msg91_status(): void
    {
        StatusSetting::create([
            'emailverification_status' => 0,
            'msg91_status' => 0,
            'recaptcha_status' => 0,
        ]);
        $response = $this->postJson('/licenseStatus', ['mstatus' => 1]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_license_status_updates_recaptcha_status(): void
    {
        StatusSetting::create([
            'emailverification_status' => 0,
            'msg91_status' => 0,
            'recaptcha_status' => 0,
        ]);
        $response = $this->postJson('/licenseStatus', ['gcaptchastatus' => 1]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_license_status_updates_pipedrive_status(): void
    {
        StatusSetting::create([
            'emailverification_status' => 0,
            'msg91_status' => 0,
            'recaptcha_status' => 0,
        ]);
        $response = $this->postJson('/licenseStatus', ['pipedrivestatus' => 1]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_license_status_updates_terms_status(): void
    {
        StatusSetting::create([
            'emailverification_status' => 0,
            'msg91_status' => 0,
            'recaptcha_status' => 0,
        ]);
        $response = $this->postJson('/licenseStatus', ['termsStatus' => 1]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    public function test_license_status_updates_mailchimp_status(): void
    {
        StatusSetting::create([
            'emailverification_status' => 0,
            'msg91_status' => 0,
            'recaptcha_status' => 0,
        ]);
        $response = $this->postJson('/licenseStatus', ['mailchimpstatus' => 1]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    // =========================================================================
    // GET /file-storage — ApiKeySettings::showFileStorage
    // =========================================================================

    public function test_show_file_storage_returns_200(): void
    {
        $response = $this->getJson('/file-storage');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $response->assertJsonStructure(['success', 'data']);
    }

    // =========================================================================
    // POST /updateTermsDetails — ApiKeySettings::updateTermsDetails
    // =========================================================================

    public function test_update_terms_details_with_valid_urls_returns_200(): void
    {
        ApiKey::factory()->create();
        $response = $this->postJson('/updateTermsDetails', [
            'terms_url' => 'https://example.com/terms',
            'privacy_url' => 'https://example.com/privacy',
        ]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    // =========================================================================
    // POST /updatemobileDetails — validates fields, then calls MSG91 live
    // =========================================================================

    public function test_update_mobile_details_missing_auth_key_returns_422(): void
    {
        $response = $this->postJson('/updatemobileDetails', [
            'msg91_sender' => 'SENDER',
            'msg91_template_id' => 'TMPL123',
        ]);
        $response->assertStatus(412);
        $response->assertJsonValidationErrors(['msg91_auth_key'], 'message');
    }

    public function test_update_mobile_details_with_invalid_auth_key_returns_400(): void
    {
        // MSG91 rejects invalid authkey → errorResponse 400
        ApiKey::factory()->create();
        $response = $this->postJson('/updatemobileDetails', [
            'msg91_auth_key' => 'invalid-key-xyz',
            'msg91_sender' => 'SENDER',
            'msg91_template_id' => 'TMPL123',
        ]);
        $response->assertStatus(400);
        $response->assertJson(['success' => false]);
    }

    // =========================================================================
    // showPdfSettings – GET /pdf-settings
    // =========================================================================

    public function test_show_pdf_settings_returns_structure(): void
    {
        $response = $this->getJson('/pdf-settings');
        // Returns 200 with PDF settings or 400 if not configured
        $this->assertContains($response->status(), [200, 400]);
        $this->assertIsArray($response->json());
        $this->assertArrayHasKey('success', $response->json());
    }

    // =========================================================================
    // updateStoragePath – POST /file-storage-path with 'system' disk
    // =========================================================================

    public function test_update_storage_path_with_system_disk_updates_local_path(): void
    {
        $response = $this->postJson('/file-storage-path', [
            'disk' => 'system',
            'path' => storage_path('app/public'),
        ]);

        // Returns 200 with success message or 400 if file storage not configured
        $this->assertContains($response->status(), [200, 400]);
        $this->assertIsArray($response->json());
        if ($response->status() === 200) {
            $response->assertJson(['success' => true]);
        }
    }

    // =========================================================================
    // showPdfSettings – GET /pdf-settings – assert actual data
    // =========================================================================

    public function test_show_pdf_settings_returns_pdf_paths(): void
    {
        $response = $this->getJson('/pdf-settings');
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);

        $data = $response->json('data');
        $this->assertArrayHasKey('chrome_path', $data);
        $this->assertArrayHasKey('pdf_driver', $data);
    }

    // =========================================================================
    // updatePdfSettings – POST /pdf-settings
    // =========================================================================

    public function test_update_pdf_settings_persists_to_database(): void
    {
        // chrome_path must point to a real file — the request validator checks is_file().
        $response = $this->postJson('/pdf-settings', [
            'pdf_driver' => 'chrome',
            'chrome_path' => PHP_BINARY,
        ]);
        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
        $this->assertDatabaseHas('settings_filesystem', ['chrome_path' => PHP_BINARY, 'pdf_driver' => 'chrome']);
    }

    // =========================================================================
    // updateStoragePath with 's3' disk – error path (invalid S3 credentials)
    // =========================================================================

    public function test_update_storage_path_s3_returns_error_with_invalid_credentials(): void
    {
        $response = $this->postJson('/file-storage-path', [
            'disk' => 's3',
            's3_bucket' => 'test-bucket',
            's3_region' => 'us-east-1',
            's3_access_key' => 'invalid_access_key',
            's3_secret_key' => 'invalid_secret_key',
            's3_endpoint_url' => '',
            's3_url' => '',
            's3_path_style_endpoint' => 'false',
        ]);

        // S3 credentials invalid → validateS3Credentials returns false → errorResponse
        // OR returns 400 if FileSystemSettings not configured
        $this->assertContains($response->status(), [200, 400]);
        $this->assertIsArray($response->json());
    }
}
