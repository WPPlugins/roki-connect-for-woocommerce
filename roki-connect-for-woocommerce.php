<?php
/**
 * Plugin Name:       ROKI Connect for WooCommerce
 * Plugin URI:        https://connect.roki.la/conectores/woocommerce
 * Description:       Accept credit and debit cards in your WooCommerce store with ROKI Connect. Classic and block checkout, verified payment notifications, voids and refunds from the admin.
 * Version:           1.2.1
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            ROKI
 * Author URI:        https://roki.la
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       roki-connect-for-woocommerce
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.6
 * WC tested up to:   11.4
 *
 * El nombre dice "for WooCommerce" y no "para WooCommerce" porque wordpress.org solo tolera una
 * marca ajena dentro del nombre en los patrones "for X", "with X", "using X" o "and X". Con
 * "para WooCommerce" Plugin Check devuelve trademarked_term y el envio se rechaza.
 *
 * El Text Domain tiene que ser el slug de la carpeta, que es lo que wordpress.org usa para servir
 * las traducciones. Con 'roki-connect' a secas el directorio nunca habria entregado ni una.
 *
 * Desde 1.2.1 los textos FUENTE estan en ingles, como exige wordpress.org (con la fuente en espanol
 * translate.wordpress.org nunca pudo traducirlo). El espanol viaja en languages/ (.po y .mo de cada
 * variante) y lo genera distribucion/woocommerce/traducciones.php desde textos-es.php: una tienda
 * en espanol ve exactamente lo de antes, ahora con tildes y de usted.
 *
 * Este plugin lleva adentro un cliente del API generado desde la especificacion OpenAPI de ROKI
 * (vendor/RokiConnect.php). No se edita a mano: se regenera cuando el contrato cambia. Esa es la
 * unica forma de que un plugin instalado hace seis meses no siga hablandole al API de entonces.
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('ROKI_CONNECT_VERSION', '1.2.1');
define('ROKI_CONNECT_FILE', __FILE__);
define('ROKI_CONNECT_PATH', plugin_dir_path(__FILE__));
define('ROKI_CONNECT_URL', plugin_dir_url(__FILE__));

/**
 * Las traducciones que viajan dentro del plugin (languages/).
 *
 * Si wordpress.org ya entrego un paquete de idioma (wp-content/languages/plugins/), WordPress usa
 * ese primero; el de languages/ queda de respaldo para que una tienda en espanol se vea en espanol
 * desde el primer dia, sin esperar a que translate.wordpress.org apruebe nada.
 */
function roki_connect_cargar_traducciones(): void
{
    load_plugin_textdomain('roki-connect-for-woocommerce', false, dirname(plugin_basename(ROKI_CONNECT_FILE)) . '/languages');
    roki_connect_espanol_de_respaldo();
}

/**
 * Una variante de espanol sin archivo propio usa el de es_ES en vez de quedar en ingles.
 *
 * Se incluyen todas las variantes de espanol que WordPress ofrece, pero un sitio puede declarar otra
 * (es_HN no existe en WordPress y es justo la de Honduras) y wordpress.org puede sumar variantes.
 */
function roki_connect_espanol_de_respaldo(): void
{
    $dominio = 'roki-connect-for-woocommerce';
    $locale  = (string) apply_filters('plugin_locale', determine_locale(), $dominio);
    if ($locale !== 'es' && !str_starts_with($locale, 'es_')) {
        return;
    }
    foreach ([ROKI_CONNECT_PATH . 'languages/', WP_LANG_DIR . '/plugins/'] as $carpeta) {
        if (is_readable($carpeta . $dominio . '-' . $locale . '.mo') || is_readable($carpeta . $dominio . '-' . $locale . '.l10n.php')) {
            return;
        }
    }
    load_textdomain($dominio, ROKI_CONNECT_PATH . 'languages/' . $dominio . '-es_ES.mo', $locale);
}

