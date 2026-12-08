<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Client;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PayEasyWebhookVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.payeasy.base_url' => 'https://gate.test']);
    }

    private function order(): Order
    {
        $client = Client::create(['name' => 'C', 'company' => 'C', 'phone' => '1', 'path' => 'sitePath1', 'api_key' => '9|clientkey']);
        $user = User::factory()->create(['client_id' => $client->id]);

        $order = new Order();
        $order->forceFill([
            'client_id' => $client->id,
            'user_id' => $user->id,
            'status' => OrderStatus::Processing,
            'total_price' => 300,
            'currency' => 'USD',
            'expected_amount' => 300,
            'expected_currency' => 'USD',
        ]);
        $order->saveQuietly();

        return $order->fresh();
    }

    private function gate(int $status, ?string $txStatus = null): void
    {
        Http::fake([
            'gate.test/*' => Http::response($txStatus ? ['success' => true, 'id' => 777, 'status' => $txStatus] : ['success' => false], $status),
        ]);
    }

    public function test_foreign_transaction_is_refused(): void
    {
        $order = $this->order();
        $this->gate(404);

        $this->postJson('/api/webhooks/venmo', ['orderId' => $order->id, 'id' => 777, 'status' => 'CAPTURED', 'amount' => 300])
            ->assertStatus(403);

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        $this->assertSame(0, $order->payments()->count());

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://gate.test/api/transactions/sitePath1/status/777'
            && $r->hasHeader('Authorization', 'Bearer 9|clientkey'));
    }

    public function test_status_comes_from_payeasy_not_the_payload(): void
    {
        $order = $this->order();
        $this->gate(200, 'partially_paid');

        $this->postJson('/api/webhooks/venmo', ['orderId' => $order->id, 'id' => 777, 'status' => 'CAPTURED', 'amount' => 300])
            ->assertOk();

        $this->assertSame(OrderStatus::PartiallyPaid, $order->fresh()->status);
    }

    public function test_verified_full_payment_marks_paid(): void
    {
        $order = $this->order();
        $this->gate(200, 'paid');

        $this->postJson('/api/webhooks/zelle', ['orderId' => $order->id, 'id' => 777, 'status' => 'CAPTURED', 'amount' => 300])
            ->assertOk();

        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_unpaid_transaction_is_refused(): void
    {
        $order = $this->order();
        $this->gate(200, 'pending');

        $this->postJson('/api/webhooks/airwallex', ['orderId' => $order->id, 'id' => 777, 'status' => 'CAPTURED', 'amount' => 300, 'currency' => 'USD'])
            ->assertStatus(409);

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    public function test_card_needs_fully_paid(): void
    {
        $order = $this->order();
        $this->gate(200, 'partially_paid');

        $this->postJson('/api/webhooks/card', ['orderId' => $order->id, 'id' => 777, 'descriptor' => 'D', 'currency' => 'USD', 'amount' => 300])
            ->assertStatus(409);

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    public function test_payeasy_down_asks_for_retry(): void
    {
        $order = $this->order();
        $this->gate(500);

        $this->postJson('/api/webhooks/cardtousdt', ['orderId' => $order->id, 'id' => 777, 'status' => 'CAPTURED', 'amount' => 300, 'currency' => 'USD'])
            ->assertStatus(503);

        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
    }

    public function test_garbage_payload_is_refused_without_calling_payeasy(): void
    {
        Http::fake();

        $this->postJson('/api/webhooks/venmo', ['orderId' => 'x', 'id' => 777])->assertStatus(422);
        $this->postJson('/api/webhooks/venmo', ['orderId' => 999999, 'id' => 777])->assertStatus(422);

        Http::assertNothingSent();
    }
}
