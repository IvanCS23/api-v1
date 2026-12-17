<?php

use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Models\ClientPackage;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Services\Bills\BillService;
use App\Services\Bills\Exceptions\NoActivePlan;
use App\Services\Bills\InvoiceBills;
use App\Services\Registration\Exceptions\TrialAlreadyGranted;
use App\Services\Registration\TrialPackageService;
use App\Services\Subscriptions\BillingCalendar;
use App\Support\Billing\PacEnvironment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

/*
 * Registro de clientes: 3 facturas de prueba (modo Test), precio 0, no
 * comprables, una sola vez por empresa. Solo se consumen en facturas con
 * pac_environment = test.
 */

/** @return array{Company, User} */
function trialSetup(): array
{
    $company = Company::factory()->create();

    return [$company, User::factory()->client()->create(['company_id' => $company->id])];
}

test('grant crea la orden trial pagada en 0 y el paquete de 3 facturas por los días configurados', function () {
    config(['billing.trial_days' => 30]);
    [$company, $user] = trialSetup();

    $plan = app(TrialPackageService::class)->grant($company, $user);

    $order = Order::query()->findOrFail($plan->order_id);
    expect($order->kind)->toBe(OrderKind::Trial)
        ->and($order->status)->toBe(OrderStatus::Paid)
        ->and((float) $order->amount)->toBe(0.0)
        ->and($order->paid_at)->not->toBeNull()
        ->and($order->company_id)->toBe($company->id)
        ->and($plan->stamps_total)->toBe(3)
        ->and($plan->package_id)->toBe(Package::query()->where('code', Package::TRIAL_CODE)->value('id'))
        ->and($plan->start_date->toDateString())->toBe(app(BillingCalendar::class)->today()->toDateString())
        ->and($plan->end_date->toDateString())->toBe(app(BillingCalendar::class)->today()->addDays(29)->toDateString());
});

test('una sola prueba por empresa: el servicio la rechaza y el índice único también', function () {
    [$company, $user] = trialSetup();
    $service = app(TrialPackageService::class);
    $service->grant($company, $user);

    $other = User::factory()->client()->create(['company_id' => $company->id]);
    expect(fn () => $service->grant($company, $other))->toThrow(TrialAlreadyGranted::class);

    expect(ClientPackage::query()->where('company_id', $company->id)->count())->toBe(1);

    // La regla también está en la base: una segunda fila de la misma empresa choca.
    $order = Order::query()->create([
        'user_id' => $user->id, 'company_id' => $company->id,
        'package_id' => Package::query()->where('code', Package::TRIAL_CODE)->value('id'),
        'kind' => OrderKind::Trial, 'status' => OrderStatus::Paid, 'amount' => 0, 'currency' => 'MXN',
    ]);
    expect(fn () => DB::table('company_trials')->insert(['company_id' => $company->id, 'order_id' => $order->id, 'created_at' => now()]))
        ->toThrow(QueryException::class);
});

test('otra empresa sí recibe su propia prueba', function () {
    [$first, $firstUser] = trialSetup();
    [$second, $secondUser] = trialSetup();

    app(TrialPackageService::class)->grant($first, $firstUser);
    app(TrialPackageService::class)->grant($second, $secondUser);

    expect(DB::table('company_trials')->count())->toBe(2);
});

test('el paquete de prueba no aparece en /api/billing/packages ni acepta checkout', function () {
    [, $user] = trialSetup();

    $codes = collect(actingAs($user, 'api')->getJson('/api/billing/packages')->assertOk()->json('data'))->pluck('code');

    expect($codes)->not->toContain(Package::TRIAL_CODE)
        ->and($codes)->toContain('basico');

    actingAs($user, 'api')->postJson('/api/billing/checkout', ['package' => Package::TRIAL_CODE])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PACKAGE_NOT_AVAILABLE');

    expect(Order::query()->where('kind', OrderKind::Package->value)->count())->toBe(0);
});

test('la prueba se consume en Test y se ignora en Live', function () {
    [$company, $user] = trialSetup();
    app(TrialPackageService::class)->grant($company, $user);
    $bills = app(BillService::class);

    expect($bills->balanceFor($company->id, PacEnvironment::TEST)->remaining)->toBe(3)
        ->and($bills->balanceFor($company->id, PacEnvironment::LIVE)->hasPlan)->toBeFalse();

    expect(fn () => $bills->reserve($company->id, null, null, PacEnvironment::LIVE))->toThrow(NoActivePlan::class);

    $bills->reserve($company->id, null, null, PacEnvironment::TEST);
    expect($bills->balanceFor($company->id, PacEnvironment::TEST)->remaining)->toBe(2);
});

test('InvoiceBills usa el ambiente de la factura: una factura live no gasta la prueba', function () {
    config(['bills.enforce' => true]);
    [$company, $user] = trialSetup();
    app(TrialPackageService::class)->grant($company, $user);
    $invoices = app(InvoiceBills::class);

    $live = Invoice::factory()->create(['company_id' => $company->id, 'pac_environment' => PacEnvironment::LIVE]);
    $test = Invoice::factory()->create(['company_id' => $company->id, 'pac_environment' => PacEnvironment::TEST]);

    expect(fn () => $invoices->assertCanIssue($live))->toThrow(NoActivePlan::class)
        ->and(fn () => $invoices->reserve($live))->toThrow(NoActivePlan::class);

    $invoices->assertCanIssue($test);
    expect($invoices->reserve($test))->not->toBeNull()
        ->and(app(BillService::class)->balanceFor($company->id, PacEnvironment::TEST)->remaining)->toBe(2);
});

test('GET /api/billing/stamps informa la prueba vigente para el aviso de modo prueba', function () {
    config(['billing.trial_days' => 30]);
    [$company, $user] = trialSetup();
    app(TrialPackageService::class)->grant($company, $user);

    actingAs($user, 'api')->getJson('/api/billing/stamps')
        ->assertOk()
        ->assertJsonPath('stamp_balance.remaining', 3)
        ->assertJsonPath('trial.active', true)
        ->assertJsonPath('trial.total', 3)
        ->assertJsonPath('trial.remaining', 3)
        ->assertJsonPath('trial.expires_at', app(BillingCalendar::class)->today()->addDays(29)->toDateString());
});

test('GET /api/billing/stamps sin prueba la informa como disponible y no activa', function () {
    [, $user] = trialSetup();

    actingAs($user, 'api')->getJson('/api/billing/stamps')->assertOk()
        ->assertJsonPath('trial.active', false)
        ->assertJsonPath('trial.status', 'available')
        ->assertJsonPath('stamp_balance.has_plan', false);
});
