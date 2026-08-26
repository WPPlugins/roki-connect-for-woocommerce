<?php
/**
 * El registro.
 *
 * Nunca escribe llaves, datos de tarjeta ni cuerpos de webhook completos. Un registro de pagos es
 * el lugar donde una credencial termina filtrada sin que nadie lo haya decidido: alguien exporta
 * el log para depurar y lo pega en un ticket.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Roki_Logger
{
    private static ?WC_Logger_Interface $logger = null;

    /** @param array<string,mixed> $contexto */
    public static function log(string $mensaje, array $contexto = []): void
    {
        $gateway = null;
        foreach (WC()->payment_gateways ? WC()->payment_gateways->payment_gateways() : [] as $g) {
            if ($g instanceof Roki_Gateway) {
                $gateway = $g;
            }
        }
        if (!$gateway || 'yes' !== $gateway->get_option('debug')) {
            return;
        }

        self::$logger ??= wc_get_logger();

        $limpio = [];
        foreach ($contexto as $k => $v) {
            $valor = is_scalar($v) ? (string) $v : wp_json_encode($v);
            /* Por si acaso: aunque no deberia llegar nunca una llave hasta aca. */
            $valor = preg_replace('/\b(sk|pk|whsec)_[A-Za-z0-9]{8,}/', '$1_***', (string) $valor);
            $limpio[] = $k . '=' . substr((string) $valor, 0, 200);
        }

        self::$logger->info(
            $mensaje . ($limpio ? '  ' . implode(' ', $limpio) : ''),
            ['source' => 'roki-connect']
        );
    }
}
