<?php

namespace Tests\Unit\Payments;

use App\Enums\PaymentTypeKey;
use App\Services\Payments\Checkout\ExpiringTypeConfigurator;
use App\Services\Payments\Checkout\RestrictedTypeConfigurator;
use App\Services\Payments\Exceptions\UnsupportedPaymentMethod;
use App\Services\Payments\Extractors\CardDetailsExtractor;
use App\Services\Payments\Extractors\DeferredDetailsExtractor;
use App\Services\Payments\Extractors\WalletDetailsExtractor;
use App\Services\Payments\Factories\AccountMoneyPaymentFactory;
use App\Services\Payments\Factories\BankTransferPaymentFactory;
use App\Services\Payments\Factories\CashPaymentFactory;
use App\Services\Payments\Factories\CreditCardPaymentFactory;
use App\Services\Payments\Factories\DebitCardPaymentFactory;
use App\Services\Payments\PaymentService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PaymentMethodFactoryTest extends TestCase
{
    public static function families(): array
    {
        return [
            'crédito' => [CreditCardPaymentFactory::class, PaymentTypeKey::CreditCard, RestrictedTypeConfigurator::class, CardDetailsExtractor::class],
            'débito' => [DebitCardPaymentFactory::class, PaymentTypeKey::DebitCard, RestrictedTypeConfigurator::class, CardDetailsExtractor::class],
            'efectivo' => [CashPaymentFactory::class, PaymentTypeKey::Cash, ExpiringTypeConfigurator::class, DeferredDetailsExtractor::class],
            'spei' => [BankTransferPaymentFactory::class, PaymentTypeKey::BankTransfer, ExpiringTypeConfigurator::class, DeferredDetailsExtractor::class],
            'saldo mp' => [AccountMoneyPaymentFactory::class, PaymentTypeKey::AccountMoney, RestrictedTypeConfigurator::class, WalletDetailsExtractor::class],
        ];
    }

    #[DataProvider('families')]
    public function test_each_factory_builds_its_family(string $factory, PaymentTypeKey $key, string $configurator, string $extractor): void
    {
        $f = new $factory;

        $this->assertSame($key, $f->key());
        $this->assertInstanceOf($configurator, $f->createCheckoutConfigurator());
        $this->assertInstanceOf($extractor, $f->createDetailsExtractor());
    }

    public function test_service_is_registered_with_all_configured_methods(): void
    {
        $service = $this->app->make(PaymentService::class);

        $this->assertSame(
            array_map(fn ($c) => (new $c)->key()->value, config('payments.methods')),
            array_column($service->availableMethods(), 'type'),
        );
        $this->assertSame($service, $this->app->make(PaymentService::class));
    }

    public function test_factory_for_resolves_aliases_and_rejects_unknown_types(): void
    {
        $service = $this->app->make(PaymentService::class);

        $this->assertInstanceOf(DebitCardPaymentFactory::class, $service->factoryFor('prepaid_card'));
        $this->assertInstanceOf(CashPaymentFactory::class, $service->factoryFor(PaymentTypeKey::Cash));

        $this->expectException(UnsupportedPaymentMethod::class);
        $service->factoryFor('digital_currency');
    }

    public function test_unregistered_method_is_not_supported(): void
    {
        $service = new PaymentService([new CreditCardPaymentFactory]);

        $this->assertTrue($service->supports('credit_card'));
        $this->assertFalse($service->supports('ticket'));
    }

    public function test_single_method_checkout_excludes_every_other_type(): void
    {
        $service = $this->app->make(PaymentService::class);

        $preference = $service->configureCheckout(['items' => [['title' => 'Paquete']]], PaymentTypeKey::Cash);
        $excluded = array_column($preference['payment_methods']['excluded_payment_types'], 'id');

        $this->assertNotContains('ticket', $excluded);
        $this->assertContains('credit_card', $excluded);
        $this->assertContains('account_money', $excluded);
        $this->assertContains('digital_wallet', $excluded);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}[+-]\d{2}:\d{2}$/', $preference['date_of_expiration']);
        $this->assertSame([['title' => 'Paquete']], $preference['items']);
    }

    public function test_default_checkout_only_excludes_unregistered_types(): void
    {
        $service = new PaymentService([new CreditCardPaymentFactory, new DebitCardPaymentFactory]);

        $excluded = array_column($service->configureCheckout([])['payment_methods']['excluded_payment_types'], 'id');

        $this->assertNotContains('credit_card', $excluded);
        $this->assertNotContains('debit_card', $excluded);
        $this->assertContains('ticket', $excluded);
    }

    public function test_card_extractor_only_keeps_masked_last_four(): void
    {
        $details = (new CardDetailsExtractor)->extract([
            'authorization_code' => 'A1B2C3',
            'card' => ['first_six_digits' => '450995', 'last_four_digits' => '3704', 'cardholder' => ['name' => 'APRO']],
        ]);

        $this->assertSame('**** 3704', $details->cardNumbers);
        $this->assertSame('APRO', $details->cardName);
        $this->assertSame('A1B2C3', $details->authorizationCode);
        $this->assertStringNotContainsString('450995', (string) $details->cardNumbers);
    }

    public function test_card_extractor_rejects_malformed_last_four(): void
    {
        $details = (new CardDetailsExtractor)->extract(['card' => ['last_four_digits' => '4509951234']]);

        $this->assertNull($details->cardNumbers);
    }

    public function test_deferred_extractor_reads_reference_and_expiration(): void
    {
        $details = (new DeferredDetailsExtractor)->extract([
            'date_of_expiration' => '2026-12-05T23:59:59.000-06:00',
            'transaction_details' => ['payment_method_reference_id' => '98765432'],
        ]);

        $this->assertSame('98765432', $details->authorizationCode);
        $this->assertSame('2026-12-05', $details->expireDate?->toDateString());
        $this->assertNull($details->cardNumbers);
    }

    public function test_transaction_amount_as_string_is_accepted(): void
    {
        // La referencia de MP muestra transaction_amount como "24.50" en el ejemplo.
        [, , $total] = $this->app->make(PaymentService::class)->breakdown((float) '24.50');

        $this->assertSame(24.5, $total);
    }

    public function test_breakdown_splits_iva_from_total(): void
    {
        config(['payments.iva_rate' => 0.16, 'payments.charges_include_iva' => true]);
        [$subtotal, $iva, $total] = $this->app->make(PaymentService::class)->breakdown(180.0);

        $this->assertSame(155.1724, $subtotal);
        $this->assertSame(24.8276, $iva);
        $this->assertSame(180.0, $total);
    }

    public function test_breakdown_without_iva(): void
    {
        config(['payments.charges_include_iva' => false]);

        $this->assertSame([50.0, 0.0, 50.0], $this->app->make(PaymentService::class)->breakdown(50.0));
    }
}
