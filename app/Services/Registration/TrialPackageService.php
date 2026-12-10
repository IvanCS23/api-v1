<?php

namespace App\Services\Registration;

use App\Enums\ClientPackageStatus;
use App\Enums\OrderKind;
use App\Enums\OrderStatus;
use App\Models\ClientPackage;
use App\Models\Company;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Services\Registration\Exceptions\TrialAlreadyGranted;
use App\Services\Subscriptions\BillingCalendar;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Registro de clientes: paquete de prueba de la empresa nueva.
 *
 * - Orden kind = trial, monto 0, pagada al crearse (clients_has_packages
 *   exige order_id).
 * - Vigencia: config('billing.trial_days') días, contando hoy.
 * - Una sola vez por empresa: company_trials.company_id es único; la
 *   revisión previa sólo da un error claro antes de tocar la base.
 * - Sólo se consume en facturas Test (ContractedPlans lo ignora en Live).
 */
final class TrialPackageService
{
    public function __construct(private readonly BillingCalendar $calendar) {}

    /**
     * @throws TrialAlreadyGranted
     */
    public function grant(Company $company, User $user): ClientPackage
    {
        $package = Package::query()->where('code', Package::TRIAL_CODE)->where('is_trial', true)->sole();

        try {
            return DB::transaction(function () use ($company, $user, $package): ClientPackage {
                if (DB::table('company_trials')->where('company_id', $company->id)->exists()) {
                    throw new TrialAlreadyGranted($company->id);
                }

                $order = Order::query()->create([
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'package_id' => $package->id,
                    'kind' => OrderKind::Trial,
                    'status' => OrderStatus::Paid,
                    'amount' => 0,
                    'currency' => $package->currency,
                    'paid_at' => now(),
                ]);

                DB::table('company_trials')->insert([
                    'company_id' => $company->id,
                    'order_id' => $order->id,
                    'created_at' => now(),
                ]);

                $start = $this->calendar->today();

                return ClientPackage::query()->create([
                    'user_id' => $user->id,
                    'company_id' => $company->id,
                    'package_id' => $package->id,
                    'order_id' => $order->id,
                    'status' => ClientPackageStatus::Active,
                    'stamps_total' => (int) $package->stamps,
                    'start_date' => $start->toDateString(),
                    'end_date' => $start->addDays(max(1, (int) config('billing.trial_days', 30)) - 1)->toDateString(),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw new TrialAlreadyGranted($company->id);
        }
    }
}
