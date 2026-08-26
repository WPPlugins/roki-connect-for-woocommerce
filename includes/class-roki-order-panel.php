<?php
/**
 * Los identificadores de ROKI, a la vista en la pantalla de la orden.
 *
 * El plugin ya los guardaba - `_roki_transaction_id`, `_roki_payment_id`, la referencia y el
 * entorno - pero como meta con guion bajo delante, y WooCommerce esconde esas. O sea que estaban
 * ahi y el comercio no podia verlas por ningun lado.
 *
 * Eso no es un detalle de presentacion. El dia que un cliente reclama un cobro, o hay que buscar
 * una transaccion en el portal de ROKI, o abrir una disputa, ESE identificador es lo que se pide.
 * Sin el, el comercio tiene que adivinar cual de sus transacciones corresponde a la orden.
 *
 * Se descubrio escribiendo las capturas de pantalla para wordpress.org: el readme prometia una
 * captura de "una orden pagada, mostrando su identificador de transaccion de ROKI" y esa pantalla
 * no existia. La promesa era falsa, y la respuesta correcta no era borrar la frase.
 *
 * El UUID de la transaccion es el que piden anulacion, reembolso y recibos; el id numerico es otro
 * y sirve para consultar el pago. Estan los dos porque confundirlos es la trampa mas cara de este
 * API, y verlos juntos y rotulados es la mejor defensa contra eso.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

class Roki_Order_Panel
{
    public static function init(): void
    {
        /* Este gancho lo dispara la pantalla de la orden tanto en el almacenamiento clasico como en
           HPOS, asi que no hace falta ramificar por cual este activo. */
        add_action('woocommerce_admin_order_data_after_billing_address', [self::class, 'pintar']);
    }

    /**
     * @param WC_Order $order
     */
    public static function pintar($order): void
    {
        if (!$order instanceof WC_Order || $order->get_payment_method() !== 'roki_connect') {
            return;
        }

        $transaccion = (string) $order->get_meta('_roki_transaction_id');
        $pago        = (string) $order->get_meta('_roki_payment_id');
        $referencia  = (string) $order->get_meta('_roki_external_reference');
        $entorno     = (string) $order->get_meta('_roki_environment');

        if ($transaccion === '' && $pago === '' && $referencia === '') {
            return;
        }

        echo '<div class="address roki-connect-datos" style="margin-top:12px">';
        echo '<h4 style="margin:0 0 4px">' . esc_html__('ROKI Connect', 'roki-connect-for-woocommerce') . '</h4>';
        echo '<p style="margin:0;line-height:1.9">';

        if ($transaccion !== '') {
            /* translators: %s is the transaction UUID returned by ROKI. */
            echo '<strong>' . esc_html__('Transaccion', 'roki-connect-for-woocommerce') . ':</strong> '
                . '<code>' . esc_html($transaccion) . '</code><br>';
        }
        if ($pago !== '') {
            echo '<strong>' . esc_html__('Pago', 'roki-connect-for-woocommerce') . ':</strong> '
                . '<code>' . esc_html($pago) . '</code><br>';
        }
        if ($referencia !== '') {
            echo '<strong>' . esc_html__('Referencia', 'roki-connect-for-woocommerce') . ':</strong> '
                . '<code>' . esc_html($referencia) . '</code><br>';
        }
        if ($entorno !== '') {
            echo '<strong>' . esc_html__('Entorno', 'roki-connect-for-woocommerce') . ':</strong> '
                . esc_html($entorno === 'sandbox'
                    ? __('sandbox (no se movio dinero real)', 'roki-connect-for-woocommerce')
                    : __('produccion', 'roki-connect-for-woocommerce'));
        }

        echo '</p>';
        echo '<p style="margin:6px 0 0;color:#646970;font-size:12px">'
            . esc_html__('La anulacion, el reembolso y el recibo se piden con el identificador de transaccion, nunca con el de pago.', 'roki-connect-for-woocommerce')
            . '</p>';
        echo '</div>';
    }
}
