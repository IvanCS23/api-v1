<?php

namespace App\Services\Bills\Data;

use Carbon\CarbonImmutable;

/**
 * Un plan vigente del cliente: una compra de paquete (clients_has_packages)
 * o una suscripción. total = null significa ilimitado (Premium).
 */
final readonly class ContractedPlan
{
    public const PACKAGE = 'package';

    public const SUBSCRIPTION = 'subscription';

    public function __construct(
        public string $kind,
        public int $id,
        public ?int $packageId,
        public ?int $total,
        public int $used,
        public ?CarbonImmutable $expiresAt,
        // Registro de clientes: paquete de prueba; sólo se consume en Test.
        public bool $trial = false,
    ) {}

    public function isUnlimited(): bool
    {
        return $this->total === null;
    }

    public function remaining(): ?int
    {
        return $this->total === null ? null : max(0, $this->total - $this->used);
    }

    public function hasStamps(): bool
    {
        return $this->isUnlimited() || $this->remaining() > 0;
    }
}
