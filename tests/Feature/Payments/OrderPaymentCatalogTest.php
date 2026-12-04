<?php

use App\Enums\OrderKind;
use App\Enums\OrderStatus as OrderStatusEnum;
use App\Enums\PaymentStatusKey;
use App\Enums\PaymentTypeKey;
use App\Models\Order;
use App\Models\OrderStatus;
use App\Models\Package;
use App\Models\PaymentStatus;
use App\Models\PaymentType;
use App\Models\User;
use Database\Seeders\PaymentCatalogSeeder;

/*
 * Catálogos de pagos de Mercado Pago (payment_type, payment_status,
 * order_status) y su relación con orders. Sin seeder explícito: la migración
 * 2026_12_02_000007 los siembra.
 */

test('ORDER_STATUSES coincide exactamente con el enum de orders.status', function () {
    expect(PaymentCatalogSeeder::ORDER_STATUSES)
        ->toBe(array_map(fn (OrderStatusEnum $status): string => $status->value, OrderStatusEnum::cases()));
});

test('la migración deja sembrados los tres catálogos', function () {
    expect(PaymentType::query()->orderBy('id')->pluck('name')->all())
        ->toBe(array_map(fn (PaymentTypeKey $key): string => $key->value, PaymentTypeKey::cases()))
        ->and(PaymentStatus::query()->orderBy('id')->pluck('name')->all())
        ->toBe(array_map(fn (PaymentStatusKey $key): string => $key->value, PaymentStatusKey::cases()))
        ->and(OrderStatus::query()->orderBy('id')->pluck('name')->all())
        ->toBe(PaymentCatalogSeeder::ORDER_STATUSES);
});

test('el seeder es idempotente', function () {
    $before = PaymentType::query()->count() + PaymentStatus::query()->count() + OrderStatus::query()->count();

    (new PaymentCatalogSeeder)->run();

    expect(PaymentType::query()->count() + PaymentStatus::query()->count() + OrderStatus::query()->count())->toBe($before);
});

test('una orden nueva queda ligada a su order_status y a orders_has_packages', function () {
    $user = User::factory()->client()->create();
    $package = Package::query()->where('code', 'basico')->sole();

    $order = Order::create([
        'user_id' => $user->id,
        'company_id' => $user->company_id,
        'package_id' => $package->id,
        'kind' => OrderKind::Package,
        'status' => OrderStatusEnum::Pending,
        'amount' => $package->price,
        'currency' => $package->currency,
    ]);

    expect($order->orderStatus->name)->toBe('pending')
        ->and($order->packages->pluck('id')->all())->toBe([$package->id]);

    $order->update(['status' => OrderStatusEnum::Paid]);

    expect($order->fresh()->orderStatus->name)->toBe('paid');
});
