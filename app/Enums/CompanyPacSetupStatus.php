<?php

namespace App\Enums;

/**
 * Registro de clientes: estado del alta automática de la organización de
 * Facturapi de una empresa registrada por su dueño. NULL en la empresa =
 * la configura el operador (las de antes de esta fase).
 */
enum CompanyPacSetupStatus: string
{
    /** Esperando datos fiscales, correo verificado o el tope diario. */
    case Pending = 'pending';

    /** El job está creando la organización. */
    case Creating = 'creating';

    /** Organización creada, con llave Test y PUT /legal aplicado. */
    case Ready = 'ready';

    /** Falló; pac_setup_error trae el código seguro. Se puede reintentar. */
    case Failed = 'failed';
}
