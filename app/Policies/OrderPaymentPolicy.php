<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\Users\RoleService;

/**
 * Pagos de Mercado Pago (tabla payment) de paquetes y suscripciones. Solo
 * lectura: los escribe PaymentService desde el webhook.
 *
 * - billing_payments.view (RoleService): Admin, Accountant y Client.
 * - Client: solo pagos de órdenes suyas (orders.user_id).
 * - Admin y Accountant: los de su empresa (orders.company_id).
 *
 * El índice y el detalle se filtran con OrderPaymentQuery, así que un pago
 * ajeno responde 404, igual que un pago REP de otra empresa.
 */
class OrderPaymentPolicy
{
    public function __construct(private readonly RoleService $roles) {}

    public function viewAny(User $user): bool
    {
        return $this->roles->allows($user, Permission::BillingPaymentsView);
    }

    public function view(User $user, OrderPayment $payment): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        $orders = $payment->orders();

        return $user->role === UserRole::Client
            ? $orders->where('user_id', $user->id)->exists()
            : $orders->where('company_id', $user->company_id)->exists();
    }
}
