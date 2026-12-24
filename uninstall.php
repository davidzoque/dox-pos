<?php
/**
 * Al desinstalar no se borra nada de la tienda, salvo que se haya pedido en Ajustes > Pantalla
 * ("Also delete my settings when the plugin is deleted", apagado de fábrica). WordPress no pregunta
 * nada mientras borra un plugin: ejecuta este archivo y ya, por eso la respuesta se guarda antes.
 *
 * Sin ese permiso solo se sueltan las tareas programadas y se reescriben los enlaces permanentes,
 * que son cosas del plugin que ya no existe, no datos de la tienda. Con él se van además el rol
 * "caja", el permiso, todos los ajustes (la clave de OpenAI incluida) y los pedidos de prueba.
 *
 * Los pedidos, el stock y las tablas de entradas, del kardex, del saldo a favor de los clientes (es
 * dinero suyo) y del asistente (el histórico de lo que hizo) no se tocan en ningún caso. Tampoco las zonas ni los costos de envío puestos desde la
 * caja: son de WooCommerce (un envío por peso sin el plugin queda inerte y vuelve si se reinstala).
 *
 * @package DoxPos
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Las tareas programadas del plugin (limpiar fotos sueltas, liberar apartados, corregir lo agotado) se van con él.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'dox_pos_clean_images' );
	as_unschedule_all_actions( 'dox_pos_release_hold' );
	as_unschedule_all_actions( 'dox_pos_stock_terms_batch' );
	as_unschedule_all_actions( 'dox_pos_stock_terms_sync' );
}
delete_option( 'dox_pos_stock_terms_lots' );
delete_option( 'dox_pos_stock_terms_fix' ); // Al reinstalar, la pasada vuelve a correr.
delete_transient( 'dox_pos_stock_terms_retry' );
flush_rewrite_rules();

// Las llaves de los teléfonos y los códigos de la app se borran siempre, en todos los sitios de la red.
// Antes, los avisos de venta: el intermediario borra los teléfonos y aquí se van sus tablas y el secreto.
require_once __DIR__ . '/includes/push.php';
foreach ( is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() ) as $dox_pos_site ) {
	$dox_pos_switched = is_multisite() && switch_to_blog( $dox_pos_site );
	dox_pos_push_clean( true );
	$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DROP TABLE IF EXISTS %i', $GLOBALS['wpdb']->prefix . 'dox_pos_app_codes' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DROP TABLE IF EXISTS %i', $GLOBALS['wpdb']->prefix . 'dox_pos_app_phones' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	delete_option( 'dox_pos_app_db' );
	delete_option( 'dox_pos_app_holder' );
	if ( $dox_pos_switched ) {
		restore_current_blog();
	}
}

if ( ! get_option( 'dox_pos_delete_data' ) ) {
	return; // Nadie lo pidió: los ajustes, el rol y todo lo demás se quedan donde estaban.
}

foreach ( array( 'administrator', 'shop_manager' ) as $role_name ) {
	$role_obj = get_role( $role_name );
	if ( $role_obj ) {
		$role_obj->remove_cap( 'dox_pos_use' );
	}
}
remove_role( 'caja' );
remove_role( 'caja_mostrador' ); // El cajero de mostrador.

global $wpdb;
$pro_installed = file_exists( WP_PLUGIN_DIR . '/dox-pos-pro/dox-pos-pro.php' );
// Los pedidos, kardex y entradas de demostración se limpian aquí solo si Pro ya no está instalado (si sigue instalado, Pro limpia lo suyo).
$demo_state = ! $pro_installed ? get_option( 'dox_pos_demo' ) : false;
if ( $demo_state ) {
	if ( function_exists( 'wc_get_orders' ) ) {
		$demo_ids = wc_get_orders( array( 'limit' => -1, 'type' => 'shop_order', 'return' => 'ids', 'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ), 'meta_key' => '_dox_pos_demo', 'meta_value' => '1' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- meta_key y no meta_query: sin HPOS WooCommerce ignora meta_query.
		foreach ( (array) $demo_ids as $demo_id ) {
			$demo_order = wc_get_order( $demo_id );
			if ( $demo_order ) {
				$demo_order->delete( true );
			}
		}
	}
	$log_tbl = $wpdb->prefix . 'dox_pos_stock_log';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log_tbl ) ) === $log_tbl ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$log_ids = is_array( $demo_state ) ? array_values( array_filter( array_map( 'intval', (array) ( $demo_state['log'] ?? array() ) ) ) ) : array();
		foreach ( array_chunk( $log_ids, 200 ) as $chunk ) {
			$ph = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$log_tbl}` WHERE id IN ({$ph})", ...$chunk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}
		$wpdb->delete( $log_tbl, array( 'note' => 'Demo' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	$ent_tbl = $wpdb->prefix . 'dox_pos_entries';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ent_tbl ) ) === $ent_tbl ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$ent_tbl}` WHERE ref LIKE %s", $wpdb->esc_like( 'dox-demo-' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
// Lo que la caja guarda un rato (el formulario de productos y lo que usa cada categoría): se borraría solo al caducar.
delete_transient( 'dox_pos_product_form' );
delete_transient( 'dox_pos_settings_cats' );
delete_transient( 'dox_pos_category_usage' );
delete_transient( 'dox_pos_variation_taxes' );
// Solo los ajustes de este plugin: los del Pro (dox_pos_pro_*, dox_pos_ai_*, dox_pos_recover_*, terminal, impresoras, recibos Pro, demo, carritos) son suyos y se quedan.
// Si Dox POS Pro sigue instalado, también conservamos dox_pos_delete_data para que su propio uninstall.php respete la preferencia.
$keep_pro = array( 'dox_pos_terminal', 'dox_pos_printers', 'dox_pos_printers_seen', 'dox_pos_counter_pro', 'dox_pos_receipt_pro', 'dox_pos_carts_db' );
if ( $pro_installed ) {
	$keep_pro[] = 'dox_pos_demo';
	$keep_pro[] = 'dox_pos_delete_data';
}
$keep_sql   = implode( ', ', array_map( fn( $n ) => "'" . esc_sql( $n ) . "'", $keep_pro ) );
$where_del  = "( option_name LIKE 'dox\\_pos\\_%' OR option_name LIKE '\\_transient\\_%dox\\_pos\\_font\\_%' ) AND option_name NOT LIKE 'dox\\_pos\\_pro%' AND option_name NOT LIKE 'dox\\_pos\\_ai%' AND option_name NOT LIKE 'dox\\_pos\\_recover%' AND option_name NOT IN ({$keep_sql})";
// Leemos las opciones exactas antes de borrar para expulsar también las no-autoload de Redis/Memcached.
$evict_opts = (array) $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE {$where_del}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE {$where_del}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// Invalidamos la caché de opciones (Redis/Memcached) para que al reinstalar no queden banderas viejas en memoria.
wp_cache_delete( 'alloptions', 'options' );
wp_cache_delete( 'notoptions', 'options' );
foreach ( $evict_opts as $dopt ) {
	wp_cache_delete( $dopt, 'options' );
}
