<?php

namespace Tests\Feature\Bills;

use App\Enums\BillStatusKey;
use App\Enums\ClientPackageStatus;
use App\Enums\StampAlert;
use App\Enums\UserRole;
use App\Models\Bill;
use App\Models\ClientPackage;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Bills\BillService;
use App\Services\Bills\Exceptions\InvalidBillTransition;
use App\Services\Bills\Exceptions\InvoiceAlreadyBilled;
use App\Services\Bills\Exceptions\NoActivePlan;
use App\Services\Bills\Exceptions\StampsExhausted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesContractedPlans;
use Tests\TestCase;

/*
 * FAC-21: el saldo es de la empresa (company_id). Los planes los compra un
 * usuario Client de la empresa; reserve() recibe la empresa.
 */
class BillServiceTest extends TestCase
{
    use CreatesContractedPlans;
    use RefreshDatabase;

    protected BillService $bills;

    protected function setUp(): void
    {
        parent::setUp();
        config(['bills.low_balance_percent' => 20]);
        $this->bills = $this->app->make(BillService::class);
    }

    // ---- Dueño del saldo

    public function test_owner_is_the_company_of_whoever_bills(): void
    {
        $client = $this->makeClient();

        foreach ([UserRole::Admin, UserRole::Accountant, UserRole::Sales, UserRole::Employee, UserRole::Client] as $role) {
            $actor = User::factory()->create(['company_id' => $client->company_id, 'role' => $role]);

            $this->assertSame($client->company_id, $this->bills->ownerFor($actor)->id, $role->value);
        }
    }

    public function test_plans_of_every_client_of_the_company_add_up(): void
    {
        $first = $this->makeClient();
        $second = $this->makeClient($first->company);
        $this->givePackage($first, 10);
        $this->givePackage($second, 50);

        $this->assertSame(60, $this->bills->balanceFor($first->company_id)->remaining);
    }

    // ---- Creación solo con paquete o suscripción contratada

    public function test_cannot_bill_without_package_or_subscription(): void
    {
        $client = $this->makeClient();

        try {
            $this->bills->reserve($client->company_id);
            $this->fail('Debió lanzar NoActivePlan');
        } catch (NoActivePlan $e) {
            $this->assertSame('no_active_plan', $e->errorCode());
            $this->assertFalse($e->balance->hasPlan);
        }

        $this->assertSame(0, Bill::query()->count());
    }

    public function test_expired_package_does_not_allow_billing(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10, '-1 day', '-1 year');

