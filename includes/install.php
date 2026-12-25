<?php
/**
 * Instalación y actualización: rol, tablas (entradas y kardex) y ruta.
 *
 * Se ejecuta al activar y también cuando cambia la versión (el plugin se sube
 * por archivo, sin pasar por "Activar", y aun así tiene que crear lo que falte).
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'init', 'dox_pos_maybe_install', 20 ); // Después de registrar la ruta y el estado.
function dox_pos_maybe_install() {
	if ( get_option( 'dox_pos_version' ) !== DOX_POS_VERSION || '2' !== (string) get_option( 'dox_pos_entries_db', '1' ) ) {
		dox_pos_install();
		return;
	}
	// La tabla de la app, aparte: si no se deja crear, se reintenta cada hora y no en cada visita.
	if ( dox_pos_app_enabled() && DOX_POS_APP_DB !== (string) get_option( 'dox_pos_app_db', '0' ) && DOX_POS_APP_DB !== get_transient( 'dox_pos_app_db_retry' ) ) {
		set_transient( 'dox_pos_app_db_retry', DOX_POS_APP_DB, HOUR_IN_SECONDS ); // Con la versión: la que sigue no espera.
		dox_pos_install_app_table();
	}
	// Cambió la ruta en los ajustes: las reglas se reescriben en la carga siguiente,
	// cuando init ya registró la nueva. Se mantiene con valor '0' y autoload=true para no lanzar SELECT en cada visita pública.
	if ( '1' === (string) get_option( 'dox_pos_flush', '0' ) ) {
		update_option( 'dox_pos_flush', '0', true );
		flush_rewrite_rules();
	}
}

/**
 * Deja todo lo que el plugin necesita. Repetirlo no hace daño.
 */
function dox_pos_install() {
	if ( function_exists( 'dox_pos_load_app' ) ) {
		dox_pos_load_app();
	}
	dox_pos_install_roles();
	dox_pos_install_tables();
	dox_pos_freeze_slug();
	dox_pos_add_rewrite();
	dox_pos_schedule_cleanup();
	dox_pos_migrate_tokens();
	dox_pos_ensure_autoload_options();
	flush_rewrite_rules();
	update_option( 'dox_pos_flush', '0', true );
	update_option( 'dox_pos_version', DOX_POS_VERSION, true );
	do_action( 'dox_pos_installed' ); // Los añadidos crean lo suyo (el Pro, sus tablas y su tarea).
}

/**
 * Asegura que las opciones consultadas en init tengan autoload=true en tiendas actualizadas
 * desde versiones anteriores, evitando SELECT extra en cada visita pública.
 */
function dox_pos_ensure_autoload_options() {
	$names = array( 'dox_pos_version', 'dox_pos_flush', 'dox_pos_shifts_db', 'dox_pos_credit_db', 'dox_pos_entries_db' );
	if ( function_exists( 'wp_set_option_autoload_values' ) ) {
		wp_set_option_autoload_values( array_fill_keys( $names, true ) );
		return;
	}
	global $wpdb;
	foreach ( $names as $name ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $wpdb->options, array( 'autoload' => 'yes' ), array( 'option_name' => $name ), array( '%s' ), array( '%s' ) );
	}
}

/**
 * Deja la ruta escrita en el ajuste la primera vez, para que no se mueva nunca: ni al cambiar el
 * idioma del sitio ni al actualizar. Hasta la 0.36.0 la ruta de fábrica era /caja/ en cualquier
 * idioma; una tienda que ya existía y nunca eligió ruta se queda ahí, que es donde sus vendedoras la
 * tienen guardada. Una instalación nueva toma la de su idioma (dox_pos_default_slug: /pos/, /caja/).
 */
function dox_pos_freeze_slug() {
	$screen = dox_pos_screen();
	if ( ! empty( $screen['slug'] ) ) {
		return;
	}
	$was            = (string) get_option( 'dox_pos_version', '' ); // Vacío en una instalación nueva.
	$screen['slug'] = '' !== $was && version_compare( $was, '0.37.0', '<' ) ? 'caja' : dox_pos_default_slug();
	update_option( 'dox_pos_screen', $screen );
}

/**
 * Los comodines de los mensajes pasaron de español a inglés en la 0.24.0 ({nombre} es {name}).
 * Lo que la tienda ya tenía escrito se traduce una sola vez: los dos mensajes de WhatsApp y el
 * enlace de rastreo de cada transportadora. Una instalación nueva no tiene nada que cambiar.
 */
function dox_pos_migrate_tokens() {
	if ( get_option( 'dox_pos_tokens_en' ) ) {
		return;
	}
	update_option( 'dox_pos_tokens_en', 1, false );
	$map = array(
		'{nombre}'         => '{name}',
		'{productos}'      => '{items}',
		'{horas}'          => '{hours}',
		'{pedido}'         => '{order}',
		'{tienda}'         => '{store}',
		'{transportadora}' => '{carrier}',
		'{guia}'           => '{tracking}',
	);
	foreach ( array( 'dox_pos_hold_message', 'dox_pos_ship_message' ) as $key ) {
		$text = (string) get_option( $key, '' );
		if ( '' !== $text ) {
			update_option( $key, strtr( $text, $map ) );
		}
	}
	$sales = get_option( 'dox_pos_sales' );
	if ( ! is_array( $sales ) || empty( $sales['carriers'] ) || ! is_array( $sales['carriers'] ) ) {
		return;
	}
	foreach ( $sales['carriers'] as $i => $carrier ) {
		if ( isset( $carrier['url'] ) ) {
			$sales['carriers'][ $i ]['url'] = strtr( (string) $carrier['url'], $map );
		}
	}
	update_option( 'dox_pos_sales', $sales );
}

