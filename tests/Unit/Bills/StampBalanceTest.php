<?php

namespace Tests\Unit\Bills;

use App\Enums\BillStatusKey;
use App\Enums\StampAlert;
use App\Services\Bills\Data\ContractedPlan;
use App\Services\Bills\Data\StampBalance;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StampBalanceTest extends TestCase
{
    private function package(?int $total, int $used, int $id = 1): ContractedPlan
    {
        return new ContractedPlan(ContractedPlan::PACKAGE, $id, 1, $total, $used, null);
    }

    public static function thresholds(): array
    {
        return [
            'básico quedan 3: sin aviso' => [10, 7, null],
            'básico quedan 2: pocas' => [10, 8, StampAlert::Low],
            'básico quedan 1: pocas' => [10, 9, StampAlert::Low],
            'básico quedan 0: terminadas' => [10, 10, StampAlert::Exhausted],
            'empresario quedan 11: sin aviso' => [50, 39, null],
            'empresario quedan 10: pocas' => [50, 40, StampAlert::Low],
            'empresario quedan 0: terminadas' => [50, 50, StampAlert::Exhausted],
        ];
    }

    #[DataProvider('thresholds')]
    public function test_alert_by_remaining_percentage(int $total, int $used, ?StampAlert $expected): void
    {
        $balance = StampBalance::fromPlans([$this->package($total, $used)], 20);

        $this->assertSame($expected, $balance->alert);
        $this->assertSame($total - $used, $balance->remaining);
    }

    public function test_several_packages_are_added_together(): void
    {
        // 10 agotado + 50 con 45 libres = 45 de 60: sin aviso.
        $balance = StampBalance::fromPlans([$this->package(10, 10, 1), $this->package(50, 5, 2)], 20);

        $this->assertSame(60, $balance->total);
        $this->assertSame(45, $balance->remaining);
        $this->assertNull($balance->alert);
        $this->assertTrue($balance->canBill());
    }

    public function test_unlimited_plan_never_alerts(): void
    {
        $balance = StampBalance::fromPlans([$this->package(null, 500), $this->package(10, 10, 2)], 20);

        $this->assertTrue($balance->unlimited);
        $this->assertNull($balance->remaining);
        $this->assertNull($balance->alert);
        $this->assertTrue($balance->canBill());
    }

    public function test_without_plans_cannot_bill_and_has_no_alert(): void
    {
        $balance = StampBalance::fromPlans([], 20);

        $this->assertFalse($balance->hasPlan);
        $this->assertFalse($balance->canBill());
        $this->assertNull($balance->alert);
    }

    public function test_exhausted_balance_cannot_bill(): void
    {
        $this->assertFalse(StampBalance::fromPlans([$this->package(10, 10)], 20)->canBill());
    }

    public function test_to_array_exposes_alert_and_message(): void
    {
        $data = StampBalance::fromPlans([$this->package(10, 9)], 20)->toArray();

        $this->assertSame('low', $data['alert']);
        $this->assertSame(1, $data['remaining']);
        $this->assertNotEmpty($data['alert_message']);
    }

    public function test_status_transitions_and_consumption(): void
    {
        $this->assertTrue(BillStatusKey::Pending->canTransitionTo(BillStatusKey::Stamped));
        $this->assertTrue(BillStatusKey::Pending->canTransitionTo(BillStatusKey::Failed));
        $this->assertTrue(BillStatusKey::Stamped->canTransitionTo(BillStatusKey::Cancelled));
        $this->assertFalse(BillStatusKey::Failed->canTransitionTo(BillStatusKey::Stamped));
        $this->assertFalse(BillStatusKey::Cancelled->canTransitionTo(BillStatusKey::Stamped));
        $this->assertFalse(BillStatusKey::Pending->canTransitionTo(BillStatusKey::Cancelled));

        $this->assertTrue(BillStatusKey::Cancelled->consumesStamp());
        $this->assertFalse(BillStatusKey::Failed->consumesStamp());
    }
}
