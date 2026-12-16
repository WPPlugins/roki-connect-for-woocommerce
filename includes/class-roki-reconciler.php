<?php
/**
 * La conciliacion.
 *
 * Existe porque un webhook se puede perder: una caida de cinco minutos del sitio, un firewall, un
 * despliegue a destiempo. Sin esto, un cliente paga y su orden queda pendiente para siempre, y
 * nadie se entera hasta que reclama.
 *
 * Cada cinco minutos revisa las ordenes pendientes que tienen un pago de ROKI y pregunta por su
 * estado. Es el mismo camino que recomienda la guia en la seccion de conciliacion.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Roki_Reconciler
{
    /** Cuantas ordenes se revisan por corrida: suficiente para una tienda chica, sin castigar el cron. */
    private const LOTE = 25;

    /**
     * El pago de una orden, aunque no tengamos su id numerico.
     *
     * En el modo alojado guardamos `_roki_payment_id` porque `POST /payments` lo devuelve. En el
     * modo embebido NO: el `/confirm` devuelve el UUID de la transaccion y nunca el id numerico.
     * Por eso las ordenes embebidas quedaban fuera de las dos redes de seguridad -esta conciliacion
     * y la consulta al volver del checkout-, que arrancaban las dos pidiendo ese meta.
     *
     * Los dos casos donde mas duele son justo los que el modo embebido produce: un timeout de red
     * al confirmar (donde ROKI pudo haber cobrado) y un 3-D Secure que quedo a medias. Un cliente
     * con la plata debitada y la orden en pendiente para siempre, si ademas se pierde el webhook.
     *
     * Se resuelve por NUESTRA referencia, que lleva el prefijo del sitio y el id de la orden. El
     * listado ya trae el `status`, asi que no hace falta una segunda consulta; y si trae el id
     * numerico se guarda, para que la proxima vez sea una sola llamada barata.
     *
     * @return array<string,mixed>|null
     */
    public static function pago_de_orden(RokiConnect $cliente, WC_Order $orden): ?array
    {
        $id = (string) $orden->get_meta('_roki_payment_id');
        if ($id !== '') {
            return $cliente->getPayment($id);
        }

        $referencia = (string) $orden->get_meta('_roki_external_reference');
        if ($referencia === '') {
            return null;
        }

        $listado = $cliente->listPayments(['external_reference' => $referencia]);
        $filas = $listado['data'] ?? $listado;
        if (!is_array($filas)) {
            return null;
        }

        foreach ($filas as $fila) {
            /* Comparacion EXACTA. `external_reference` no es unico en ROKI y el filtro del API
               podria ser laxo: una coincidencia parcial acreditaria la orden de otro. */
            if (is_array($fila) && (string) ($fila['external_reference'] ?? '') === $referencia) {
                if (!empty($fila['id'])) {
                    $orden->update_meta_data('_roki_payment_id', (string) $fila['id']);
                    $orden->save();
                }
                return $fila;
            }
        }

        return null;
    }

    public static function init(): void
    {
        add_action('roki_connect_reconcile', [self::class, 'correr']);
    }

    public static function correr(): void
    {
        $gateway = null;
        foreach (WC()->payment_gateways->payment_gateways() as $g) {
            if ($g instanceof Roki_Gateway) {
                $gateway = $g;
            }
        }
        if (!$gateway || $gateway->secret_key() === '') {
            return;
        }

        $ordenes = wc_get_orders([
            'limit'          => self::LOTE,
            'status'         => ['pending', 'on-hold'],
            'payment_method' => 'roki_connect',
            'date_created'   => '>' . (time() - 7 * DAY_IN_SECONDS),
            'orderby'        => 'date',
            'order'          => 'ASC',
        ]);

        if (!$ordenes) {
            return;
        }

        $cliente = $gateway->client();
        $revisadas = 0;
        $resueltas = 0;

        foreach ($ordenes as $orden) {
            /* Sin id numerico y sin referencia no hay nada que preguntar: no es una orden nuestra. */
            if ((string) $orden->get_meta('_roki_payment_id') === ''
                && (string) $orden->get_meta('_roki_external_reference') === '') {
                continue;
            }
            $revisadas++;

            try {
                $pago = self::pago_de_orden($cliente, $orden);
                if ($pago === null) {
                    continue;
                }
                $estado = (string) ($pago['status'] ?? '');

                if ($estado === 'paid') {
                    Roki_Webhook::marcar_pagada($orden, $pago, __('reconciliation', 'roki-connect-for-woocommerce'));
                    $resueltas++;
                } elseif (in_array($estado, ['expired', 'cancelled'], true)) {
                    $orden->update_status('cancelled', __('ROKI reports the payment as expired.', 'roki-connect-for-woocommerce'));
                    $resueltas++;
                } elseif (in_array($estado, ['refunded', 'partially_refunded'], true)) {
                    // Si se perdió el aviso de cobro, la orden aún no tiene UUID. La consulta
                    // autenticada acaba de confirmar una transacción cobrada y luego revertida.
                    $uuid = (string) ($pago['transaction_id'] ?? '');
                    $guardado = (string) $orden->get_meta('_roki_transaction_id');
                    if ($uuid !== '' && ($guardado === '' || $guardado === $uuid)) {
                        Roki_Webhook::marcar_pagada($orden, $pago, __('reconciliation', 'roki-connect-for-woocommerce'));
                        Roki_Refunds::consultar($orden);
                    }
                } elseif ($estado === 'voided') {
                    $orden->update_status('refunded', __('ROKI reports the transaction as reversed.', 'roki-connect-for-woocommerce'));
                    $resueltas++;
                }
            } catch (RokiException $e) {
                Roki_Logger::log('reconciliation: status check failed', [
                    'order' => $orden->get_id(), 'error' => $e->getMessage(),
                ]);
            }
        }

        if ($revisadas) {
            Roki_Logger::log('reconciliation', ['revisadas' => $revisadas, 'resueltas' => $resueltas]);
        }
    }
}
