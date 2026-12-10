<?php

namespace App\Http\Resources;

use App\Support\Registration\PacSetupState;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CompanyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nombre' => $this->trade_name,
            'rfc' => $this->rfc,
            'plan' => $this->plan,
            'integration_status' => $this->integration_status,
            // Registro de clientes: la guardia del frontend manda a
            // /registro/completar mientras falten los datos fiscales.
            'fiscal_data_complete' => $this->resource->hasFiscalIdentity(),
            // Registro de clientes: alta de la organización en Facturapi
            // (null = la configura el operador).
            'pac_setup' => PacSetupState::toArray($this->resource),
        ];
    }
}
