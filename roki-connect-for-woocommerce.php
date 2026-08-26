<?php
/**
 * Plugin Name:       ROKI Connect for WooCommerce
 * Plugin URI:        https://connect.roki.la/conectores/woocommerce
 * Description:       Cobra con tarjeta en tu tienda WooCommerce a traves de ROKI Connect. Checkout clasico y por bloques, webhooks verificados, anulaciones y reembolsos desde el panel.
 * Version:           1.1.7
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            ROKI
 * Author URI:        https://roki.la
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       roki-connect-for-woocommerce
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.0
 *
 * El nombre dice "for WooCommerce" y no "para WooCommerce" porque wordpress.org solo tolera una
 * marca ajena dentro del nombre en los patrones "for X", "with X", "using X" o "and X". Con
 * "para WooCommerce" Plugin Check devuelve trademarked_term y el envio se rechaza. Es lo unico
 * que cambia del nombre: los rotulos de las pantallas siguen en espanol, palabra por palabra.
 *
 * El Text Domain tiene que ser el slug de la carpeta, que es lo que wordpress.org usa para servir
 * las traducciones. Con 'roki-connect' a secas el directorio nunca habria entregado ni una.
 *
 * Este plugin lleva adentro un cliente del API generado desde la especificacion OpenAPI de ROKI
 * (vendor/RokiConnect.php). No se edita a mano: se regenera cuando el contrato cambia. Esa es la
 * unica forma de que un plugin instalado hace seis meses no siga hablandole al API de entonces.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('ROKI_CONNECT_VERSION', '1.1.7');
define('ROKI_CONNECT_FILE', __FILE__);
define('ROKI_CONNECT_PATH', plugin_dir_path(__FILE__));
define('ROKI_CONNECT_URL', plugin_dir_url(__FILE__));

/** La version del cliente PHP que este plugin necesita para funcionar bien. */
define('ROKI_CONNECT_SDK_MINIMO', '2.0.0');

/**
 * Carga el cliente PHP UNA SOLA VEZ en todo el sitio.
 *
 * El cliente viaja dentro de cada plugin y la clase RokiConnect es global. Un sitio con dos
 * plugins de ROKI -esta tienda mas el de donaciones de GiveWP, por ejemplo- cargaba el archivo dos
 * veces desde rutas distintas: require_once no lo evita, porque deduplica por ARCHIVO y son dos
 * archivos. El segundo reventaba con "Cannot declare class RokiConnect" y se llevaba puesto el
 * sitio entero, pantalla blanca incluida.
 *
 * Gana el primero que llegue. Si el que quedo cargado es mas viejo del que este plugin necesita,
 * se avisa en el panel y se sigue: los dos hablan con el mismo API, y quedarse sin cobrar es peor
 * que hablar con un cliente de una version anterior.
 */
function roki_connect_cargar_cliente(): void
{
    if (!class_exists('RokiConnect', false)) {
        require_once ROKI_CONNECT_PATH . 'vendor/RokiConnect.php';
        return;
    }

    $cargada = defined('RokiConnect::VERSION') ? RokiConnect::VERSION : '0.0.0';
    if (version_compare($cargada, ROKI_CONNECT_SDK_MINIMO, '<')) {
        add_action('admin_notices', static function () use ($cargada): void {
            printf(
                '<div class="notice notice-warning"><p><strong>ROKI Connect</strong>: %s</p></div>',
                esc_html(sprintf(
                    /* translators: 1: version cargada, 2: version necesaria */
                    __('otro plugin de ROKI cargo el cliente %1$s y este necesita %2$s o superior. Actualiza los dos plugins de ROKI a su ultima version.', 'roki-connect-for-woocommerce'),
                    $cargada,
                    ROKI_CONNECT_SDK_MINIMO
                ))
            );
        });
    }
}

/**
 * HPOS: el almacenamiento de pedidos nuevo de WooCommerce. Sin esta declaracion WooCommerce
 * marca el plugin como incompatible y lo esconde en las tiendas que ya migraron.
 */
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

/** WooCommerce puede no estar: un aviso claro vale mas que un error fatal. */
add_action('plugins_loaded', static function (): void {
    if (!class_exists('WC_Payment_Gateway')) {
        add_action('admin_notices', static function (): void {
            echo '<div class="notice notice-error"><p><strong>ROKI Connect</strong>: '
               . esc_html__('WooCommerce tiene que estar instalado y activo.', 'roki-connect-for-woocommerce')
               . '</p></div>';
        });
        return;
    }

    roki_connect_cargar_cliente();
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-logger.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-gateway.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-webhook.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-reconciler.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-diagnostics.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-order-panel.php';

    Roki_Webhook::init();
    Roki_Reconciler::init();
    Roki_Diagnostics::init();
    Roki_Order_Panel::init();

}, 11);

/** Registro de la pasarela. */
add_filter('woocommerce_payment_gateways', static function (array $gateways): array {
    $gateways[] = Roki_Gateway::class;
    return $gateways;
});

/** Soporte del checkout por bloques, que es el que WooCommerce usa por defecto desde 8.3. */
add_action('woocommerce_blocks_loaded', static function (): void {
    if (!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class)) {
        return;
    }
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-blocks.php';
    add_action('woocommerce_blocks_payment_method_type_registration', static function ($registry): void {
        $registry->register(new Roki_Blocks_Support());
    });
});

/** Enlace directo a la configuracion desde la lista de plugins. */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), static function (array $links): array {
    $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=roki_connect');
    array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Configurar', 'roki-connect-for-woocommerce') . '</a>');
    return $links;
});

/** Al activar: programar la conciliacion y dejar constancia de la version instalada. */
register_activation_hook(__FILE__, static function (): void {
    if (!wp_next_scheduled('roki_connect_reconcile')) {
        wp_schedule_event(time() + 300, 'roki_five_minutes', 'roki_connect_reconcile');
    }
    update_option('roki_connect_installed_version', ROKI_CONNECT_VERSION);
});

register_deactivation_hook(__FILE__, static function (): void {
    wp_clear_scheduled_hook('roki_connect_reconcile');
});

/** WordPress no trae un intervalo de cinco minutos. */
add_filter('cron_schedules', static function (array $s): array {
    $s['roki_five_minutes'] = ['interval' => 300, 'display' => __('Cada 5 minutos (ROKI)', 'roki-connect-for-woocommerce')];
    return $s;
});
