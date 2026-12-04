<?php

namespace App\Services\Payments;

use App\Enums\UserRole;
use App\Models\OrderPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pagos de Mercado Pago que un usuario puede consultar, con su tipo, estado
 * y órdenes. Mismo alcance que OrderPaymentPolicy: Client solo los suyos;
 * Admin y Accountant los de su empresa. Las órdenes cargadas se limitan al
 * mismo alcance.
 */
class OrderPaymentQuery
{
    /**
     * @return Builder<OrderPayment>
     */
    public function visibleTo(User $user): Builder
    {
        $scope = $user->role === UserRole::Client
            ? fn ($orders) => $orders->where('user_id', $user->id)
            : fn ($orders) => $orders->where('company_id', $user->company_id);

        return OrderPayment::query()
            ->whereHas('orders', $scope)
            ->with([
                'type',
                'status',
                'orders' => fn ($orders) => $scope($orders)->with('package')->orderBy('id'),
            ]);
    }
}
