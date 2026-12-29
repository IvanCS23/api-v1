<?php

use App\Enums\SocialProvider;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BillController;
use App\Http\Controllers\Api\BillingController;
use App\Http\Controllers\Api\BillingPaymentController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\CompanyCsdController;
use App\Http\Controllers\Api\CompanyEmailSettingsController;
use App\Http\Controllers\Api\CompanyFiscalController;
use App\Http\Controllers\Api\CompanyLogoController;
use App\Http\Controllers\Api\EmployeController;
use App\Http\Controllers\Api\InvoiceArtifactController;
use App\Http\Controllers\Api\InvoiceBillingController;
use App\Http\Controllers\Api\InvoiceBusinessActionController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\InvoiceItemController;
use App\Http\Controllers\Api\InvoicePacActionController;
use App\Http\Controllers\Api\Library\LibraryController;
use App\Http\Controllers\Api\MercadoPagoWebhookController;
use App\Http\Controllers\Api\MyPasswordController;
use App\Http\Controllers\Api\PasswordRecoveryController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\Platform\PlatformLibraryCategoryController;
use App\Http\Controllers\Api\Platform\PlatformLibraryController;
use App\Http\Controllers\Api\Platform\PlatformTipController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\QuoteController;
use App\Http\Controllers\Api\QuoteItemController;
use App\Http\Controllers\Api\Registration\CompleteRegistrationController;
use App\Http\Controllers\Api\Registration\EmailVerificationController;
use App\Http\Controllers\Api\Registration\RegistrationController;
use App\Http\Controllers\Api\Registration\SocialRegistrationController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\SaleItemController;
use App\Http\Controllers\Api\SatCatalogController;
use App\Http\Controllers\Api\SocialLoginController;
use App\Http\Controllers\Api\TaxRateController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserSecurityController;
use Illuminate\Support\Facades\Route;

// Public routes
Route::get('/login', function () {
    $frontendUrl = rtrim((string) config('app.frontend_url'), '/');

    return redirect()->away($frontendUrl.'/login');
});
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Login social (Google y Microsoft) solo para usuarios Client existentes.
// El callback entrega un código de un solo uso, atado al navegador con
// code_challenge/code_verifier; el token nunca va en la URL.
Route::get('/auth/{provider}/redirect', [SocialLoginController::class, 'redirect'])
    ->whereIn('provider', SocialProvider::values())
    ->middleware('throttle:social-login');
Route::get('/auth/{provider}/callback', [SocialLoginController::class, 'callback'])
    ->whereIn('provider', SocialProvider::values())
    ->middleware('throttle:social-login');
Route::post('/auth/social/exchange', [SocialLoginController::class, 'exchange'])->middleware('throttle:social-exchange');

// Registro de clientes: crea la empresa y su usuario client (con correo o con
// el ticket del login social) y verifica el correo con el enlace enviado.
Route::post('/register', [RegistrationController::class, 'register'])->middleware('throttle:registration');
Route::post('/register/social', [SocialRegistrationController::class, 'register'])->middleware('throttle:registration');
Route::post('/email/verify', [EmailVerificationController::class, 'verify'])->middleware('throttle:email-verify');

// Webhooks de Mercado Pago: sin autenticación; el controlador valida la firma
// x-signature y confirma cada recurso consultando la API.
Route::post('/webhooks/mercadopago', MercadoPagoWebhookController::class)->middleware('throttle:mercadopago-webhook');

// Fase 6.32: recuperación de contraseña por correo, sin sesión.
Route::post('/password/forgot', [PasswordRecoveryController::class, 'forgot'])->middleware('throttle:password-forgot');
Route::post('/password/reset', [PasswordRecoveryController::class, 'reset'])->middleware('throttle:password-reset');

