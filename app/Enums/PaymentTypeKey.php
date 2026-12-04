<?php

namespace App\Enums;

/**
 * Tipos de pago soportados. El valor coincide con payment_type.name y con el
 * campo payment_type_id que Mercado Pago devuelve en /v1/payments.
 */
enum PaymentTypeKey: string
{
    case CreditCard = 'credit_card';
    case DebitCard = 'debit_card';
    case Cash = 'ticket';             // OXXO / tiendas
    case BankTransfer = 'bank_transfer'; // SPEI
    case AccountMoney = 'account_money'; // saldo Mercado Pago

    public function label(): string
    {
        return match ($this) {
            self::CreditCard => 'Tarjeta de crédito',
            self::DebitCard => 'Tarjeta de débito',
            self::Cash => 'Efectivo (OXXO / tiendas)',
            self::BankTransfer => 'Transferencia SPEI',
            self::AccountMoney => 'Saldo Mercado Pago',
        };
    }

    /**
     * Todos los payment_type_id que puede devolver Mercado Pago (referencia de
     * GET /v1/payments y tabla de medios de pago de México). Los que no tengan
     * fábrica registrada se excluyen del checkout.
     *
     * @return list<string>
     */
    public static function mercadoPagoTypes(): array
    {
        return [
            'credit_card', 'debit_card', 'prepaid_card', 'ticket', 'atm', 'bank_transfer',
            'account_money', 'digital_currency', 'digital_wallet', 'crypto_transfer',
        ];
    }
}
