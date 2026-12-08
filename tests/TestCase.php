<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // FAC-21: emitir exige saldo contratado. Las pruebas de timbrado que
        // no tratan del saldo usan empresas sin plan; las de saldo
        // (tests/Feature/Bills) lo vuelven a encender.
        config(['bills.enforce' => false]);
    }
}