        $this->expectException(NoActivePlan::class);
        $this->bills->reserve($client->company_id);
    }

    public function test_package_marked_expired_does_not_allow_billing(): void
    {
        $client = $this->makeClient();
        $purchase = $this->givePackage($client, 10);
        ClientPackage::query()->whereKey($purchase)->update(['status' => ClientPackageStatus::Expired->value]);

        $this->expectException(NoActivePlan::class);
        $this->bills->reserve($client->company_id);
    }

    public function test_expired_subscription_does_not_allow_billing(): void
    {
        $client = $this->makeClient();
        $this->giveSubscription($client, '-1 day');

        $this->expectException(NoActivePlan::class);
        $this->bills->reserve($client->company_id);
    }

    public function test_renewing_subscription_keeps_billing_during_grace_days(): void
    {
        $client = $this->makeClient();
        $this->giveSubscription($client, '-1 day', autoRenew: true);

        $this->assertTrue($this->bills->reserve($client->company_id)->balance->unlimited);
    }

    public function test_bill_with_package_is_linked_to_the_purchase(): void
    {
        $client = $this->makeClient();
        $purchase = $this->givePackage($client, 10);

        $reservation = $this->bills->reserve($client->company_id);

        $this->assertSame(BillStatusKey::Pending, $reservation->bill->statusKey());
        $this->assertSame($client->company_id, $reservation->bill->company_id);
        $this->assertDatabaseHas('bills_has_packages', [
            'bills_id' => $reservation->bill->id,
            'clients_has_packages_id' => $purchase,
        ]);
        $this->assertSame(9, $reservation->balance->remaining);
        $this->assertNull($reservation->balance->alert);
    }

    public function test_bill_with_subscription_is_unlimited_and_linked_to_it(): void
    {
        $client = $this->makeClient();
        $subscription = $this->giveSubscription($client);

        $reservation = $this->bills->reserve($client->company_id);

        $this->assertDatabaseHas('bills_has_subscriptions', [
            'bills_id' => $reservation->bill->id,
            'subscriptions_id' => $subscription,
        ]);
        $this->assertTrue($reservation->balance->unlimited);
        $this->assertNull($reservation->balance->alert);
    }

    public function test_subscription_is_used_before_packages(): void
    {
        $client = $this->makeClient();
        $purchase = $this->givePackage($client, 10);
        $this->giveSubscription($client);

        $this->bills->reserve($client->company_id);

        $this->assertDatabaseMissing('bills_has_packages', ['clients_has_packages_id' => $purchase]);
    }

    public function test_stamps_used_column_is_not_written_nor_read(): void
    {
        $client = $this->makeClient();
        $purchase = $this->givePackage($client, 10);
        // Un valor viejo en stamps_used no cambia el saldo.
        ClientPackage::query()->whereKey($purchase)->update(['stamps_used' => 7]);

        $reservation = $this->bills->reserve($client->company_id);

        $this->assertSame(9, $reservation->balance->remaining);
        $this->assertSame(7, ClientPackage::query()->whereKey($purchase)->value('stamps_used'));
    }

    // ---- Aviso de pocas facturas

    public function test_low_balance_alert_when_twenty_percent_or_less_remains(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);

        for ($i = 1; $i <= 7; $i++) {
            $reservation = $this->bills->reserve($client->company_id);
        }
        $this->assertSame(3, $reservation->balance->remaining);
        $this->assertNull($reservation->balance->alert);

        $reservation = $this->bills->reserve($client->company_id);
        $this->assertSame(2, $reservation->balance->remaining);
        $this->assertSame(StampAlert::Low, $reservation->balance->alert);
    }

    // ---- Aviso de facturas en paquete terminadas

    public function test_exhausted_alert_when_last_bill_is_used(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);

        for ($i = 1; $i <= 10; $i++) {
            $reservation = $this->bills->reserve($client->company_id);
        }

        $this->assertSame(0, $reservation->balance->remaining);
        $this->assertSame(StampAlert::Exhausted, $reservation->balance->alert);
        $this->assertSame(StampAlert::Exhausted, $this->bills->balanceFor($client->company_id)->alert);
    }

    // ---- Limitación si el paquete se terminó

    public function test_cannot_bill_after_package_is_exhausted(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);
        for ($i = 1; $i <= 10; $i++) {
            $this->bills->reserve($client->company_id);
        }

        try {
            $this->bills->reserve($client->company_id);
            $this->fail('Debió lanzar StampsExhausted');
        } catch (StampsExhausted $e) {
            $this->assertSame('stamps_exhausted', $e->errorCode());
            $this->assertSame(StampAlert::Exhausted, $e->balance->alert);
        }

        $this->assertSame(10, $this->bills->countFor($client->company_id));
    }

    public function test_buying_a_new_package_unblocks_billing(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);
        for ($i = 1; $i <= 10; $i++) {
            $this->bills->reserve($client->company_id);
        }

        $this->givePackage($client, 50);
        $reservation = $this->bills->reserve($client->company_id);

        $this->assertSame(49, $reservation->balance->remaining);
        $this->assertSame(60, $reservation->balance->total);
    }

    // ---- Orden de consumo, estados y conteo

    public function test_package_expiring_first_is_consumed_first(): void
    {
        $client = $this->makeClient();
        $later = $this->givePackage($client, 10, '+6 months', '-2 days');
        $sooner = $this->givePackage($client, 10, '+1 month');

        $reservation = $this->bills->reserve($client->company_id);

        $this->assertSame($sooner, (int) DB::table('bills_has_packages')->where('bills_id', $reservation->bill->id)->value('clients_has_packages_id'));
        $this->assertNotSame($later, $sooner);
    }

    public function test_failed_stamp_releases_the_bill(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);

        $reservation = $this->bills->reserve($client->company_id);
        $this->bills->markFailed($reservation->bill);

        $this->assertSame(10, $this->bills->balanceFor($client->company_id)->remaining);
        $this->assertSame(0, $this->bills->countFor($client->company_id));
        $this->assertSame(1, $this->bills->countFor($client->company_id, includeFailed: true));
    }

    public function test_cancelled_cfdi_keeps_consuming_the_bill(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);

        $bill = $this->bills->reserve($client->company_id)->bill;
        $bill = $this->bills->markStamped($bill, '5FB2822E-396D-4725-8521-CDC4BDD20CCF', 'cfdi/1/a.xml', 'a.xml');
        $bill = $this->bills->markCancelled($bill);

        $this->assertSame(BillStatusKey::Cancelled, $bill->statusKey());
        $this->assertSame(9, $this->bills->balanceFor($client->company_id)->remaining);
    }

    public function test_mark_stamped_saves_cfdi_data(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);

        $bill = $this->bills->markStamped($this->bills->reserve($client->company_id)->bill, 'UUID-1', 'cfdi/1/f.xml', 'f.xml');

        $this->assertSame(BillStatusKey::Stamped, $bill->statusKey());
        $this->assertSame('UUID-1', $bill->cfdi);
        $this->assertArrayNotHasKey('file_location', $bill->toArray());
    }

    public function test_mark_stamped_without_files_yet(): void
    {
        // El XML lo descarga después un job (cfdi_xml_path); al timbrar puede no existir.
        $client = $this->makeClient();
        $this->givePackage($client, 10);

        $bill = $this->bills->markStamped($this->bills->reserve($client->company_id)->bill, 'UUID-2');

        $this->assertSame(BillStatusKey::Stamped, $bill->statusKey());
        $this->assertNull($bill->file_name);
    }

    public function test_invalid_transitions_are_rejected(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);
        $bill = $this->bills->reserve($client->company_id)->bill;
        $this->bills->markFailed($bill);

        $this->expectException(InvalidBillTransition::class);
        $this->bills->markStamped($bill, 'UUID-2', 'x', 'x');
    }

    public function test_balances_are_isolated_per_company(): void
    {
        $a = $this->makeClient();
        $b = $this->makeClient();
        $this->givePackage($a, 10);
        $this->givePackage($b, 10);

        $this->bills->reserve($a->company_id);
        $this->bills->reserve($a->company_id);

        $this->assertSame(8, $this->bills->balanceFor($a->company_id)->remaining);
        $this->assertSame(10, $this->bills->balanceFor($b->company_id)->remaining);
        $this->assertSame(0, $this->bills->countFor($b->company_id));
    }

    // ---- Reserva idempotente por factura

    public function test_reserving_again_for_an_invoice_with_a_pending_bill_reuses_it(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);
        $invoice = Invoice::factory()->create(['company_id' => $client->company_id]);

        $first = $this->bills->reserve($client->company_id, $invoice->id);
        $second = $this->bills->reserve($client->company_id, $invoice->id);

        $this->assertSame($first->bill->id, $second->bill->id);
        $this->assertSame(9, $second->balance->remaining);
        $this->assertSame(1, Bill::query()->count());
    }

    public function test_reserving_after_a_failed_bill_takes_a_new_one(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);
        $invoice = Invoice::factory()->create(['company_id' => $client->company_id]);

        $failed = $this->bills->markFailed($this->bills->reserve($client->company_id, $invoice->id)->bill);
        $retry = $this->bills->reserve($client->company_id, $invoice->id);

        $this->assertNotSame($failed->id, $retry->bill->id);
        $this->assertSame(BillStatusKey::Failed, $failed->fresh()->statusKey());
        $this->assertSame(9, $retry->balance->remaining);
    }

    public function test_reserving_for_an_invoice_already_stamped_is_rejected(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);
        $invoice = Invoice::factory()->create(['company_id' => $client->company_id]);
        $this->bills->markStamped($this->bills->reserve($client->company_id, $invoice->id)->bill, 'UUID-3');

        try {
            $this->bills->reserve($client->company_id, $invoice->id);
            $this->fail('Debió lanzar InvoiceAlreadyBilled');
        } catch (InvoiceAlreadyBilled) {
            $this->assertSame(9, $this->bills->balanceFor($client->company_id)->remaining);
        }
    }

    public function test_pending_bill_of_an_invoice_is_reused_even_if_the_package_ran_out(): void
    {
        $client = $this->makeClient();
        $this->givePackage($client, 10);
        $invoice = Invoice::factory()->create(['company_id' => $client->company_id]);
        $pending = $this->bills->reserve($client->company_id, $invoice->id)->bill;
        for ($i = 2; $i <= 10; $i++) {
            $this->bills->reserve($client->company_id);
        }

        $this->assertSame($pending->id, $this->bills->reserve($client->company_id, $invoice->id)->bill->id);
        $this->bills->assertCanBill($client->company_id, $invoice->id);
        $this->assertSame(10, $this->bills->countFor($client->company_id));
    }
}