add_action('init', 'roki_connect_cargar_traducciones', 0);
/* Los correos de WooCommerce cambian de idioma con switch_to_locale(): el respaldo se repite. */
add_action('change_locale', 'roki_connect_espanol_de_respaldo');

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
                    /* translators: 1: client version already loaded, 2: minimum version this plugin needs */
                    __('Another ROKI plugin loaded version %1$s of the ROKI client, and this plugin needs %2$s or later. Update both ROKI plugins to their latest version.', 'roki-connect-for-woocommerce'),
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
               . esc_html__('WooCommerce must be installed and active.', 'roki-connect-for-woocommerce')
               . '</p></div>';
        });
        return;
    }

    roki_connect_cargar_cliente();
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-logger.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-gateway.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-refunds.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-webhook.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-reconciler.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-diagnostics.php';
    require_once ROKI_CONNECT_PATH . 'includes/class-roki-order-panel.php';

    Roki_Refunds::init();
    Roki_Webhook::init();
    Roki_Reconciler::init();
    Roki_Diagnostics::init();
    Roki_Order_Panel::init();

    /*
     * La conciliacion se programaba SOLO al activar. Una actualizacion no vuelve a activar el
     * plugin, asi que una tienda que actualizo despues de que algo borrara el evento (un plugin de
     * limpieza de cron, una migracion) quedaba sin red de seguridad hasta desactivar y reactivar a
     * mano. Se comprueba en cada carga, que es una lectura de opcion ya cacheada.
     */
    add_action('init', 'roki_connect_programar_conciliacion');

    /* Primer paso del comercio: un aviso que lleva directo a conectar la cuenta. */
    add_action('admin_notices', 'roki_connect_aviso_conexion');

}, 11);

/** Programa la conciliacion si falta. La usan la activacion y cada carga del sitio. */
function roki_connect_programar_conciliacion(): void
{
    if (!wp_next_scheduled('roki_connect_reconcile')) {
        wp_schedule_event(time() + 300, 'roki_five_minutes', 'roki_connect_reconcile');
    }
}

/**
 * Aviso de "falta conectar" en el panel, hasta que la cuenta este conectada.
 *
 * Antes de 1.2.0 el plugin se activaba y no decia nada: el comercio tenia que adivinar que la
 * configuracion estaba en WooCommerce > Ajustes > Pagos, y la pasarela no aparecia en el checkout
 * sin que nada explicara por que. Se muestra solo a quien puede configurarla y no en la propia
 * pantalla de configuracion, donde ya esta la guia de pasos.
 */
function roki_connect_aviso_conexion(): void
{
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo se lee en que pantalla estamos.
    $seccion = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
    if ($seccion === 'roki_connect') {
        return;
    }
    $ajustes = get_option('woocommerce_roki_connect_settings', []);
    $ajustes = is_array($ajustes) ? $ajustes : [];
    $entorno = ($ajustes['environment'] ?? 'sandbox') === 'production' ? 'live' : 'test';
    $llave   = trim((string) ($ajustes[$entorno . '_secret_key'] ?? ''));
    if ($llave !== '' && ($ajustes['enabled'] ?? 'no') === 'yes') {
        return;
    }
    $url = admin_url('admin.php?page=wc-settings&tab=checkout&section=roki_connect');
    printf(
        '<div class="notice notice-info"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a></p></div>',
        esc_html__('ROKI Connect is installed.', 'roki-connect-for-woocommerce'),
        esc_html__('Connect it to your ROKI account to start accepting cards. It takes three steps: paste your key, register the payment notifications and enable it.', 'roki-connect-for-woocommerce'),
        esc_url($url),
        esc_html__('Connect with ROKI', 'roki-connect-for-woocommerce')
    );
}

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
    array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'roki-connect-for-woocommerce') . '</a>');
    return $links;
});

/** Al activar: programar la conciliacion y dejar constancia de la version instalada. */
register_activation_hook(__FILE__, static function (): void {
    roki_connect_programar_conciliacion();
    update_option('roki_connect_installed_version', ROKI_CONNECT_VERSION);
});

register_deactivation_hook(__FILE__, static function (): void {
    wp_clear_scheduled_hook('roki_connect_reconcile');
});

/** WordPress no trae un intervalo de cinco minutos. */
add_filter('cron_schedules', static function (array $s): array {
    $s['roki_five_minutes'] = ['interval' => 300, 'display' => __('Every 5 minutes (ROKI)', 'roki-connect-for-woocommerce')];
    return $s;
});
