<?php

namespace App\Enums;

enum AuditAction: string
{
    case PasswordChanged = 'password_changed';
    case PasswordReset = 'password_reset';
    case SessionsRevoked = 'sessions_revoked';
    case Activated = 'activated';
    case Deactivated = 'deactivated';
    // Fase 6.31: cambio del propio nombre desde la web.
    case ProfileUpdated = 'profile_updated';
    // Fase 6.34: la venta se recalculó al facturar (cálculo estilo SAT);
    // metadata con el total anterior y el nuevo.
    case SaleTotalsRecalculated = 'sale_totals_recalculated';
    // Fase 6.35: se emitió el REP de un pago; metadata con cada documento
    // relacionado y el payment-summary del PAC.
    case PaymentIssued = 'payment_issued';
    // Fase 6.35: se pidió cancelar el REP; metadata con motivo y estado.
    case PaymentCancellationRequested = 'payment_cancellation_requested';
    // FAC-9: un Client con contraseña temporal entró con Google o Microsoft
    // y la temporal se reemplazó por una al azar; metadata con source y provider.
    case TemporaryPasswordDiscarded = 'temporary_password_discarded';

    // Registro de clientes: alguien creó su cuenta (y su empresa); metadata
    // con source (email o el proveedor social). Y la verificación del correo.
    case UserSelfRegistered = 'user_self_registered';

    case EmailVerified = 'email_verified';

    // Registro de clientes: el client capturó por primera vez los datos
    // fiscales de su empresa (/registro/completar); metadata con los campos.
    case CompanyFiscalDataCompleted = 'company_fiscal_data_completed';

    // Biblioteca: se dio o se quitó el permiso de operador de la plataforma
    // (users.is_platform_admin) con `php artisan platform:admin`; metadata
    // con source = console.
    case PlatformAdminGranted = 'platform_admin_granted';

    case PlatformAdminRevoked = 'platform_admin_revoked';
}
