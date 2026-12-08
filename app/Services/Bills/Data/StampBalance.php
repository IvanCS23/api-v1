<?php

namespace App\Services\Bills\Data;

use App\Enums\StampAlert;

/**
 * Saldo de facturas de un cliente sobre sus planes vigentes, con el aviso que toca.
 */
final readonly class StampBalance
{
    /**
     * @param  list<ContractedPlan>  $plans
     */
    public function __construct(
        public bool $hasPlan,
        public bool $unlimited,
        public ?int $total,
        public int $used,
        public ?int $remaining,
        public ?StampAlert $alert,
        public array $plans,
    ) {}

    /**
     * @param  list<ContractedPlan>  $plans
     */
    public static function fromPlans(array $plans, int $lowPercent): self
    {
        if ($plans === []) {
            return new self(false, false, 0, 0, 0, null, []);
        }

        $unlimited = array_filter($plans, fn (ContractedPlan $p) => $p->isUnlimited()) !== [];
        $limited = array_values(array_filter($plans, fn (ContractedPlan $p) => ! $p->isUnlimited()));

        $used = array_sum(array_map(fn (ContractedPlan $p) => $p->used, $plans));

        if ($unlimited) {
            return new self(true, true, null, $used, null, null, $plans);
        }

        $total = array_sum(array_map(fn (ContractedPlan $p) => (int) $p->total, $limited));
        $remaining = array_sum(array_map(fn (ContractedPlan $p) => (int) $p->remaining(), $limited));

        return new self(true, false, $total, $used, $remaining, self::alertFor($total, $remaining, $lowPercent), $plans);
    }

    public static function alertFor(int $total, int $remaining, int $lowPercent): ?StampAlert
    {
        if ($remaining <= 0) {
            return StampAlert::Exhausted;
        }

        $threshold = (int) ceil($total * max(0, $lowPercent) / 100);

        return $remaining <= $threshold ? StampAlert::Low : null;
    }

    public function canBill(): bool
    {
        return $this->hasPlan && ($this->unlimited || $this->remaining > 0);
    }

    /**
     * Forma que se devuelve en la API (campo "stamp_balance").
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'has_plan' => $this->hasPlan,
            'unlimited' => $this->unlimited,
            'total' => $this->total,
            'used' => $this->used,
            'remaining' => $this->remaining,
            'alert' => $this->alert?->value,
            'alert_message' => $this->alert?->message(),
        ];
    }
}
