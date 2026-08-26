<?php
/**
 * El webhook.
 *
 * Es la unica autoridad sobre si una orden esta pagada. Todo lo demas -volver del checkout, la
 * consulta periodica- son respaldos.
 *
 * Cuatro cosas que este API obliga a hacer bien:
 *
 *  1. La firma se calcula sobre el CUERPO CRUDO. WordPress no lo consume por su cuenta, pero hay
 *     que pedirlo con file_get_contents('php://input'): el body que arma la REST API ya paso por
 *     json_decode y volver a serializarlo cambia el orden de las claves y el espaciado. La firma
 *     no coincidiria jamas.
 *  2. La comparacion es en tiempo constante. hash_equals, nunca ===.
 *  3. Las entregas se repiten. ROKI manda el id del evento tambien en un encabezado, asi que se
 *     puede descartar un duplicado sin siquiera mirar el cuerpo.
 *  4. El orden de llegada no esta garantizado. Un payment.expired atrasado no puede pisar una
 *     orden que ya se pago: por eso cada transicion comprueba el estado actual antes de escribir.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Roki_Webhook
{
    public static function init(): void
    {
        add_action('rest_api_init', [self::class, 'registrar']);
    }

    public static function registrar(): void
    {
        register_rest_route('roki/v1', '/webhook', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'recibir'],
            'permission_callback' => '__return_true',   // la autoriza la firma, no una cookie
        ]);
    }

    private static function gateway(): ?Roki_Gateway
    {
        $todas = WC()->payment_gateways() ? WC()->payment_gateways->payment_gateways() : [];
        foreach ($todas as $g) {
            if ($g instanceof Roki_Gateway) {
                return $g;
            }
        }
        return null;
    }

    public static function recibir(WP_REST_Request $peticion): WP_REST_Response
    {
        $crudo = file_get_contents('php://input');
        if ($crudo === false || $crudo === '') {
            return new WP_REST_Response(['error' => 'cuerpo vacio'], 400);
        }

        $gateway = self::gateway();
        $secreto = $gateway ? (string) $gateway->get_option('webhook_secret') : '';
        if ($secreto === '') {
            Roki_Logger::log('webhook rechazado: no hay secreto configurado');
            return new WP_REST_Response(['error' => 'sin configurar'], 500);
        }

        $firma = (string) $peticion->get_header('roki-signature');
        if (!RokiConnect::verifyWebhook($crudo, $firma, $secreto)) {
            Roki_Logger::log('webhook rechazado: firma invalida');
            return new WP_REST_Response(['error' => 'firma invalida'], 400);
        }

        /* Deduplicacion antes de parsear: el id del evento viene en el encabezado. */
        $evento_id = (string) $peticion->get_header('roki-webhook-event-id');
        if ($evento_id !== '') {
            $visto = 'roki_evt_' . md5($evento_id);
            if (get_transient($visto)) {
                return new WP_REST_Response(['received' => true, 'duplicate' => true], 200);
            }
            set_transient($visto, 1, DAY_IN_SECONDS * 3);
        }

        $evento = json_decode($crudo, true);
        if (!is_array($evento)) {
            return new WP_REST_Response(['error' => 'json invalido'], 400);
        }

        $tipo = (string) ($evento['type'] ?? $peticion->get_header('roki-webhook-event-type') ?? '');
        $pago = is_array($evento['data'] ?? null) ? $evento['data'] : [];

        $orden = self::buscar_orden($pago);
        if (!$orden) {
            Roki_Logger::log('webhook sin orden asociada', [
                'tipo' => $tipo, 'referencia' => $pago['external_reference'] ?? null,
            ]);
            /* 200 igual: si respondieramos error, ROKI reintentaria para siempre un evento que no
               nos corresponde -por ejemplo, de otra tienda con el mismo comercio. */
            return new WP_REST_Response(['received' => true, 'matched' => false], 200);
        }

        self::aplicar($orden, $tipo, $pago);

        return new WP_REST_Response(['received' => true], 200);
    }

    /** @param array<string,mixed> $pago */
    private static function buscar_orden(array $pago): ?WC_Order
    {
        /*
         * DE QUE SITIO ES ESTE PAGO.
         *
         * Un id de orden solo no alcanza. Dos WooCommerce sobre la misma cuenta de ROKI -una copia
         * de prueba, dos tiendas, o una migracion con la tienda vieja todavia conectada- reciben
         * cada uno las entregas del otro: van firmadas con el mismo secreto y la firma es valida.
         * Sin comprobar de quien es el pago, la orden 1042 de alla marcaba pagada la 1042 de aca.
         *
         * La comprobacion buena es `order_key`: es un token al azar por orden, no depende del
         * dominio y sobrevive a una mudanza del sitio. El prefijo de la referencia y `site` van
         * detras, para los pagos que no lo traigan.
         */
        $meta = $pago['metadata'] ?? null;
        if (is_array($meta) && !empty($meta['order_id'])) {
            $orden = wc_get_order((int) $meta['order_id']);
            if ($orden && self::es_de_esta_tienda($orden, $meta)) {
                return $orden;
            }
            if ($orden) {
                Roki_Logger::log('webhook de otra tienda', ['order' => (int) $meta['order_id']]);
                return null;
            }
        }

        /* Por referencia externa. Ojo: en ROKI no es unica, por eso le pusimos un prefijo propio. */
        $ref = (string) ($pago['external_reference'] ?? '');
        if ($ref !== '' && preg_match('/^wc-([a-f0-9]{6})-(\d+)$/', $ref, $m)) {
            if (!hash_equals(substr(md5(home_url()), 0, 6), $m[1])) {
                Roki_Logger::log('webhook de otro sitio', ['referencia' => $ref]);
                return null;
            }
            $orden = wc_get_order((int) $m[2]);
            if ($orden) {
                return $orden;
            }
        }
        return null;
    }

    /**
     * Que el pago sea de ESTA tienda y de ESA orden.
     *
     * @param array<string,mixed> $meta
     */
    private static function es_de_esta_tienda(WC_Order $orden, array $meta): bool
    {
        if (!empty($meta['order_key'])) {
            return hash_equals((string) $orden->get_order_key(), (string) $meta['order_key']);
        }
        if (!empty($meta['site'])) {
            return (string) $meta['site'] === home_url();
        }
        /* Sin ninguna de las dos no se puede saber de quien es. Se deja pasar por compatibilidad
           con pagos creados por versiones anteriores, que es de donde puede venir un pago sin
           metadata; los que crea esta version siempre traen las dos. */
        return true;
    }

    /** @param array<string,mixed> $pago */
    private static function aplicar(WC_Order $orden, string $tipo, array $pago): void
    {
        Roki_Logger::log('webhook aplicado', ['order' => $orden->get_id(), 'tipo' => $tipo]);

        switch ($tipo) {
            case 'payment.approved':
                self::marcar_pagada($orden, $pago, 'webhook');
                break;

            case 'payment.failed':
                /* Solo si todavia no se pago: un fallido que llega tarde no puede tumbar un cobro. */
                if (!$orden->is_paid()) {
                    $orden->update_status('failed', __('ROKI informo que el pago fallo.', 'roki-connect-for-woocommerce'));
                }
                break;

            case 'payment.expired':
                /* Llega con varios minutos de atraso, asi que llegar despues del pago es normal. */
                if (!$orden->is_paid()) {
                    $orden->update_status('cancelled', __('El enlace de pago de ROKI vencio.', 'roki-connect-for-woocommerce'));
                }
                break;

            case 'payment.voided':
                $orden->add_order_note(__('La transaccion fue anulada en ROKI.', 'roki-connect-for-woocommerce'));
                if ($orden->is_paid()) {
                    $orden->update_status('refunded', __('Anulada en ROKI.', 'roki-connect-for-woocommerce'));
                }
                break;

            case 'payment.refunded':
            case 'payment.partially_refunded':
                /*
                 * Cuidado: un void tambien deja refund_status en "full". El estado manda, no ese
                 * campo, o una anulacion se registraria como reembolso.
                 */
                $monto = (float) ($pago['refunded_amount'] ?? 0);
                $orden->add_order_note(sprintf(
                    /* translators: %s: monto reembolsado */
                    __('ROKI informo un reembolso de %s.', 'roki-connect-for-woocommerce'),
                    wc_price($monto)
                ));
                if ($tipo === 'payment.refunded' && $orden->is_paid()) {
                    $orden->update_status('refunded');
                }
                break;

            default:
                $orden->add_order_note(sprintf(
                    /* translators: %s: tipo de evento */
                    __('Evento de ROKI sin manejo especifico: %s', 'roki-connect-for-woocommerce'),
                    $tipo
                ));
        }
        $orden->save();
    }

    /**
     * Marca la orden pagada. Idempotente a proposito: la puede llamar el webhook, la pagina de
     * retorno y la conciliacion, y las tres pueden ocurrir para el mismo pago.
     *
     * @param array<string,mixed> $pago
     */
    public static function marcar_pagada(WC_Order $orden, array $pago, string $origen): void
    {
        if ($orden->is_paid()) {
            return;
        }

        $uuid = (string) ($pago['transaction_id'] ?? '');
        if ($uuid !== '') {
            /* Se guarda apenas existe: es el unico identificador que sirve para anular o reembolsar. */
            $orden->update_meta_data('_roki_transaction_id', $uuid);
            $orden->set_transaction_id($uuid);
        }

        $cobrado = (float) ($pago['total'] ?? 0);
        if ($cobrado > 0 && abs($cobrado - (float) $orden->get_total()) > 0.01) {
            /* Pasa cuando la comision la paga el cliente: el total cobrado supera al de la orden. */
            $orden->add_order_note(sprintf(
                /* translators: 1: total cobrado por ROKI, 2: total de la orden */
                __('ROKI cobro %1$s por una orden de %2$s. La diferencia es la comision trasladada al cliente.', 'roki-connect-for-woocommerce'),
                wc_price($cobrado),
                wc_price((float) $orden->get_total())
            ));
        }

        $orden->payment_complete($uuid !== '' ? $uuid : (string) ($pago['id'] ?? ''));
        $orden->add_order_note(sprintf(
            /* translators: %s: de donde vino la confirmacion */
            __('Pago confirmado por ROKI (%s).', 'roki-connect-for-woocommerce'),
            $origen
        ));
        $orden->save();

        Roki_Logger::log('orden pagada', ['order' => $orden->get_id(), 'origen' => $origen]);
    }
}
