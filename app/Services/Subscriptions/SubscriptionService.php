<?php

namespace App\Services\Subscriptions;

use App\Enums\ClientPackageStatus;
use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatusCode;
use App\Enums\UserRole;
use App\Exceptions\BillingException;
use App\Models\ClientPackage;
use App\Models\Order;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ciclo de vida de la suscripción anual y vencimiento de paquetes.
 */
class SubscriptionService
{
    public function __construct(
        private readonly MercadoPagoClient $mercadoPago,
        private readonly BillingCalendar $calendar,
    ) {}

    /**
     * La suscripción activa o pendiente de pago de la empresa del usuario, la
     * haya contratado quien sea: el plan es de la empresa, como el saldo.
     */
    public function currentFor(User $user, bool $lock = false): ?Subscription
    {
        return $user->company_id === null ? null : $this->currentForCompany($user->company_id, $lock);
    }

    public function currentForCompany(int $companyId, bool $lock = false): ?Subscription
    {
        $statusIds = SubscriptionStatus::query()
            ->whereIn('code', [SubscriptionStatusCode::Active->value, SubscriptionStatusCode::Pending->value])
            ->pluck('id');

        return Subscription::query()
            ->with('status', 'package')
            ->where('company_id', $companyId)
            ->whereIn('subscription_status_id', $statusIds)
            ->latest('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();
    }

    /**
     * Activa o desactiva la autorrenovación. Desactivarla solo se permite
     * hasta 7 días antes del vencimiento; después, la renovación ya está en
     * curso. En Mercado Pago, desactivar = pausar la suscripción (se puede
     * reactivar); no se cancela, porque una cancelación es definitiva.
     *
     * Como contratar, sólo lo cambia un client de la empresa; los demás roles
     * únicamente ven el plan.
     *
     * @throws BillingException
     */
    public function setAutoRenew(User $user, bool $enabled): Subscription
    {
        if ($user->role !== UserRole::Client) {
            throw new BillingException('role_not_allowed');
        }

        $subscription = $this->currentFor($user);

        if ($subscription === null || ! $subscription->hasStatus(SubscriptionStatusCode::Active)) {
            throw new BillingException('subscription_not_found');
        }

        if ($subscription->auto_renew === $enabled) {
            return $subscription;
        }

        if (! $enabled && $this->calendar->today()->greaterThan($this->calendar->autoRenewDeadline($subscription->end_date))) {
            throw new BillingException('auto_renew_deadline_passed');
        }

        if (filled($subscription->mp_preapproval_id)) {
            try {
                $this->mercadoPago->updatePreapprovalStatus(
                    $subscription->mp_preapproval_id,
                    $enabled ? 'authorized' : 'paused',
                );
            } catch (Throwable $e) {
                Log::warning('billing.mercadopago_auto_renew_failed', [
                    'subscription_id' => $subscription->id,
                    'exception' => $e::class,
                ]);

                throw new BillingException('payment_provider_error');
            }
        }

        $subscription->update([
            'auto_renew' => $enabled,
            'auto_renew_changed_at' => now(),
        ]);

        return $subscription->fresh(['status', 'package']);
    }

    /**
     * Cancela una suscripción que nunca se pagó (checkout abandonado o
     * fallido). Avisar a Mercado Pago es de mejor esfuerzo.
     */
    public function cancelPending(Subscription $subscription, bool $notifyProvider = true): void
    {
        if ($notifyProvider && filled($subscription->mp_preapproval_id)) {
            try {
                $this->mercadoPago->updatePreapprovalStatus($subscription->mp_preapproval_id, 'cancelled');
            } catch (Throwable $e) {
                Log::info('billing.mercadopago_cancel_pending_failed', [
                    'subscription_id' => $subscription->id,
                    'exception' => $e::class,
                ]);
            }
        }

        $subscription->update([
            'subscription_status_id' => SubscriptionStatus::idFor(SubscriptionStatusCode::Cancelled),
            'auto_renew' => false,
        ]);

        if ($subscription->order_id !== null) {
            Order::query()
                ->whereKey($subscription->order_id)
                ->where('status', OrderStatus::Pending->value)
                ->update(['status' => OrderStatus::Cancelled->value]);
        }
    }

    /**
     * Marca como vencidos los paquetes y suscripciones cuya vigencia terminó.
     * Los timbres no usados de un paquete vencido se pierden.
     *
     * Una suscripción con autorrenovación espera unos días de gracia para
     * que llegue el cobro de Mercado Pago antes de vencerse.
     *
     * @return array{packages: int, subscriptions: int}
     */
    public function expireDue(): array
    {
        $today = $this->calendar->today()->toDateString();
        $graceLimit = $this->calendar->today()->subDays(BillingCalendar::RENEWAL_GRACE_DAYS)->toDateString();

        $packages = ClientPackage::query()
            ->where('status', ClientPackageStatus::Active->value)
            ->where('end_date', '<', $today)
            ->update(['status' => ClientPackageStatus::Expired->value]);

        $activeId = SubscriptionStatus::idFor(SubscriptionStatusCode::Active);
        $expiredId = SubscriptionStatus::idFor(SubscriptionStatusCode::Expired);

        $subscriptions = DB::transaction(function () use ($activeId, $expiredId, $today, $graceLimit): int {
            $withoutRenewal = Subscription::query()
                ->where('subscription_status_id', $activeId)
                ->where('auto_renew', false)
                ->where('end_date', '<', $today)
                ->update(['subscription_status_id' => $expiredId]);

            $renewalNotPaid = Subscription::query()
                ->where('subscription_status_id', $activeId)
                ->where('auto_renew', true)
                ->where('end_date', '<', $graceLimit)
                ->update(['subscription_status_id' => $expiredId]);

            return $withoutRenewal + $renewalNotPaid;
        });

        return ['packages' => $packages, 'subscriptions' => $subscriptions];
    }
}
