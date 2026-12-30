<?php

namespace App\License\tests\Backend\Services;

use App\License\Models\License;
use App\License\Models\LicenseReport;
use App\License\Services\RefusalExplainer;
use App\License\Services\RefusalRecorder;
use App\License\tests\Backend\LicenseTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

class RefusalExplainerTest extends LicenseTestCase
{
    #[Test]
    #[Group('license-admin')]
    public function a_taken_domain_names_the_other_license_order_and_customer_and_links_to_it(): void
    {
        $customer = $this->createUser(['email' => 'other-'.uniqid().'@example.test']);
        $license = $this->createLicense();
        $other = $this->createLicense(['product_id' => $license->product_id, 'user_id' => $customer->id, 'license_code' => 'OTHE'.strtoupper(substr(md5(uniqid()), 0, 12))]);
        $installation = $this->createInstallation(['license' => $other, 'installation_domain' => 'taken.test']);

        $report = $this->refuse('notification_domain_in_use', $license, ['root_url' => 'https://taken.test']);
        $explainer = resolve(RefusalExplainer::class);
        $answer = $explainer->explain($report, $explainer->existingInstallations(collect([$report])));

        $text = implode(' ', $answer['happened']);
        foreach (['taken.test', implode('-', str_split((string) $other->license_code, 4)), (string) $other->license_order_number, $customer->email] as $fact) {
            $this->assertStringContainsString($fact, $text);
        }
        $this->assertSame("/installations/{$installation->id}/view", $answer['fix']['to']);

        // Once it is deleted there is nothing left to open.
        $installation->delete();
        $this->assertNull($explainer->explain($report, $explainer->existingInstallations(collect([$report])))['fix']);
    }

    #[Test]
    #[Group('license-admin')]
    public function a_sentence_without_its_facts_is_left_out(): void
    {
        $report = new LicenseReport(['reason' => 'invalid_domain', 'license_code' => 'ABCDEFGH', 'domain' => 'new.test', 'report_text' => 'invalid_domain']);

        $this->assertSame(['License ABCD-EFGH was used on new.test.'], resolve(RefusalExplainer::class)->explain($report)['happened']);
    }

    #[Test]
    #[Group('license-admin')]
    public function an_old_text_without_a_reason_is_its_own_title(): void
    {
        $answer = resolve(RefusalExplainer::class)->explain(new LicenseReport(['report_text' => 'Old text']));

        $this->assertSame(['title' => 'Old text', 'happened' => [], 'solution' => null, 'fix' => null], $answer);
    }

    /** Every reason and every value a text asks for must exist, or its sentence would never show. */
    #[Test]
    #[Group('license-admin')]
    public function the_texts_only_use_values_the_explainer_knows(): void
    {
        $source = (string) file_get_contents(app_path('License/Services/RefusalExplainer.php'));
        foreach ([...array_values((array) __('message.refusals')), ...array_values((array) __('message.refusal_causes'))] as $texts) {
            $this->assertNotEmpty($texts['solution']);
            preg_match_all('/:([a-z_]+)/', implode(' ', $texts['happened']), $used);
            foreach ($used[1] as $value) {
                $this->assertStringContainsString("'{$value}' =>", $source);
            }
        }
    }

    private function refuse(string $case, License $license, array $request): LicenseReport
    {
        $this->moduleRequest($request + ['product_id' => $license->product_id, 'license_code' => $license->license_code], 'POST');
        resolve(RefusalRecorder::class)->record($case, $license->product, $license);

        return LicenseReport::where('license_code', $license->license_code)->latest('id')->firstOrFail();
    }
}
