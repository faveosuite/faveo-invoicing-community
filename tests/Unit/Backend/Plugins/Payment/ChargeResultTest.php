<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Plugins\Payment;

use App\Plugins\Payment\Dto\ChargeOutcome;
use Tests\TestCase;

class ChargeResultTest extends TestCase
{
    public function test_blocking_outcomes(): void
    {
        $blocking = array_values(array_filter(ChargeOutcome::cases(), fn (ChargeOutcome $o): bool => $o->blocksNewCharge()));

        $this->assertSame([ChargeOutcome::Pending, ChargeOutcome::RequiresAction, ChargeOutcome::Unknown], $blocking);
    }

    public function test_final_outcomes(): void
    {
        $final = array_values(array_filter(ChargeOutcome::cases(), fn (ChargeOutcome $o): bool => $o->isFinal()));

        $this->assertSame([ChargeOutcome::Succeeded, ChargeOutcome::Declined], $final);
    }
}
