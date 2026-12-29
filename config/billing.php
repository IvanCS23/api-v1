<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Modo del PAC (Fase 6.19)
    |--------------------------------------------------------------------------
    |
    | Fase 6.31: es el TECHO del sistema, no el modo de cada empresa (ese
    | vive en facturapi_organizations.pac_environment). Sólo lo lee
    | App\Support\Billing\PacEnvironment.
    |
    | - test: toda empresa opera en Test; una empresa en Live se rechaza
    |   (pac_live_not_enabled) sin usar su llave Test. Es el paro de
    |   emergencia.
    | - live: cada empresa opera en el ambiente de su organización.
    | - vacío o desconocido: nada opera (pac_mode_unsupported).
    |
    | La llave debe corresponder al ambiente (sk_test_ / sk_live_) o no se
    | envía ninguna petición.
    |
    | live_allowed_app_envs: APP_ENV en los que se permite Live. Sin
    | variable de entorno y sin excepción para `testing`: las pruebas lo
    | fijan de forma explícita con HTTP simulado.
    |
    */

    'pac_mode' => env('BILLING_PAC_MODE', 'test'),

    'live_allowed_app_envs' => ['production'],

    /*
    |--------------------------------------------------------------------------
    | Reserva de cancelación (Fase 6.19)
    |--------------------------------------------------------------------------
    |
    | Minutos tras los cuales una solicitud `in_flight` se considera
    | abandonada (proceso caído a mitad del DELETE). Sólo entonces la
    | reconciliación puede liberarla si el PAC no registra la solicitud.
    | Holgado frente a `services.facturapi.timeout` (15 s).
    |
    */

    'cancel_in_flight_minutes' => (int) env('BILLING_CANCEL_IN_FLIGHT_MINUTES', 5),

    /*
    |--------------------------------------------------------------------------
    | Fechas de Facturapi (Fase 6.20)
    |--------------------------------------------------------------------------
    |
    | - stamp_timezone: zona en la que se interpreta `stamp.date` (fecha de
    |   timbrado). Facturapi la publica SIN offset y en hora del centro de
    |   México (FechaTimbrado, Anexo 20), a diferencia de `created_at`, que
    |   llega en UTC con `Z`. El resultado siempre se guarda en UTC. Si el
    |   valor llegara con offset explícito, ese offset manda.
    |
    |   Debe ser un identificador IANA válido (p. ej. America/Mexico_City);
    |   uno inválido bloquea toda petición al PAC con
    |   PAC_CONFIGURATION_INVALID antes de contactarlo.
    |
    */

    'facturapi' => [
        'stamp_timezone' => env('BILLING_FACTURAPI_STAMP_TIMEZONE', 'America/Mexico_City'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Folio del CFDI (Fase 6.28)
    |--------------------------------------------------------------------------
    |
    | - cfdi_folio_check: antes de crear o actualizar un borrador se consulta
    |   en Facturapi si la organización ya usa la serie y el folio en otro
    |   comprobante (Facturapi no documenta que rechace duplicados). Una
    |   lectura extra por emisión. Debe quedar encendido; las pruebas lo
    |   apagan (phpunit.xml) y lo activan explícitamente.
    |
    */

    'cfdi_folio_check' => (bool) env('BILLING_CFDI_FOLIO_CHECK', true),

    /*
    |--------------------------------------------------------------------------
    | Expediente fiscal: XML/PDF (Fase 6.21)
    |--------------------------------------------------------------------------
    |
    | - auto_download: tras un timbrado exitoso (evento InvoiceIssued) se
    |   encola DownloadInvoiceArtifactsJob. Requiere un worker activo
    |   (`composer dev` o `php artisan queue:work` en desarrollo;
    |   supervisor en producción); sin worker los jobs esperan en la
    |   tabla `jobs`. Un fallo de la descarga nunca altera la emisión.
    |   Las pruebas lo apagan (phpunit.xml) y lo activan explícitamente.
    | - pending_minutes: antigüedad tras la cual una descarga `pending`
    |   (proceso caído a mitad del HTTP) puede retomarse. Holgado frente a
    |   dos descargas con `services.facturapi.timeout` (15 s).
    |
    */

    'artifacts' => [
        'auto_download' => (bool) env('BILLING_ARTIFACTS_AUTO_DOWNLOAD', true),
        'pending_minutes' => (int) env('BILLING_ARTIFACTS_PENDING_MINUTES', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Acuse de cancelación (Fase 6.22)
    |--------------------------------------------------------------------------
    |
    | - pending_minutes: antigüedad tras la cual una descarga del acuse en
    |   `pending` (proceso caído a mitad del HTTP) puede retomarse. Mismo
    |   criterio que artifacts.pending_minutes.
    | - live_identity_mismatch_limit: bloqueos de identidad del acuse
    |   (eventos cancellation_receipt_identity_mismatch) tras los cuales el
    |   panel deja de ofrecer "Obtener acuse" en modo live y queda la
    |   revisión manual. En modo test el límite es 1: Facturapi TEST siempre
    |   entrega un acuse ajeno (EstatusUUID 205).
    |
    */

    'cancellation_receipt' => [
        'pending_minutes' => (int) env('BILLING_CANCELLATION_RECEIPT_PENDING_MINUTES', 10),
        'live_identity_mismatch_limit' => (int) env('BILLING_CANCELLATION_RECEIPT_LIVE_IDENTITY_MISMATCH_LIMIT', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | Salud del ciclo de facturación (Fase 6.18)
    |--------------------------------------------------------------------------
    |
    | Umbrales del diagnóstico read-only `billing:health`. No condicionan
    | ninguna operación fiscal; sólo separan estados transitorios de los
    | que requieren intervención.
    |
    | - issue_pending_minutes: Facturapi puede responder 202 y reintentar
    |   recuperar el CFDI hasta 5 veces cada 10 minutos.
    | - cancellation_receiver_business_days (3) + cancellation_margin_hours
    |   (24) — Fase 6.31, antes 96 h fijas (72 h + 24 h):
    |   * 72 h: plazo del receptor para aceptar o rechazar una cancelación
    |     que requiere su aceptación. Mientras corre, Facturapi responde
    |     status=valid + cancellation_status=pending (regla de Facturapi
    |     verificada por el equipo en docs.facturapi.io/api).
    |   * 24 h: margen operativo PROPIO, no normativo. El ERP sólo conoce
    |     el desenlace al reconciliar (no hay webhooks), así que se tolera
    |     un día de desfase antes de escalar a recoverable. Ajustable.
    | - draft_date_*_hours: un CFDI no puede llevar fecha anterior a 72 h.
    |
    */

    'health' => [
        'issue_pending_minutes' => (int) env('BILLING_HEALTH_ISSUE_PENDING_MINUTES', 60),
        'cancellation_receiver_business_days' => (int) env('BILLING_HEALTH_CANCELLATION_RECEIVER_BUSINESS_DAYS', 3),
        'cancellation_margin_hours' => (int) env('BILLING_HEALTH_CANCELLATION_MARGIN_HOURS', 24),
        'draft_date_warning_hours' => (int) env('BILLING_HEALTH_DRAFT_DATE_WARNING_HOURS', 48),
        'draft_date_limit_hours' => (int) env('BILLING_HEALTH_DRAFT_DATE_LIMIT_HOURS', 72),
        'chunk_size' => (int) env('BILLING_HEALTH_CHUNK_SIZE', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Envío del CFDI por correo (Fase 6.30)
    |--------------------------------------------------------------------------
    |
    | - company_daily_limit: envíos (confirmados e inciertos) por empresa en
    |   24 horas, manuales y automáticos juntos. Contado en la BD, no en el
    |   caché. Además, la ruta tiene el limitador `invoice-email` (por
    |   factura y por usuario).
    |
    */

    'email' => [
        'company_daily_limit' => (int) env('BILLING_EMAIL_COMPANY_DAILY_LIMIT', 100),
    ],

    /*
    |--------------------------------------------------------------------------
    | Registro de clientes
    |--------------------------------------------------------------------------
    |
    | - trial_days: vigencia del paquete de prueba (3 facturas en Test),
    |   contando el día en que el cliente la activa.
    | - self_registration_daily_org_limit: organizaciones de Facturapi que el
    |   alta automática crea por día en total (todas las empresas). Al llegar
    |   al tope, el job espera al día siguiente y lo registra en el log.
    |
    */

    'trial_days' => (int) env('BILLING_TRIAL_DAYS', 30),

    'self_registration_daily_org_limit' => (int) env('BILLING_SELF_REGISTRATION_DAILY_ORG_LIMIT', 20),

    /*
    |--------------------------------------------------------------------------
    | Alta en Facturapi simulada (sólo desarrollo local)
    |--------------------------------------------------------------------------
    |
    | Sin User Key no se puede dar de alta la organización de una empresa.
    | Con true, el alta automática crea una organización "sim_<uuid>" con
    | una llave Test de relleno y deja la empresa en ready, sin llamar a
    | Facturapi. Toda operación que llamaría a Facturapi con ella se rechaza
    | (409 PAC_SIMULATED_ORGANIZATION). Sólo con APP_ENV local o testing:
    | con cualquier otro la app no arranca (BillingServiceProvider).
    | billing:unsimulate-organizations las quita.
    |
    */

    'simulate_pac_setup' => (bool) env('BILLING_SIMULATE_PAC_SETUP', false),

];
