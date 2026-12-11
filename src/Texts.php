<?php

declare(strict_types=1);

namespace VexPay\OpenCart;

/**
 * Order history lines and buyer messages. Spanish with tú; never a bank or processor name,
 * never a promise about when money arrives.
 */
final class Texts
{
    /** VEX Pay's method codes in the words the checkout shows; anything else is "otro método". */
    private const METHODS = [
        'C2P' => 'Débito Inmediato',
        'DEBITO_INMEDIATO' => 'Débito Inmediato',
        'PAGO_MOVIL' => 'Pago Móvil',
        'VPOS' => 'tarjeta',
        'USDT' => 'USDT',
        'USDC' => 'USDC',
        'COP' => 'pesos colombianos',
    ];

    public static function method(?string $code): string
    {
        return self::METHODS[strtoupper((string) $code)] ?? 'otro método';
    }

    public static function pending(): string
    {
        return 'VEX Pay: esperando el pago del comprador en el checkout de VEX Pay.';
    }

    public static function paid(?string $paymentId, ?string $method): string
    {
        return sprintf('VEX Pay: pago confirmado. ID de pago: %s. Método: %s.', $paymentId !== null && $paymentId !== '' ? $paymentId : 'sin ID', self::method($method));
    }

    public static function failed(): string
    {
        return 'VEX Pay: el pago no se completó y el checkout se cerró. El pedido quedó cancelado.';
    }

    public static function underpaid(?string $paymentId): string
    {
        return sprintf('VEX Pay: el pago llegó incompleto (ID de pago: %s). Revísalo en tu portal de VEX Pay antes de enviar el pedido.', $paymentId ?? 'sin ID');
    }

    public static function paidAfterCancel(?string $paymentId): string
    {
        return sprintf('VEX Pay: llegó un pago (ID de pago: %s) para un pedido que ya estaba cancelado. Revísalo en tu portal de VEX Pay.', $paymentId ?? 'sin ID');
    }

    public static function reversed(): string
    {
        return 'VEX Pay: el pago fue revertido.';
    }

    public static function refundNote(): string
    {
        return 'VEX Pay: esta extensión no devuelve pagos. Si le debes dinero al comprador, devuélvelo por tu cuenta y regístralo en tu portal de VEX Pay; este cambio de estado no envía nada a VEX Pay.';
    }

    public static function unavailable(): string
    {
        return 'VEX Pay no está disponible para este pedido. Elige otro método de pago.';
    }

    public static function alreadyPaid(): string
    {
        return 'Este pedido ya está pagado.';
    }

    public static function checkoutError(): string
    {
        return 'No pudimos abrir el checkout de VEX Pay. Intenta de nuevo en unos minutos.';
    }

    public static function referenceTooLong(): string
    {
        return 'No pudimos crear la referencia de pago de este pedido. Escríbenos a la tienda.';
    }
}