// Protected routes (require valid API token and an active user)
// Fase 6.32: `password.current` bloquea todo mientras el usuario deba cambiar
// su contraseña, salvo las tres rutas que lo quitan explícitamente.
// Fase 6.35 (D10): límite general de 120 peticiones por minuto por usuario
// (antes 60: una pantalla hace ~10 peticiones). Login (10/min) y la
// recuperación de contraseña conservan sus límites estrictos.
Route::middleware(['auth:api', 'active', 'password.current', 'throttle:120,1'])->group(function () {
    Route::get('/user', [AuthController::class, 'user'])->withoutMiddleware('password.current');
    Route::post('/logout', [AuthController::class, 'logout'])->withoutMiddleware('password.current');
    // Fase 6.32: la propia contraseña, con la actual (cualquier rol).
    Route::put('/me/password', [MyPasswordController::class, 'update'])
        ->middleware('throttle:my-password')
        ->withoutMiddleware('password.current');

    // Registro de clientes: reenviar el enlace de verificación, capturar los
    // datos fiscales por primera vez y reintentar el alta en Facturapi.
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:email-verification-notification');
    Route::post('/registration/fiscal-data', [CompleteRegistrationController::class, 'store'])->middleware('throttle:company-fiscal');
    Route::post('/registration/pac-setup/retry', [CompleteRegistrationController::class, 'retry'])->middleware('throttle:pac-setup-retry');

    // Clients
    Route::get('/clients', [ClientController::class, 'index']);
    Route::post('/clients', [ClientController::class, 'store']);
    Route::put('/clients/{id}', [ClientController::class, 'update']);
    Route::get('/clients/{id}', [ClientController::class, 'show']);
    Route::delete('/clients/{id}', [ClientController::class, 'destroy']);

    // Products
    Route::get('/products', [ProductController::class, 'index']);
    Route::post('/products', [ProductController::class, 'store']);
    Route::put('/products/{id}', [ProductController::class, 'update']);
    Route::get('/products/{id}', [ProductController::class, 'show']);
    Route::delete('/products/{id}', [ProductController::class, 'destroy']);

    // Users (company team management)
    Route::get('/users', [UserController::class, 'index']);
    Route::post('/users', [UserController::class, 'store']);
    Route::get('/users/{id}', [UserController::class, 'show']);
    Route::put('/users/{id}', [UserController::class, 'update']);
    Route::delete('/users/{id}', [UserController::class, 'destroy']);

    // Roles y permisos (catálogo en código, ver RoleService)
    Route::get('/roles', [RoleController::class, 'index']);
    Route::get('/roles/me', [RoleController::class, 'me']);

    // Paquetes de timbres y suscripción anual (Mercado Pago). Solo un Client
    // contrata (PackagePurchaseService); la activación llega por webhook.
    Route::get('/billing/packages', [BillingController::class, 'packages']);
    Route::post('/billing/checkout', [BillingController::class, 'checkout'])->middleware('throttle:billing-checkout');
    Route::get('/billing/me', [BillingController::class, 'me']);
    // Regreso de Mercado Pago: la página de éxito la consulta cada 3 s.
    Route::post('/billing/orders/{order}/confirm', [BillingController::class, 'confirm'])
        ->whereNumber('order')
        ->middleware('throttle:billing-confirm');
    // Sin external_reference al regresar: revisa las pendientes recientes.
    Route::post('/billing/orders/confirm-pending', [BillingController::class, 'confirmPending'])
        ->middleware('throttle:billing-confirm-pending');
    Route::patch('/billing/subscription/auto-renew', [BillingController::class, 'autoRenew']);
    // Pagos de Mercado Pago (tabla payment), solo lectura. Los REP siguen en /payments.
    Route::get('/billing/payment-methods', [BillingPaymentController::class, 'methods']);
    Route::get('/billing/payments', [BillingPaymentController::class, 'index']);
    Route::get('/billing/payments/{id}', [BillingPaymentController::class, 'show'])->whereNumber('id');
    // FAC-21: saldo de facturas de la empresa y su historial de timbres (tabla bills).
    Route::get('/billing/stamps', [BillController::class, 'stamps']);
    Route::get('/billing/bills', [BillController::class, 'index']);
    // Registro de clientes: "Activar prueba" (sólo client, una vez por empresa).
    Route::post('/billing/trial/activate', [BillController::class, 'activateTrial'])->middleware('throttle:billing-trial');

    // User security actions
    Route::patch('/users/{id}/password', [UserSecurityController::class, 'changePassword']);
    Route::post('/users/{id}/password/reset', [UserSecurityController::class, 'resetPassword']);
    Route::post('/users/{id}/sessions/revoke', [UserSecurityController::class, 'revokeSessions']);
    Route::patch('/users/{id}/must-change-password', [UserSecurityController::class, 'updateMustChangePassword']);

    // Employees
    Route::get('/employees', [EmployeController::class, 'index']);
    Route::post('/employees', [EmployeController::class, 'store']);
    Route::put('/employees/{id}', [EmployeController::class, 'update']);
    Route::get('/employees/{id}', [EmployeController::class, 'show']);
    Route::delete('/employees/{id}', [EmployeController::class, 'destroy']);

    // Fase 6.31: las rutas /legacy-invoices (tickets del sistema anterior) se
    // retiraron: la tabla legacy_invoices no tiene company_id ni Policy y
    // cualquier usuario de cualquier empresa leía y modificaba todos sus
    // registros. La tabla, el modelo, la migración y los datos se conservan.
    // LegacyInvoiceRoutesRemovedTest falla si reaparecen.

    // Sales (Fase 2 — motor comercial, sin Facturapi)
    Route::get('/sales', [SaleController::class, 'index']);
    Route::post('/sales', [SaleController::class, 'store']);
    Route::put('/sales/{id}', [SaleController::class, 'update']);
    Route::get('/sales/{id}', [SaleController::class, 'show']);
    Route::delete('/sales/{id}', [SaleController::class, 'destroy']);

    // Sale workflow (Fase 4 — transiciones de estado vía acciones dedicadas)
    Route::post('/sales/{id}/submit', [SaleController::class, 'submit']);
    Route::post('/sales/{id}/confirm', [SaleController::class, 'confirm']);
    Route::post('/sales/{id}/cancel', [SaleController::class, 'cancel']);

    // Billing readiness (Fase 4 — preparación fiscal, sin Facturapi)
    Route::get('/sales/{id}/billing-readiness', [SaleController::class, 'billingReadiness']);
    // Fase 6.25: venta → factura ready en una sola operación atómica e idempotente.
    Route::post('/sales/{id}/invoice', [SaleController::class, 'invoice']);

    // Fase 6.25: tasas de impuesto seleccionables en las líneas de venta.
    Route::get('/tax-rates', [TaxRateController::class, 'index']);

    // Fase 6.26: catálogos SAT locales para la captura (sin llamadas al PAC).
    Route::get('/sat/catalogs', [SatCatalogController::class, 'index']);
    Route::get('/sat/product-keys', [SatCatalogController::class, 'productKeys']);
    Route::get('/sat/unit-keys', [SatCatalogController::class, 'unitKeys']);

    // Sale items (anidados bajo una venta)
    Route::get('/sales/{sale}/items', [SaleItemController::class, 'index']);
    Route::post('/sales/{sale}/items', [SaleItemController::class, 'store']);
    Route::put('/sales/{sale}/items/{item}', [SaleItemController::class, 'update']);
    Route::delete('/sales/{sale}/items/{item}', [SaleItemController::class, 'destroy']);

    // Quotes (Fase 3 — cotizaciones, sin Facturapi)
    Route::get('/quotes', [QuoteController::class, 'index']);
    Route::post('/quotes', [QuoteController::class, 'store']);
    Route::put('/quotes/{id}', [QuoteController::class, 'update']);
    Route::get('/quotes/{id}', [QuoteController::class, 'show']);
    Route::delete('/quotes/{id}', [QuoteController::class, 'destroy']);
    Route::post('/quotes/{id}/convert', [QuoteController::class, 'convert']);

    // Quote workflow (Fase 4 — transiciones de estado vía acciones dedicadas)
    Route::post('/quotes/{id}/send', [QuoteController::class, 'send']);
    Route::post('/quotes/{id}/approve', [QuoteController::class, 'approve']);
    Route::post('/quotes/{id}/reject', [QuoteController::class, 'reject']);
    Route::post('/quotes/{id}/expire', [QuoteController::class, 'expire']);

    // Quote items (anidados bajo una cotización)
    Route::get('/quotes/{quote}/items', [QuoteItemController::class, 'index']);
    Route::post('/quotes/{quote}/items', [QuoteItemController::class, 'store']);
    Route::put('/quotes/{quote}/items/{item}', [QuoteItemController::class, 'update']);
    Route::delete('/quotes/{quote}/items/{item}', [QuoteItemController::class, 'destroy']);

    // Datos fiscales de la empresa (Fase 6.27b): siempre la del usuario autenticado
    Route::get('/company/fiscal', [CompanyFiscalController::class, 'show']);
    Route::put('/company/fiscal', [CompanyFiscalController::class, 'update'])->middleware('throttle:company-fiscal');
    Route::post('/company/csd', [CompanyCsdController::class, 'store'])->middleware('throttle:company-csd');
    // Fase 6.29: logotipo del PDF (Facturapi) y su copia privada.
    // Fase 6.30: envío automático de facturas por correo.
    Route::get('/company/email-settings', [CompanyEmailSettingsController::class, 'show']);
    Route::put('/company/email-settings', [CompanyEmailSettingsController::class, 'update'])->middleware('throttle:company-fiscal');
    Route::get('/company/logo', [CompanyLogoController::class, 'show']);
    Route::post('/company/logo', [CompanyLogoController::class, 'store'])->middleware('throttle:company-fiscal');

    // Fase 6.35: pagos recibidos de facturas PPD (Admin y Contador).
    Route::get('/payments/receivable-invoices', [PaymentController::class, 'receivableInvoices']);
    Route::get('/payments', [PaymentController::class, 'index']);
    Route::post('/payments', [PaymentController::class, 'store']);
    Route::get('/payments/{id}', [PaymentController::class, 'show'])->whereNumber('id');
    Route::put('/payments/{id}', [PaymentController::class, 'update'])->whereNumber('id');
    Route::delete('/payments/{id}', [PaymentController::class, 'destroy'])->whereNumber('id');
    Route::post('/payments/{id}/issue', [PaymentController::class, 'issue'])->whereNumber('id')->middleware('throttle:pac-actions');
    Route::post('/payments/{id}/cancel', [PaymentController::class, 'cancel'])->whereNumber('id')->middleware('throttle:pac-actions');
    Route::post('/payments/{id}/sync', [PaymentController::class, 'sync'])->whereNumber('id')->middleware('throttle:pac-actions');
    Route::get('/payments/{id}/cfdi/xml', [PaymentController::class, 'cfdiXml'])->whereNumber('id');
    Route::get('/payments/{id}/cfdi/pdf', [PaymentController::class, 'cfdiPdf'])->whereNumber('id');

    // Invoices (Fase 5 — dominio interno de facturas, sin Facturapi/CFDI)
    Route::get('/invoices', [InvoiceController::class, 'index']);
    Route::post('/invoices', [InvoiceController::class, 'store']);
    Route::put('/invoices/{id}', [InvoiceController::class, 'update']);
    Route::get('/invoices/{id}', [InvoiceController::class, 'show']);
    Route::get('/invoices/{invoice}/billing', InvoiceBillingController::class)
        ->whereNumber('invoice');
    Route::post('/invoices/{invoice}/operations/issue', [InvoiceBusinessActionController::class, 'issue'])
        ->whereNumber('invoice')->middleware('throttle:pac-actions');
    Route::post('/invoices/{invoice}/operations/cancel', [InvoiceBusinessActionController::class, 'cancel'])
        ->whereNumber('invoice')->middleware('throttle:pac-actions');
    // Fase 6.29: una factura issued sin CFDI regresa a ready.
    // Fase 6.30: envío del CFDI por correo (por factura y por usuario; tope diario por empresa en el servicio).
    Route::post('/invoices/{invoice}/operations/email', [InvoiceBusinessActionController::class, 'email'])
        ->whereNumber('invoice')->middleware('throttle:invoice-email');
    Route::post('/invoices/{invoice}/operations/revert-issue', [InvoiceBusinessActionController::class, 'revertIssue'])
        ->whereNumber('invoice')->middleware('throttle:pac-actions');
    Route::get('/invoices/{invoice}/cfdi/xml', [InvoiceArtifactController::class, 'cfdiXml'])
        ->whereNumber('invoice');
    Route::get('/invoices/{invoice}/cfdi/pdf', [InvoiceArtifactController::class, 'cfdiPdf'])
        ->whereNumber('invoice');
    Route::get('/invoices/{invoice}/cancellation-receipt/xml', [InvoiceArtifactController::class, 'cancellationReceiptXml'])
        ->whereNumber('invoice');
    Route::get('/invoices/{invoice}/cancellation-receipt/pdf', [InvoiceArtifactController::class, 'cancellationReceiptPdf'])
        ->whereNumber('invoice');
    Route::post('/invoices/{invoice}/pac/reconcile', [InvoicePacActionController::class, 'reconcile'])
        ->whereNumber('invoice')->middleware('throttle:pac-actions');
    Route::post('/invoices/{invoice}/pac/issue', [InvoicePacActionController::class, 'issue'])
        ->whereNumber('invoice')->middleware('throttle:pac-actions');
    Route::post('/invoices/{invoice}/pac/artifacts', [InvoicePacActionController::class, 'artifacts'])
        ->whereNumber('invoice')->middleware('throttle:pac-actions');
    Route::post('/invoices/{invoice}/pac/cancel', [InvoicePacActionController::class, 'cancel'])
        ->whereNumber('invoice')->middleware('throttle:pac-actions');
    Route::post('/invoices/{invoice}/pac/cancellation-receipt', [InvoicePacActionController::class, 'cancellationReceipt'])
        ->whereNumber('invoice')->middleware('throttle:pac-actions');
    Route::delete('/invoices/{id}', [InvoiceController::class, 'destroy']);

    // Invoice workflow legacy: transiciones ERP locales, NO contactan al PAC.
    // Se conservan por compatibilidad; consumidores nuevos deben usar /operations/*.
    Route::post('/invoices/{id}/ready', [InvoiceController::class, 'ready']);
    Route::post('/invoices/{id}/issue', [InvoiceController::class, 'issue']);
    Route::post('/invoices/{id}/cancel', [InvoiceController::class, 'cancel']);

    // Invoice items (solo lectura, anidados bajo una factura)
    Route::get('/invoices/{invoice}/items', [InvoiceItemController::class, 'index']);
    Route::get('/invoices/{invoice}/items/{item}', [InvoiceItemController::class, 'show']);

    // Biblioteca y tips: contenido global de FacturaPro. Lectura para
    // cualquier usuario activo; lo de paga sólo con plan comprado vigente.
    Route::prefix('library')->group(function () {
        Route::get('/', [LibraryController::class, 'index']);
        Route::get('/categories', [LibraryController::class, 'categories']);
        Route::get('/types', [LibraryController::class, 'types']);
        Route::get('/tips', [LibraryController::class, 'tips']);
        Route::get('/tips/daily', [LibraryController::class, 'dailyTip']);
        Route::get('/{id}', [LibraryController::class, 'show'])->whereNumber('id');
    });

    // Biblioteca: escritura sólo del operador de la plataforma
    // (users.is_platform_admin, `php artisan platform:admin`). El admin de
    // una empresa recibe 403 (Gate manage-library en cada Form Request y
    // en los destroy: así corre después de active y password.current).
    Route::prefix('platform/library')->group(function () {
        Route::get('/', [PlatformLibraryController::class, 'index']);
        Route::post('/', [PlatformLibraryController::class, 'store']);
        Route::put('/{id}', [PlatformLibraryController::class, 'update'])->whereNumber('id');
        Route::delete('/{id}', [PlatformLibraryController::class, 'destroy'])->whereNumber('id');

        Route::post('/categories', [PlatformLibraryCategoryController::class, 'store']);
        Route::put('/categories/{id}', [PlatformLibraryCategoryController::class, 'update'])->whereNumber('id');
        Route::delete('/categories/{id}', [PlatformLibraryCategoryController::class, 'destroy'])->whereNumber('id');

        Route::get('/tips', [PlatformTipController::class, 'index']);
        Route::post('/tips', [PlatformTipController::class, 'store']);
        Route::put('/tips/{id}', [PlatformTipController::class, 'update'])->whereNumber('id');
        Route::delete('/tips/{id}', [PlatformTipController::class, 'destroy'])->whereNumber('id');
    });
});
