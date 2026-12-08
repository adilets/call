<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\Client;
use App\Models\Order;
use App\Models\CurrencyRate;
use App\Models\PaymentLink;
use App\Services\PayEasyService;
use App\Models\User;
use App\Support\UsdPaymentSettlement;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function order(array $attrs = []): Order
    {
        $client = Client::create(['name' => 'C', 'company' => 'C', 'phone' => '1', 'path' => 'c' . uniqid()]);
        $user = User::factory()->create(['client_id' => $client->id]);

        $order = new Order();
        $order->forceFill(array_merge([
            'client_id' => $client->id,
            'user_id' => $user->id,
            'status' => OrderStatus::Processing,
            'total_price' => 300,
            'currency' => 'USD',
            'expected_amount' => 300,
            'expected_currency' => 'USD',
        ], $attrs));
        $order->saveQuietly();

        return $order->fresh();
    }

    public function test_registration_page_is_closed(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', [
            'name' => 'x', 'email' => 'x@example.com',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);
    }

    public function test_user_without_role_cannot_open_panel(): void
    {
        $user = User::factory()->create();
        $this->assertFalse($user->canAccessPanel(Filament::getPanel('admin')));

        Role::findOrCreate('manager', 'web');
        $user->assignRole('manager');
        $this->assertTrue($user->fresh()->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_captured_but_underpaid_stays_partially_paid(): void
    {
        $order = $this->order();
        UsdPaymentSettlement::apply($order, 'venmo', 'CAPTURED', 1.00, 1);

        $order->refresh();
        $this->assertSame(OrderStatus::PartiallyPaid, $order->status);
        $this->assertEquals(1.00, (float) $order->paid_amount);
    }

    public function test_installments_add_up_to_paid(): void
    {
        $order = $this->order(['total_price' => 317, 'expected_amount' => 317]);
        UsdPaymentSettlement::apply($order, 'venmo', 'PARTIALLY_PAID', 300, 1);
        $this->assertSame(OrderStatus::PartiallyPaid, $order->fresh()->status);

        UsdPaymentSettlement::apply($order->fresh(), 'venmo', 'CAPTURED', 17, 1);
        $order->refresh();
        $this->assertSame(OrderStatus::Paid, $order->status);
        $this->assertEquals(317, (float) $order->paid_amount);
    }

    public function test_full_payment_is_paid(): void
    {
        $order = $this->order();
        UsdPaymentSettlement::apply($order, 'zelle', 'CAPTURED', 300, 2);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }

    public function test_legacy_order_without_expected_amount_keeps_old_behaviour(): void
    {
        $order = $this->order(['expected_amount' => null, 'expected_currency' => null]);
        UsdPaymentSettlement::apply($order, 'zelle', 'CAPTURED', 5, 3);
        $this->assertSame(OrderStatus::Paid, $order->fresh()->status);
    }
    private function captureCharge(): \ArrayObject
    {
        $captured = new \ArrayObject();
        $this->mock(PayEasyService::class, function ($m) use ($captured) {
            $m->shouldReceive('chargeCard')->andReturnUsing(function ($order, $params) use ($captured) {
                $captured['params'] = $params;
                throw new \RuntimeException('stop after capture');
            });
        });

        return $captured;
    }

    private function submit(Order $order, array $extra): void
    {
        $link = PaymentLink::create(['order_id' => $order->id, 'token' => 'tok' . uniqid(), 'expires_at' => now()->addDay()]);
        $domain = env('DOMAIN_PAYMENT', 'getsecurepay.net');

        $this->postJson("http://{$domain}/pay/{$link->token}/process", array_merge([
            'email' => 'p@example.com',
            'billingFirstname' => 'Pat',
            'billingLastname' => 'Payer',
            'billingAddress' => '1 Main St',
            'billingCountry' => 'US',
            'billingPhone' => '+12025550123',
            // The checkout always posts the card fields, empty for other methods.
            'cardNumber' => '', 'expiry' => '', 'cvc' => '',
        ], $extra));
    }

    public function test_payer_cannot_lower_venmo_amount(): void
    {
        $captured = $this->captureCharge();
        $order = $this->order(['expected_amount' => null, 'expected_currency' => null]);

        $this->submit($order, ['pay_method' => 'venmo', 'expected_amount' => 1, 'expected_currency' => 'USD', 'rate' => 1000]);

        $this->assertEquals(300.0, (float) $captured['params']['amount']);
        $this->assertSame('USD', $captured['params']['currency']);
        $this->assertEquals(300.0, (float) $order->fresh()->expected_amount);
    }

    public function test_payer_rate_is_ignored_for_eur_order(): void
    {
        CurrencyRate::query()->insert(['source' => 'USD', 'currency' => 'EUR', 'rate' => 0.92, 'created_at' => now(), 'updated_at' => now()]);
        $captured = $this->captureCharge();
        $order = $this->order(['currency' => 'EUR', 'rate' => 0.92, 'total_price' => 276, 'expected_amount' => null, 'expected_currency' => null]);

        $this->submit($order, ['pay_method' => 'zelle', 'currency' => 'EUR', 'rate' => 1000, 'expected_amount' => 0.28]);

        $this->assertEquals(300.0, (float) $captured['params']['amount']);
        $this->assertEquals(0.92, (float) $order->fresh()->rate);
    }
}
