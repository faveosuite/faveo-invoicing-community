<?php

declare(strict_types=1);

namespace Tests\Unit\Backend\Http\Middleware;

use App\Http\Middleware\SaveFormOnce;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SaveFormOnceTest extends TestCase
{
    private int $saves = 0;

    public function test_the_same_form_sent_twice_saves_once_and_gets_the_same_answer(): void
    {
        $key = bin2hex(random_bytes(16));

        $first = $this->send($key);
        $second = $this->send($key);

        $this->assertSame(1, $this->saves);
        $this->assertSame([200, $first->getContent()], [$second->getStatusCode(), $second->getContent()]);
    }

    public function test_a_form_changed_after_saving_is_refused_not_silently_dropped(): void
    {
        $key = bin2hex(random_bytes(16));
        $this->send($key);

        $this->assertSame(409, $this->send($key, ['amount' => 200])->getStatusCode());
        $this->assertSame(1, $this->saves);
    }

    public function test_a_refused_form_can_be_sent_again(): void
    {
        $key = bin2hex(random_bytes(16));
        $this->send($key, status: 400);

        $this->assertSame(200, $this->send($key)->getStatusCode());
        $this->assertSame(2, $this->saves);
    }

    public function test_another_form_or_no_key_saves_normally(): void
    {
        $this->send(bin2hex(random_bytes(16)));
        $this->send(bin2hex(random_bytes(16)));
        $this->send('');
        $this->send('');

        $this->assertSame(4, $this->saves);
    }

    /** @param array<string, mixed> $data */
    private function send(string $key, array $data = ['amount' => 100], int $status = 200): Response
    {
        $request = Request::create('/save', 'POST', $data);
        $request->headers->set('X-Form-Key', $key);

        return (new SaveFormOnce)->handle($request, function () use ($status): Response {
            $this->saves++;

            return response()->json(['n' => $this->saves], $status);
        });
    }
}
