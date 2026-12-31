<?php
/**
 * Plugin Name:       Dox POS for WooCommerce
 * Plugin URI:        https://doxstudio.com/dox-pos/
 * Description:       The register for a shop that sells on WhatsApp and Instagram: record sales, layaways and incoming stock from the frontend (/pos), without wp-admin, with orders, products, history, a stock ledger and Excel files. Every sale is a WooCommerce order, so stock goes down on its own. With Dox POS Pro, the business assistant.
 * Version:           0.79.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Dox Studio
 * Author URI:        https://doxstudio.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dox-pos
 * Requires Plugins:  woocommerce
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOX_POS_VERSION', '0.79.0' );
define( 'DOX_POS_FILE', __FILE__ );
define( 'DOX_POS_PATH', plugin_dir_path( __FILE__ ) );
define( 'DOX_POS_URL', plugin_dir_url( __FILE__ ) );
define( 'DOX_POS_SLUG', 'pos' );         // La ruta de fábrica en inglés; la de cada idioma la da dox_pos_default_slug() y se guarda al instalar (dox_pos_freeze_slug).
define( 'DOX_POS_CAP', 'dox_pos_use' ); // El permiso que abre la puerta.
define( 'DOX_POS_MAX_AMOUNT', 1e12 );    // Ningún importe de una venta pasa de aquí, en ninguna moneda: es un error al escribirlo.
define( 'DOX_POS_DEMO_REF', 'dox-demo-' ); // Marca las filas de demostración que no son pedidos (los crea el Pro; el guardián de aquí las protege).
if ( ! defined( 'DOX_POS_SOLD' ) ) {
	define( 'DOX_POS_SOLD', array( 'processing', 'enviado', 'completed' ) ); // Vendido: pagado, o contraentrega en camino.
}
if ( ! defined( 'DOX_POS_OPEN' ) ) {
	define( 'DOX_POS_OPEN', array( 'on-hold', 'pending', 'failed' ) ); // Sin pagar todavía: apartados y pagos por confirmar.
}

/**
 * Invalida las cachés de días pasados y más vendidos del Panel (y las cachés numéricas del Asistente Pro,
 * que llevan dox_pos_dash_ver en su clave) sin borrar los consejos redactados por IA de 12 h en cada venta.
 */
function dox_pos_bump_dash_ver() {
	update_option( 'dox_pos_dash_ver', (int) get_option( 'dox_pos_dash_ver', 0 ) + 1, false );
	if ( function_exists( 'dox_pos_history_forget_cache' ) ) {
		dox_pos_history_forget_cache();
	}
}


require_once DOX_POS_PATH . 'includes/multilingual.php';
require_once DOX_POS_PATH . 'includes/currency.php';
require_once DOX_POS_PATH . 'includes/roles.php';
require_once DOX_POS_PATH . 'includes/page.php';
require_once DOX_POS_PATH . 'includes/app.php';
require_once DOX_POS_PATH . 'includes/app-api.php';
require_once DOX_POS_PATH . 'includes/push.php';
require_once DOX_POS_PATH . 'includes/catalog.php';
require_once DOX_POS_PATH . 'includes/settings.php';
require_once DOX_POS_PATH . 'includes/shipping.php';
require_once DOX_POS_PATH . 'includes/shipping-setup.php';
require_once DOX_POS_PATH . 'includes/orders.php';
require_once DOX_POS_PATH . 'includes/restore.php';
require_once DOX_POS_PATH . 'includes/counter.php';
require_once DOX_POS_PATH . 'includes/credit.php';
require_once DOX_POS_PATH . 'includes/layaways.php';
require_once DOX_POS_PATH . 'includes/stock-retry.php';
require_once DOX_POS_PATH . 'includes/stock-log.php';
require_once DOX_POS_PATH . 'includes/costs.php';
require_once DOX_POS_PATH . 'includes/pools.php';
require_once DOX_POS_PATH . 'includes/real-sizes.php';
require_once DOX_POS_PATH . 'includes/stock-sync.php';
require_once DOX_POS_PATH . 'includes/products.php';
require_once DOX_POS_PATH . 'includes/catalog-tools.php';
require_once DOX_POS_PATH . 'includes/api.php';
require_once DOX_POS_PATH . 'includes/install.php';