/**
 * Una vez al día se borran las fotos subidas desde la caja que no acabaron en ningún producto.
 */
function dox_pos_schedule_cleanup() {
	if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
		return;
	}
	if ( ! as_has_scheduled_action( 'dox_pos_clean_images' ) ) {
		as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, 'dox_pos_clean_images', array(), 'dox-pos' );
	}
}

/**
 * Las tablas: las entradas de mercancía (WooCommerce no guarda lo que entra, solo lo que sale),
 * con lo que costó, y el kardex (cada cambio de existencias, con su motivo, quién lo hizo y el
 * costo por unidad en ese momento).
 */
function dox_pos_install_tables() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = $wpdb->prefix . 'dox_pos_entries';
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			supplier varchar(190) NOT NULL DEFAULT '',
			invoice varchar(100) NOT NULL DEFAULT '',
			entry_date date DEFAULT NULL,
			note text,
			items longtext NOT NULL,
			units int(11) NOT NULL DEFAULT 0,
			cost decimal(15,2) DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'ok',
			ref varchar(64) DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			UNIQUE KEY ref (ref),
			KEY invoice (invoice),
			KEY status_created (status,created_at)
		) {$charset};"
	);
	// En instalaciones previas, ref era NOT NULL DEFAULT '' con índice no único: migramos '' a NULL y hacemos el índice UNIQUE.
	if ( '2' !== (string) get_option( 'dox_pos_entries_db', '1' ) ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE {$table} SET ref = NULL WHERE ref = ''" );
		$dups = $wpdb->get_col( "SELECT ref FROM {$table} WHERE ref IS NOT NULL GROUP BY ref HAVING COUNT(*) > 1" );
		foreach ( (array) $dups as $dref ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE ref = %s ORDER BY id ASC", $dref ) );
			array_shift( $ids );
			foreach ( $ids as $did ) {
				$wpdb->update( $table, array( 'ref' => substr( (string) $dref, 0, 50 ) . '-dup-' . (int) $did ), array( 'id' => (int) $did ), array( '%s' ), array( '%d' ) );
			}
		}
		$idx = $wpdb->get_row( "SHOW INDEX FROM {$table} WHERE Key_name = 'ref'", ARRAY_A );
		$wpdb->query( "ALTER TABLE {$table} MODIFY COLUMN ref varchar(64) DEFAULT NULL" );
		if ( ! $idx || (int) ( $idx['Non_unique'] ?? 1 ) !== 0 ) {
			if ( $idx ) {
				$wpdb->query( "ALTER TABLE {$table} DROP INDEX ref" );
			}
			$wpdb->query( "ALTER TABLE {$table} ADD UNIQUE KEY ref (ref)" );
		}
		// phpcs:enable
		update_option( 'dox_pos_entries_db', '2', true );
	}
	$log = $wpdb->prefix . 'dox_pos_stock_log';
	dbDelta(
		"CREATE TABLE {$log} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			sku varchar(100) NOT NULL DEFAULT '',
			name varchar(255) NOT NULL DEFAULT '',
			qty_before int(11) DEFAULT NULL,
			qty_after int(11) DEFAULT NULL,
			delta int(11) NOT NULL DEFAULT 0,
			unit_cost decimal(15,2) DEFAULT NULL,
			reason varchar(20) NOT NULL DEFAULT 'other',
			ref_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_name varchar(190) NOT NULL DEFAULT '',
			note varchar(255) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY product_id (product_id),
			KEY variation_id (variation_id),
			KEY reason (reason),
			KEY reason_created (reason,created_at),
			KEY product_created (product_id,created_at)
		) {$charset};"
	);
	if ( dox_pos_app_enabled() ) {
		dox_pos_install_app_table();
	}
}

/**
 * Las tablas de la app del teléfono (includes/app.php): los códigos de un solo uso y los teléfonos
 * conectados. Solo se marcan como hechas si quedaron de verdad.
 */
function dox_pos_install_app_table() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();
	$codes   = dox_pos_app_table();
	$phones  = dox_pos_app_phones_table();
	dbDelta(
		"CREATE TABLE {$codes} (
			code_hash char(64) NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_mark char(64) NOT NULL DEFAULT '',
			creator_mark char(64) NOT NULL DEFAULT '',
			actor_mark char(64) NOT NULL DEFAULT '',
			request char(64) DEFAULT NULL,
			session_hash char(64) NOT NULL DEFAULT '',
			challenge varchar(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			used_at datetime DEFAULT NULL,
			PRIMARY KEY  (code_hash),
			UNIQUE KEY request (request),
			KEY expires_at (expires_at)
		) {$charset};"
	);
	dbDelta(
		"CREATE TABLE {$phones} (
			id char(36) NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			blog_id bigint(20) unsigned NOT NULL DEFAULT 0,
			secret_hash char(64) NOT NULL,
			pass_mark char(64) NOT NULL,
			name varchar(190) NOT NULL DEFAULT '',
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			creator_mark char(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			last_used_at datetime DEFAULT NULL,
			revoked_at datetime DEFAULT NULL,
			shared varchar(32) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY user_id (user_id)
		) {$charset};"
	);
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $phones ) ) ) === $phones // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		&& $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $phones, 'creator_mark' ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		&& $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $phones, 'shared' ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		&& $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $codes, 'request' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'dox_pos_app_db', DOX_POS_APP_DB, true );
	}
}
