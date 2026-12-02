<?php

namespace App\Services\Subscriptions;

use App\Enums\ClientPackageStatus;
use App\Enums\SubscriptionStatusCode;
use App\Exceptions\BillingException;
use App\Models\ClientPackage;
use App\Models\Subscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Saldo de timbres de un usuario Client.
 *
 * - Con la suscripción anual vigente, los timbres son ilimitados.
 * - Sin ella, se usan los paquetes vigentes, primero el que vence antes
 *   (así se aprovechan los timbres que se perderían primero).
 *
 * Todavía no está conectado al timbrado PAC: consume() queda listo para
 * llamarse justo antes de timbrar.
 */
class StampBalanceService
{
    public function __construct(private readonly BillingCalendar $calendar) {}

    /**
     * @return array{unlimited: bool, available: int|null, subscription_ends_on: string|null, packages: list<array{id: int, package: string, remaining: int, total: int, end_date: string}>}
     */
    public function summary(User $user): array
    {
        $subscription = $this->activeSubscription($user);
        $packages = $this->activePackages($user)->load('package');

        return [
            'unlimited' => $subscription !== null,
            'available' => $subscription !== null ? null : $packages->sum(fn (ClientPackage $p): int => $p->remaining()),
            'subscription_ends_on' => $subscription?->end_date?->toDateString(),
            'packages' => $packages->map(fn (ClientPackage $p): array => [
                'id' => $p->id,
                'package' => $p->package?->name ?? '',
                'remaining' => $p->remaining(),
                'total' => $p->stamps_total,
                'end_date' => $p->end_date->toDateString(),
            ])->values()->all(),
        ];
    }

    /**
     * Descuenta timbres. Con suscripción vigente no descuenta nada.
     *
     * @throws BillingException Si no alcanza el saldo; en ese caso no se descuenta nada.
     */
    public function consume(User $user, int $quantity = 1): void
    {
        if ($quantity < 1) {
            return;
        }

        DB::transaction(function () use ($user, $quantity): void {
            if ($this->activeSubscription($user) !== null) {
                return;
            }

            $packages = $this->activePackages($user, lock: true);

            if ($packages->sum(fn (ClientPackage $p): int => $p->remaining()) < $quantity) {
                throw new BillingException('insufficient_stamps');
            }

            $pending = $quantity;

            foreach ($packages as $package) {
                $take = min($pending, $package->remaining());

                if ($take > 0) {
                    $package->increment('stamps_used', $take);
                    $pending -= $take;
                }

                if ($pending === 0) {
                    break;
                }
            }
        });
    }

    /**
     * Con autorrenovación, la suscripción sigue ilimitada durante los días de
     * gracia en que llega el cobro de renovación (los mismos que espera
     * SubscriptionService::expireDue). Sin autorrenovación, solo hasta end_date.
     */
    private function activeSubscription(User $user): ?Subscription
    {
        $today = $this->calendar->today();

        return Subscription::query()
            ->where('user_id', $user->id)
            ->where('subscription_status_id', SubscriptionStatus::idFor(SubscriptionStatusCode::Active))
            ->whereDate('start_date', '<=', $today->toDateString())
            ->where(fn ($query) => $query
                ->where(fn ($renewing) => $renewing
                    ->where('auto_renew', true)
                    ->whereDate('end_date', '>=', $today->subDays(BillingCalendar::RENEWAL_GRACE_DAYS)->toDateString()))
                ->orWhere(fn ($ending) => $ending
                    ->where('auto_renew', false)
                    ->whereDate('end_date', '>=', $today->toDateString())))
            ->first();
    }

    /**
     * Vigentes por fecha, aunque el comando de vencimiento aún no haya corrido.
     *
     * @return Collection<int, ClientPackage>
     */
    private function activePackages(User $user, bool $lock = false): Collection
    {
        $today = $this->calendar->today()->toDateString();

        return ClientPackage::query()
            ->where('user_id', $user->id)
            ->where('status', ClientPackageStatus::Active->value)
            ->whereDate('start_date', '<=', $today)
            ->whereDate('end_date', '>=', $today)
            ->whereColumn('stamps_used', '<', 'stamps_total')
            ->orderBy('end_date')
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
    }
}
