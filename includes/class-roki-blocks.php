<?php
/**
 * Soporte del checkout por bloques.
 *
 * Desde WooCommerce 8.3 el checkout nuevo es React y no renderiza las pasarelas clasicas: un
 * plugin que solo implementa WC_Payment_Gateway simplemente no aparece como opcion de pago. Por
 * eso esta clase existe aunque el cobro real siga ocurriendo del lado de PHP.
 *
 * El bloque no hace nada mas que mostrar el nombre y la descripcion, porque este es un checkout
 * alojado: no hay campos de tarjeta que dibujar. El cobro lo sigue haciendo process_payment().
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class Roki_Blocks_Support extends AbstractPaymentMethodType
{
    protected $name = 'roki_connect';

    private ?Roki_Gateway $gateway = null;

    public function initialize(): void
    {
        $this->settings = get_option('woocommerce_roki_connect_settings', []);
    }

    private function gateway(): ?Roki_Gateway
    {
        if ($this->gateway === null) {
            foreach (WC()->payment_gateways->payment_gateways() as $g) {
                if ($g instanceof Roki_Gateway) {
                    $this->gateway = $g;
                }
            }
        }
        return $this->gateway;
    }

    public function is_active(): bool
    {
        $g = $this->gateway();
        return $g !== null && $g->is_available();
    }

    /** @return string[] */
    public function get_payment_method_script_handles(): array
    {
        $g = $this->gateway();
        $embebido = $g !== null && $g->es_embebido();
        $dependencias = ['wc-blocks-registry', 'wp-element', 'wp-html-entities', 'wp-i18n'];

        /* Con los campos embebidos, el SDK de ROKI tiene que estar cargado ANTES que nuestro
           registro: el componente se monta en el primer render del metodo de pago. Se declara
           como dependencia en vez de encolarlo aparte, que es la unica forma de garantizar el
           orden dentro del checkout por bloques. */
        if ($embebido) {
            /* La version es la nuestra, igual que en el checkout clasico: el SDK vive en una ruta
               fija de ROKI, asi que sin nada colgado un navegador con la copia vieja cacheada
               seguiria usandola despues de actualizar el plugin. */
            wp_register_script(
                'roki-sdk',
                'https://aura.roki.systems/connect/components/v1/roki.js',
                [],
                ROKI_CONNECT_VERSION,
                true
            );
            $dependencias[] = 'roki-sdk';
        }

        $handle = 'roki-connect-blocks';
        wp_register_script(
            $handle,
            ROKI_CONNECT_URL . 'assets/js/blocks.js',
            $dependencias,
            ROKI_CONNECT_VERSION,
            true
        );
        wp_set_script_translations($handle, 'roki-connect-for-woocommerce');
        return [$handle];
    }

    /** @return array<string,mixed> */
    public function get_payment_method_data(): array
    {
        $g = $this->gateway();
        $embebido = $g !== null && $g->es_embebido();

        $datos = [
            /* La propiedad y no la opcion cruda, por lo mismo que la descripcion: la pasarela
               corrige el titulo por defecto viejo (sin tildes) sin tocar uno escrito a mano. */
            'title'       => $g ? $g->title : 'ROKI',
            /* La propiedad, no la opcion cruda: la pasarela ajusta el texto al modo, y leyendo
               la opcion directamente el checkout por bloques seguia diciendo "vas a completar el
               pago en una pagina segura de ROKI" con los campos ahi mismo, en la pagina. */
            'description' => $g ? $g->description : '',
            'supports'    => $g ? array_values($g->supports) : ['products'],
            /* .png y no .svg: el SVG nunca existio. generar-iconos.ps1 produce roki.png y nada mas,
               asi que esta linea servia un 404 y el metodo de pago salia sin icono en el checkout
               por bloques. No falla nada - un <img> roto no rompe el checkout - y por eso vivio. */
            /* roki-pago.png es el recorte del logo oficial que ya usa PrestaShop: el roki.png
               cuadrado tiene tanto aire que a 24 px de alto la marca no se leia. */
            'icon'        => esc_url_raw(ROKI_CONNECT_URL . 'assets/img/roki-pago.png'),
            'embebido'    => $embebido,
        ];

        /* La llave publicable solo viaja cuando de verdad se va a usar. Es una llave de frontend
           y no sirve para cobrar, pero no hay razon para publicarla en un checkout que redirige. */
        if ($embebido) {
            $datos = array_merge($datos, $g->datos_para_el_navegador());
        }

        return $datos;
    }
}
