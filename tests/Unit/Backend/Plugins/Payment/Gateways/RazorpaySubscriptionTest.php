<?php

namespace Tests\Unit\Backend\Plugins\Payment\Gateways;

use App\Plugins\Payment\Dto\SubscriptionRequest;
use App\Plugins\Payment\Exceptions\PaymentException;
use App\Plugins\Payment\Gateways\RazorpayGateway;
use Razorpay\Api\Api;
use Tests\TestCase;

class RazorpaySubscriptionTest extends TestCase
{
    /** @var list<array{string, array<mixed>}> */
    public array $calls = [];

    /** @var array<string, array<mixed>> subscriptions by id, as Razorpay returns them */
    public array $subscriptions = [];

    /** An SDK entity: array access, property access and toArray(). */
    public static function entity(array $data): object
    {
        return new class($data) implements \ArrayAccess
        {
            public function __construct(private array $data)
            {
            }

            public function offsetExists(mixed $k): bool
            {
                return isset($this->data[$k]);
            }

            public function offsetGet(mixed $k): mixed
            {
                return $this->data[$k] ?? null;
            }

            public function offsetSet(mixed $k, mixed $v): void
            {
                $this->data[$k] = $v;
            }

            public function offsetUnset(mixed $k): void
            {
                unset($this->data[$k]);
            }

            public function __get(string $k): mixed
            {
                return is_array($this->data[$k] ?? null) ? RazorpaySubscriptionTest::entity($this->data[$k]) : ($this->data[$k] ?? null);
            }

            public function toArray(): array
            {
                return $this->data;
            }
        };
    }

    private function gateway(): RazorpayGateway
    {
        $test = $this;
        $api = new class($test) extends Api
        {
            public object $plan;

            public object $subscription;

            public function __construct(RazorpaySubscriptionTest $test)
            {
                $this->plan = new class($test)
                {
                    public function __construct(private RazorpaySubscriptionTest $test)
                    {
                    }

                    public function create(array $p): object
                    {
                        $this->test->calls[] = ['plan.create', $p];

                        return RazorpaySubscriptionTest::entity(['id' => 'plan_1'] + $p);
                    }
                };
                $this->subscription = new class($test)
                {
                    public function __construct(private RazorpaySubscriptionTest $test)
                    {
                    }

                    public function create(array $p): object
                    {
                        $this->test->calls[] = ['subscription.create', $p];

                        return RazorpaySubscriptionTest::entity(['id' => 'sub_R1', 'status' => 'created', 'short_url' => 'https://rzp.io/i/abc'] + $p);
                    }

                    public function fetch(string $id): object
                    {
                        $test = $this->test;
                        $data = $test->subscriptions[$id] ?? throw new \Razorpay\Api\Errors\BadRequestError('The id provided does not exist', 'BAD_REQUEST_ERROR', 400);

                        return new class($data, $test) implements \ArrayAccess
                        {
                            public function __construct(private array $data, private RazorpaySubscriptionTest $test)
                            {
                            }

                            public function offsetExists(mixed $k): bool
                            {
                                return isset($this->data[$k]);
                            }

                            public function offsetGet(mixed $k): mixed
                            {
                                return $this->data[$k] ?? null;
                            }

                            public function offsetSet(mixed $k, mixed $v): void
                            {
                            }

                            public function offsetUnset(mixed $k): void
                            {
                            }

                            public function toArray(): array
                            {
                                return $this->data;
                            }

                            public function cancel(): object
                            {
                                if (in_array($this->data['status'], ['cancelled', 'completed', 'expired'], true)) {
                                    throw new \Razorpay\Api\Errors\BadRequestError('Subscription is not cancellable in cancelled status.', 'BAD_REQUEST_ERROR', 400);
                                }
                                $this->test->calls[] = ['subscription.cancel', [$this->data['id']]];

                                return RazorpaySubscriptionTest::entity(['status' => 'cancelled'] + $this->data);
                            }
                        };
                    }
                };
            }
        };

        return new RazorpayGateway('rzp_test_key', 'secret', 'Faveo', '', $api);
    }

