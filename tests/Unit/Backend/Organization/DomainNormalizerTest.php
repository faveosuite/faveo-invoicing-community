<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Organization;

use App\Services\Organization\DomainNormalizer;
use App\User;
use Tests\Concerns\WithInstalledApplication;
use Tests\DBTestCase;

class DomainNormalizerTest extends DBTestCase
{
    use WithInstalledApplication;

    public function test_regional_and_disposable_mailboxes_are_free_mail(): void
    {
        foreach ([
            'gmail.com', 'hotmail.fr', 'hotmail.it', 'hotmail.es', 'outlook.es', 'outlook.fr', 'outlook.de',
            'outlook.com.br', 'live.co.uk', 'yahoo.co.id', 'yahoo.fr', 'yahoo.es', 'yahoo.in', 'gmx.net',
            'libero.it', 'free.fr', 'wp.pl', 'o2.pl', 'interia.pl', 'inbox.ru', 'rambler.ru', 'bk.ru', 'list.ru',
            'abv.bg', 'terra.com.br', 'bol.com.br', 'naver.com', 'sina.com', 'mvrht.net', 'mvrht.com',
            'eoilup.com', 'test.com', 'HOTMAIL.FR', 'mozmail.com', 'duck.com', 'pm.me', 'gmai.com', 'gamil.com',
        ] as $domain) {
            $this->assertTrue(DomainNormalizer::isFreeMail($domain), $domain.' should be free mail');
        }
    }

    public function test_company_domains_are_not_free_mail(): void
    {
        foreach (['acme.test', 'acme-qa.example.test', 'hotmailer.com', 'myoutlook.co.uk', 'yahoo-partners.com', 'liveops.com', 'acme.co.uk'] as $domain) {
            $this->assertFalse(DomainNormalizer::isFreeMail($domain), $domain.' should not be free mail');
        }
    }

    public function test_organisations_refuse_regional_free_mail_domains(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->postJson('/organizations', ['name' => 'Acme Ltd', 'domains' => ['hotmail.fr']])
            ->assertStatus(412);
    }
}