/**
 * Carga bajo demanda los módulos que solo se usan en la caja (/pos), REST, wp-admin, cron o WP-CLI.
 * En visitas públicas normales de la tienda no se parsean (sin hooks públicos ni uso en checkout web).
 */
function dox_pos_load_app() {
	static $loaded = false;
	if ( $loaded ) {
		return;
	}
	$loaded = true;
	require_once DOX_POS_PATH . 'includes/international-notice.php';
	require_once DOX_POS_PATH . 'includes/entries.php';
	require_once DOX_POS_PATH . 'includes/writeoffs.php';
	require_once DOX_POS_PATH . 'includes/trash.php';
	require_once DOX_POS_PATH . 'includes/inventory.php';
	require_once DOX_POS_PATH . 'includes/history.php';
	require_once DOX_POS_PATH . 'includes/dashboard.php';
}

if ( is_admin() || wp_doing_cron() || isset( $_GET['doing_wp_cron'] ) || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Detecta ALTERNATE_WP_CRON en visitas públicas.
	dox_pos_load_app();
} else {
	add_action( 'rest_api_init', 'dox_pos_load_app', 1 );
	// Con ALTERNATE_WP_CRON, WordPress ejecuta wp_cron() en wp_loaded (prioridad 20) dentro de una visita normal.
	if ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) {
		add_action( 'wp_loaded', 'dox_pos_load_app', 19 );
	}
	add_action(
		'template_redirect',
		function () {
			if ( get_query_var( 'dox_pos' ) ) {
				dox_pos_load_app();
			}
		},
		-1
	);
}

/**
 * Compatibilidad con HPOS (pedidos en tabla propia) y con los bloques de carrito y checkout.
 */
add_action( 'before_woocommerce_init', 'dox_pos_declare_compat' );
function dox_pos_declare_compat() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DOX_POS_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DOX_POS_FILE, true );
	}
}

/**
 * La URL de la caja (la ruta se decide en los ajustes).
 *
 * @return string
 */
function dox_pos_url() {
	// Con los enlaces permanentes en "Simple" (o con index.php delante) la ruta /pos/ no existe: ahí la caja se abre por su variable.
	// Con index.php escrito, como la API de WordPress: ni un plugin de idiomas ni una caché la confunden con la portada.
	if ( ! dox_pos_has_path() ) {
		return add_query_arg( 'dox_pos', 1, home_url( '/index.php' ) );
	}
	return home_url( '/' . dox_pos_slug() . '/' );
}

/**
 * ¿Existe aquí la ruta /pos/? No con los enlaces permanentes en "Simple" ni con index.php delante.
 *
 * @return bool
 */
function dox_pos_has_path() {
	$structure = (string) get_option( 'permalink_structure' );
	return '' !== $structure && ! str_starts_with( ltrim( $structure, '/' ), 'index.php' );
}

register_activation_hook( DOX_POS_FILE, 'dox_pos_activate' );
function dox_pos_activate() {
	dox_pos_install();
}

register_deactivation_hook( DOX_POS_FILE, 'dox_pos_deactivate' );
function dox_pos_deactivate( $network_wide = false ) {
	// Los avisos de venta se apagan en los teléfonos: sin el plugin no hay quién los mande.
	foreach ( $network_wide && is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() ) as $site ) {
		dox_pos_push_on_blog( $site, 'dox_pos_push_clean' );
	}
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'dox_pos_clean_images' ); // La limpieza diaria de fotos sin usar.
	}
	flush_rewrite_rules();
}
