<?php

namespace Tests\Unit\Backend\Enums;

use App\Enums\AutoRenewalStatus as S;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AutoRenewalStatusTest extends TestCase
{
    /** @return array<string, array{?S, string, ?S}> */
    public static function transitions(): array
    {
        return [
            'activate setting_up' => [S::SettingUp, 'activated', S::Active],
            'renewed out of order' => [S::SettingUp, 'renewed', S::Active],
            'renewed active' => [S::Active, 'renewed', S::Active],
            'renewed action_required' => [S::ActionRequired, 'renewed', S::Active],
            'renewed past_due' => [S::PastDue, 'renewed', S::Active],
            'action from active' => [S::Active, 'action_required', S::ActionRequired],
            'action from past_due' => [S::PastDue, 'action_required', S::ActionRequired],
            'failed from active' => [S::Active, 'payment_failed', S::PastDue],
            'failed from action' => [S::ActionRequired, 'payment_failed', S::PastDue],
            'cancel setting_up' => [S::SettingUp, 'cancelled', S::Cancelled],
            'cancel active' => [S::Active, 'cancelled', S::Cancelled],
            'cancel past_due' => [S::PastDue, 'cancelled', S::Cancelled],
            'refused: failed while setting up' => [S::SettingUp, 'payment_failed', null],
            'refused: action while setting up' => [S::SettingUp, 'action_required', null],
            'refused: activate cancelled' => [S::Cancelled, 'activated', null],
            'refused: renew cancelled' => [S::Cancelled, 'renewed', null],
            'refused: cancel cancelled' => [S::Cancelled, 'cancelled', null],
            'refused: activate active' => [S::Active, 'activated', null],
            'refused: no row' => [null, 'activated', null],
            'refused: unknown type' => [S::Active, 'bogus', null],
        ];
    }

    #[DataProvider('transitions')]
    public function test_transition_table(?S $from, string $type, ?S $to): void
    {
        $this->assertSame($to, S::afterEvent($from, $type));
    }

    public function test_live_and_labels(): void
    {
        $this->assertTrue(S::PastDue->isLive());
        $this->assertFalse(S::SettingUp->isLive());
        $this->assertFalse(S::Cancelled->isLive());
        $this->assertSame('Payment failed, gateway retrying', S::PastDue->label());
        $this->assertSame(S::PastDue, S::targetOf('payment_failed'));
        $this->assertNull(S::targetOf('created'));
    }
}
