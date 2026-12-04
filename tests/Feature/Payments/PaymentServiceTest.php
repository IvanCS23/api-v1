<?php

namespace Tests\Feature\Payments;

use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatusKey;
use App\Enums\PaymentTypeKey;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Package;
use App\Models\User;
use App\Services\Payments\Exceptions\InvalidMercadoPagoPayment;
use App\Services\Payments\Exceptions\UnsupportedPaymentMethod;
use App\Services\Payments\PaymentService;
use Database\Seeders\PaymentCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    protected PaymentService $payments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PaymentCatalogSeeder::class);
        $this->payments = $this->app->make(PaymentService::class);
    }

    protected function mpPayment(array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => 1234567890,
            'status' => 'approved',
            'status_detail' => 'accredited',
            'payment_type_id' => 'credit_card',
            'payment_method_id' => 'visa',
            'transaction_amount' => 180,
            'currency_id' => 'MXN',
            'authorization_code' => 'AUTH01',
            'date_created' => '2026-12-02T10:00:00.000-06:00',
            'date_approved' => '2026-12-02T10:00:05.000-06:00',
            'external_reference' => 'order-1',
            'card' => ['first_six_digits' => '450995', 'last_four_digits' => '3704', 'cardholder' => ['name' => 'APRO']],
            'payer' => ['email' => 'cliente@example.com', 'identification' => ['number' => 'XAXX010101000']],
        ], $overrides);
    }

    public function test_records_an_approved_card_payment(): void
    {
        $payment = $this->payments->recordMercadoPagoPayment($this->mpPayment());

        $this->assertSame('1234567890', $payment->mp_payment_id);
        $this->assertSame(PaymentTypeKey::CreditCard, $payment->type->key());
        $this->assertSame(PaymentStatusKey::Approved, $payment->statusKey());
        $this->assertSame('**** 3704', $payment->card_numbers);
        $this->assertSame('AUTH01', $payment->authorization_code);
        $this->assertSame('180.0000', $payment->total);
        $this->assertSame('155.1724', $payment->subtotal);
        $this->assertSame('24.8276', $payment->iva);
    }

    public function test_stored_response_excludes_card_and_payer_data(): void
    {
        $payment = $this->payments->recordMercadoPagoPayment($this->mpPayment());
        $raw = OrderPayment::query()->whereKey($payment->id)->value('response');

        $this->assertStringNotContainsString('450995', $raw);
        $this->assertStringNotContainsString('cliente@example.com', $raw);
        $this->assertStringNotContainsString('XAXX010101000', $raw);
        $this->assertSame('accredited', json_decode($raw, true)['status_detail']);
        $this->assertArrayNotHasKey('response', $payment->toArray());
    }

    public function test_is_idempotent_by_mercado_pago_id(): void
    {
        $this->payments->recordMercadoPagoPayment($this->mpPayment(['status' => 'pending']));
        $this->payments->recordMercadoPagoPayment($this->mpPayment());

        $this->assertSame(1, OrderPayment::query()->count());
        $this->assertSame(PaymentStatusKey::Approved, OrderPayment::query()->first()->statusKey());
    }

    public function test_out_of_order_notification_does_not_downgrade_a_final_status(): void
    {
        $this->payments->recordMercadoPagoPayment($this->mpPayment());
        $payment = $this->payments->recordMercadoPagoPayment($this->mpPayment(['status' => 'in_process']));

        $this->assertSame(PaymentStatusKey::Approved, $payment->statusKey());
    }

    public function test_final_status_can_move_to_another_final_status(): void
    {
        $this->payments->recordMercadoPagoPayment($this->mpPayment());
        $payment = $this->payments->recordMercadoPagoPayment($this->mpPayment(['status' => 'refunded']));

        $this->assertSame(PaymentStatusKey::Refunded, $payment->statusKey());
    }

    public function test_records_a_pending_oxxo_payment_with_reference_and_expiration(): void
    {
        $payment = $this->payments->recordMercadoPagoPayment([
            'id' => 555,
            'status' => 'pending',
            'payment_type_id' => 'ticket',
            'payment_method_id' => 'oxxo',
            'transaction_amount' => 50,
            'date_created' => '2026-12-02T10:00:00.000-06:00',
            'date_of_expiration' => '2026-12-05T23:59:59.000-06:00',
            'transaction_details' => ['payment_method_reference_id' => '98765432'],
        ]);

        $this->assertSame(PaymentTypeKey::Cash, $payment->type->key());
        $this->assertSame(PaymentStatusKey::Pending, $payment->statusKey());
        $this->assertSame('98765432', $payment->authorization_code);
        $this->assertNotNull($payment->expire_date);
        $this->assertNull($payment->card_numbers);
    }

    public function test_links_the_payment_to_its_orders(): void
    {
        // No hay factory de Order: orden pendiente de un paquete, como la crea PackagePurchaseService.
        $user = User::factory()->client()->create();
        $package = Package::query()->where('code', 'empresario')->sole();
        $order = Order::create([
            'user_id' => $user->id,
            'company_id' => $user->company_id,
            'package_id' => $package->id,
            'kind' => OrderKind::Package,
            'status' => OrderStatus::Pending,
            'amount' => $package->price,
            'currency' => $package->currency,
        ]);

        $payment = $this->payments->recordMercadoPagoPayment($this->mpPayment(), $order);

        $this->assertSame($payment->id, $order->fresh()->payment_id);
        $this->assertTrue($payment->orders->contains($order));
    }

    public function test_rejects_unsupported_payment_type(): void
    {
        $this->expectException(UnsupportedPaymentMethod::class);

        try {
            $this->payments->recordMercadoPagoPayment($this->mpPayment(['payment_type_id' => 'digital_currency']));
        } finally {
            $this->assertSame(0, OrderPayment::query()->count());
        }
    }

    public function test_accepts_transaction_amount_as_string(): void
    {
        $payment = $this->payments->recordMercadoPagoPayment($this->mpPayment(['transaction_amount' => '24.50']));

        $this->assertSame('24.5000', $payment->total);
    }

    public function test_rejects_payment_without_id_or_valid_amount(): void
    {
        $this->expectException(InvalidMercadoPagoPayment::class);

        $this->payments->recordMercadoPagoPayment($this->mpPayment(['transaction_amount' => 'abc']));
    }
}
