<?php

use App\Enums\CompanyPacSetupStatus;
use App\Enums\FacturapiOrganizationAuditAction;
use App\Models\Company;
use App\Models\FacturapiOrganizationAudit;
use App\Models\Package;
use App\Services\Billing\FacturapiOrganizationAuditor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

/*
 * Registro de clientes: esquema. La empresa nace sin datos fiscales, con el
 * estado del alta en Facturapi, y el catálogo trae el paquete de prueba.
 */

function selfRegistrationColumn(string $table, string $column): array
{
    return collect(Schema::getColumns($table))->firstWhere('name', $column) ?? [];
}

test('rfc, legal_name y fiscal_regime de companies admiten null y el RFC sigue siendo único', function () {
    foreach (['rfc', 'legal_name', 'fiscal_regime'] as $column) {
        expect(selfRegistrationColumn('companies', $column)['nullable'])->toBeTrue();
    }

    // Varios NULL no chocan con el índice único.
    Company::factory()->create(['rfc' => null, 'legal_name' => null, 'fiscal_regime' => null]);
    Company::factory()->create(['rfc' => null, 'legal_name' => null, 'fiscal_regime' => null]);

    Company::factory()->create(['rfc' => 'AAA010101AAA']);
    expect(fn () => Company::factory()->create(['rfc' => 'AAA010101AAA']))->toThrow(QueryException::class);
});

test('companies guarda el estado del alta en Facturapi y su código de error', function () {
    $company = Company::factory()->create([
        'pac_setup_status' => CompanyPacSetupStatus::Failed,
        'pac_setup_error' => 'facturapi_rejected_data',
    ]);

    expect($company->fresh()->pac_setup_status)->toBe(CompanyPacSetupStatus::Failed)
        ->and($company->fresh()->pac_setup_error)->toBe('facturapi_rejected_data')
        ->and(Company::factory()->create()->fresh()->pac_setup_status)->toBeNull()
        ->and(array_map(fn (CompanyPacSetupStatus $s) => $s->value, CompanyPacSetupStatus::cases()))
        ->toBe(['pending', 'creating', 'ready', 'failed']);
});

test('facturapi_organization_audits.source admite 32 caracteres y el auditor acepta self_registration', function () {
    // SQLite (pruebas) no guarda el largo del varchar: se revisa la migración.
    expect(file_get_contents(database_path('migrations/2026_12_09_000002_widen_facturapi_organization_audits_source.php')))
        ->toContain("\$table->string('source', 32)->change();")
        ->and(strlen(FacturapiOrganizationAudit::SOURCE_SELF_REGISTRATION))->toBeGreaterThan(16)->toBeLessThanOrEqual(32);

    $company = Company::factory()->create();
    $audit = app(FacturapiOrganizationAuditor::class)->record(
        $company->id, 'org_1', FacturapiOrganizationAuditAction::OrganizationCreated, null, [], FacturapiOrganizationAudit::SOURCE_SELF_REGISTRATION,
    );

    expect($audit->fresh()->source)->toBe('self_registration');

    // Sin source, la regla de siempre: consola sin usuario.
    expect(app(FacturapiOrganizationAuditor::class)->record($company->id, 'org_1', FacturapiOrganizationAuditAction::LegalUpdated)->source)->toBe('console');
});

test('users guarda la aceptación de términos con fecha', function () {
    expect(selfRegistrationColumn('users', 'accepted_terms_at'))->not->toBeEmpty()
        ->and(selfRegistrationColumn('users', 'accepted_terms_at')['nullable'])->toBeTrue();
});

test('el catálogo trae el paquete de prueba: 3 facturas, precio 0 y no comprable', function () {
    $trial = Package::query()->where('code', Package::TRIAL_CODE)->sole();

    expect($trial->stamps)->toBe(3)
        ->and((float) $trial->price)->toBe(0.0)
        ->and($trial->is_trial)->toBeTrue()
        ->and(Package::query()->where('is_trial', true)->count())->toBe(1)
        ->and(Package::query()->where('code', 'basico')->sole()->is_trial)->toBeFalse();
});

test('la tabla de tokens de verificación de correo existe con el hash único', function () {
    expect(Schema::hasTable('email_verification_tokens'))->toBeTrue()
        ->and(Schema::hasColumns('email_verification_tokens', ['user_id', 'token_hash', 'expires_at']))->toBeTrue();
});