    /** @return array<mixed> */
    private function sent(string $call): array
    {
        $found = array_values(array_filter($this->calls, fn (array $c): bool => $c[0] === $call));
        $this->assertCount(1, $found, "Expected one $call");

        return $found[0][1];
    }

    private function request(int $months = 12, int $firstChargeAt = 1_800_000_000, ?int $deadline = null): SubscriptionRequest
    {
        return new SubscriptionRequest(118000, 'INR', $months, 'Helpdesk Pro', metadata: ['auto_renewal_id' => 7, 'order_id' => 9],
            firstChargeAt: $firstChargeAt, priceKey: 'k', approvalDeadline: $deadline ?? 1_790_000_000);
    }

    public function test_subscription_starts_at_first_charge_without_addon(): void
    {
        $r = $this->gateway()->createSubscription($this->request());

        $sub = $this->sent('subscription.create');
        $this->assertSame(1_800_000_000, $sub['start_at']);
        $this->assertArrayNotHasKey('addons', $sub);
        $this->assertSame(1, $sub['customer_notify']);
        $this->assertSame(['auto_renewal_id' => '7', 'order_id' => '9'], $sub['notes']);
        $this->assertSame('razorpay_subscription', $r->approval?->type);
        $this->assertSame('sub_R1', $r->approval->reference);
        $this->assertSame('rzp_test_key', $r->approval->clientConfig['key']);
        $this->assertSame('sub_R1', $r->approval->clientConfig['subscription_id']);
        $this->assertSame('https://rzp.io/i/abc', $r->approval->url);
        $this->assertSame(1_800_000_000, $r->currentPeriodEnd);
    }

    public function test_expire_by_never_after_start_minus_15_minutes(): void
    {
        $this->gateway()->createSubscription($this->request(firstChargeAt: 1_800_000_000, deadline: 1_900_000_000));

        $this->assertSame(1_800_000_000 - 900, $this->sent('subscription.create')['expire_by']);
    }

    public function test_charge_already_due_is_taken_when_the_customer_approves(): void
    {
        // An overdue order switching payment method: a start_at minutes away would leave expire_by in the past.
        $this->gateway()->createSubscription($this->request(firstChargeAt: time() + 900, deadline: time() + 7 * 86400));

        $sub = $this->sent('subscription.create');
        $this->assertArrayNotHasKey('start_at', $sub);
        $this->assertGreaterThan(time() + 86400, $sub['expire_by']);
    }

    public function test_yearly_interval_for_twelve_months(): void
    {
        $this->gateway()->createSubscription($this->request(12));
        $plan = $this->sent('plan.create');
        $this->assertSame(['yearly', 1], [$plan['period'], $plan['interval']]);
        $this->assertSame(20, $this->sent('subscription.create')['total_count']);

        $this->calls = [];
        $this->gateway()->createSubscription($this->request(3));
        $plan = $this->sent('plan.create');
        $this->assertSame(['monthly', 3], [$plan['period'], $plan['interval']]);
        $this->assertSame(80, $this->sent('subscription.create')['total_count']);
    }

    public function test_cancel_twice_succeeds(): void
    {
        $this->subscriptions['sub_R1'] = ['id' => 'sub_R1', 'status' => 'authenticated'];
        $this->assertSame('cancelled', $this->gateway()->cancelSubscription('sub_R1')->status);

        $this->subscriptions['sub_R1']['status'] = 'cancelled';
        $this->assertSame('cancelled', $this->gateway()->cancelSubscription('sub_R1')->status);
        $this->assertCount(1, array_filter($this->calls, fn ($c) => $c[0] === 'subscription.cancel'));
    }

    public function test_payment_method_change_is_by_replacement(): void
    {
        $this->expectException(PaymentException::class);
        $this->expectExceptionMessage('Razorpay changes the payment method by replacing the subscription');

        $this->gateway()->startPaymentMethodChange(null, null);
    }
}
