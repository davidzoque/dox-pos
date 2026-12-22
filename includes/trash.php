<?php
/**
 * La papelera desde la caja: mandar un producto viejo (agotado, con una sola unidad) a la papelera de WordPress
 * sin entrar a wp-admin, y traerlo de vuelta. Nunca borra de verdad: usa wp_trash_post(), así que WordPress lo
 * guarda EMPTY_TRASH_DAYS días (30 de fábrica) y se puede restaurar.
 *
 * Primero se pide la vista previa (unidades, ventas que tuvo y si está en un apartado abierto, con una huella),
 * y la papelera solo se hace con esa huella: si algo cambió entre una y otra, no se hace. Un producto en un
 * apartado o pedido abierto no se manda a la papelera.
 *
 * El registro: cada producto lleva en su meta quién y cuándo lo mandó (_dox_pos_trashed), el historial de
 * papeleras y restauraciones queda en _dox_pos_trash_log, y cada vez se apunta una fila en el kardex (Movimientos)
 * con cambio 0: las unidades no se tocan, así que restaurar devuelve el producto exactamente como estaba.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOX_POS_TRASH_META', '_dox_pos_trashed' );
define( 'DOX_POS_TRASH_LOG_META', '_dox_pos_trash_log' );

/**
 * ¿Este usuario puede mandar productos a la papelera desde la caja (y verla)? Con la papelera apagada en la tienda
 * (EMPTY_TRASH_DAYS en 0) wp_trash_post() borraría de verdad: ahí no se ofrece.
 *
 * @param int $id Un producto en concreto, o 0 para saber si puede en general.
 * @return bool
 */
function dox_pos_trash_allowed( $id = 0 ) {
	if ( ! EMPTY_TRASH_DAYS || ! dox_pos_actor_can( dox_pos_products_cap() ) ) {
		return false;
	}
	return $id ? dox_pos_actor_can( 'delete_post', (int) $id ) : dox_pos_actor_can( 'delete_products' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- La de WooCommerce para sus productos.
}

/**
 * Las unidades que lleva un producto, repartidas por quién las lleva: él mismo, cada variación con las suyas y,
 * de las tallas que comparten unidades, una fila por bolsa (no una por talla). Las que heredan el total del
 * producto cuentan en la fila del producto.
 *
 * @param WC_Product $p Producto.
 * @return array[] [ [ 'product' => WC_Product, 'units' => int ] ] solo con unidades.
 */
function dox_pos_trash_stock_rows( $p ) {
	$rows = array();
	dox_pos_pool_forget(); // Lo recordado en esta petición pudo quedarse atrás.
	if ( $p->managing_stock() && (int) $p->get_stock_quantity() > 0 ) {
		$rows[] = array( 'product' => $p, 'units' => (int) $p->get_stock_quantity() );
	}
	if ( $p->is_type( 'variable' ) ) {
		$pools = array();
		foreach ( $p->get_children() as $vid ) {
			$v = wc_get_product( $vid );
			if ( ! $v || ! $v->is_type( 'variation' ) || true !== $v->get_manage_stock() ) {
				continue; // Las que heredan el total ya cuentan en el producto.
			}
			$pool = dox_pos_pool_key( $v );
			if ( '' !== $pool ) {
				if ( isset( $pools[ $pool ] ) ) {
					continue; // Una bolsa se cuenta una vez, no por cada talla.
				}
				$pools[ $pool ] = true;
				$n              = (int) dox_pos_pool_stock( $p->get_id(), $pool );
			} else {
				$n = (int) $v->get_stock_quantity();
			}
			if ( $n > 0 ) {
				$rows[] = array( 'product' => $v, 'units' => $n );
			}
		}
	}
	return $rows;
}

/**
 * El producto y sus traducciones que se pueden mandar a la papelera o traer de vuelta (los que no están ya donde van).
 *
 * @param int  $id        Producto (el del idioma principal).
 * @param bool $in_trash  true: los que están en la papelera (restaurar); false: los que no (mandar).
 * @return int[]
 */
function dox_pos_trash_group( $id, $in_trash ) {
	$out = array();
	$ref = $in_trash ? dox_pos_trash_time( $id ) : 0;
	foreach ( array_merge( array( (int) $id ), dox_pos_lang_translation_ids( $id ) ) as $gid ) {
		if ( 'product' !== get_post_type( $gid ) || ( 'trash' === get_post_status( $gid ) ) !== $in_trash ) {
			continue;
		}
		// Al restaurar, solo vuelven las traducciones que se fueron junto con este producto: una que alguien mandó sola antes se queda donde está.
		if ( $in_trash && (int) $gid !== (int) $id ) {
			$when = dox_pos_trash_time( $gid );
			if ( ! $ref || ! $when || abs( $when - $ref ) > 60 ) {
				continue;
			}
		}
		$out[] = (int) $gid;
	}
	return $out;
}

/**
 * Cuándo se mandó un producto a la papelera (la hora que guarda WordPress, o la nuestra si falta). 0 si no se sabe.
 *
 * @param int $id Producto en la papelera.
 * @return int
 */
function dox_pos_trash_time( $id ) {
	$when = (int) get_post_meta( (int) $id, '_wp_trash_meta_time', true );
	if ( ! $when ) {
		$rec  = get_post_meta( (int) $id, DOX_POS_TRASH_META, true );
		$when = is_array( $rec ) ? (int) ( $rec['time'] ?? 0 ) : 0;
	}
	return $when;
}

/**
 * Lo que impide mandar el producto a la papelera ahora: un apartado o pedido abierto que lo lleva, o alguien
 * pagándolo en la web en este momento. null si está libre.
 *
 * @param int[] $group    El producto y sus traducciones.
 * @param int[] $variations Sus variaciones.
 * @return WP_Error|null
 */
function dox_pos_trash_reserved_error( $group, $variations ) {
	$res  = array_merge( dox_pos_variations_reserved( $group, '_product_id' ), $variations ? dox_pos_variations_reserved( $variations ) : array() );
	$list = array_values( array_unique( array_filter( $res, fn( $x ) => '#' !== $x ) ) );
	if ( $list ) {
		/* translators: %s: order numbers */
		return new WP_Error( 'dox_pos_papelera_reservada', sprintf( __( 'It cannot go to the trash now: it is in an open order or layaway (%s). Finish or cancel it first.', 'dox-pos' ), implode( ', ', array_slice( $list, 0, 5 ) ) ) );
	}
	if ( $res ) {
		return new WP_Error( 'dox_pos_papelera_reservada', __( 'It cannot go to the trash now: someone is paying for it in the store. Try again in a few minutes.', 'dox-pos' ) );
	}
	return null;
}

/**
 * Mandar un producto a la papelera, o decir qué pasaría si se mandara (action preview, trash).
 *
 * @param int   $id   Producto.
 * @param array $data action (preview, trash) y confirm (la huella de preview, al mandarlo).
 * @return array|WP_Error
 */
function dox_pos_product_trash( $id, $data ) {
	$id = (int) $id;
	$p  = wc_get_product( $id );
	if ( ! $p || 'product' !== get_post_type( $id ) ) {
		return new WP_Error( 'dox_pos_papelera', __( 'That product is not in the store.', 'dox-pos' ) );
	}
	if ( ! EMPTY_TRASH_DAYS ) {
		return new WP_Error( 'dox_pos_papelera_apagada', __( 'The trash is turned off in this store, so removing a product would delete it for good. Delete it from WooCommerce if that is what you want.', 'dox-pos' ) );
	}
	if ( 'trash' === $p->get_status() ) {
		return new WP_Error( 'dox_pos_papelera_ya', __( 'That product is already in the trash.', 'dox-pos' ) );
	}
	if ( dox_pos_lang_main_id( $id ) !== $id ) {
		return new WP_Error( 'dox_pos_papelera', __( 'Open the product in the main language of the store to remove it.', 'dox-pos' ) );
	}
	$group = dox_pos_trash_group( $id, false );
	foreach ( $group as $gid ) {
		if ( ! dox_pos_trash_allowed( $gid ) ) {
			return new WP_Error( 'dox_pos_sin_permiso', __( 'You do not have permission to remove this product.', 'dox-pos' ), array( 'status' => 403 ) );
		}
	}
	$action = is_scalar( $data['action'] ?? '' ) ? sanitize_key( (string) ( $data['action'] ?? '' ) ) : '';
	if ( 'preview' !== $action && 'trash' !== $action ) {
		return new WP_Error( 'dox_pos_papelera', __( 'That action is not valid.', 'dox-pos' ) );
	}
	$vars  = $p->is_type( 'variable' ) ? array_map( 'intval', $p->get_children() ) : array();
	$error = dox_pos_trash_reserved_error( $group, $vars );
	if ( $error ) {
		return $error;
	}
	$rows  = dox_pos_trash_stock_rows( $p );
	$units = (int) array_sum( array_column( $rows, 'units' ) );
	// Las ventas que ya tuvo: sus pedidos no se tocan, pero sus líneas se quedan sin producto al que volver mientras esté en la papelera.
	$past  = array_values( array_diff( array_map( fn( $s ) => str_replace( 'wc-', '', $s ), array_keys( wc_get_order_statuses() ) ), array( 'pending', 'on-hold', 'cancelled', 'failed', 'checkout-draft' ) ) );
	$sales = count( dox_pos_variations_orders( $group, $past, '_product_id' ) );
	$parts = array( 'id:' . $id, 'status:' . $p->get_status(), 'group:' . implode( ',', $group ), 'vars:' . count( $vars ), 'sales:' . $sales );
	foreach ( $rows as $r ) {
		$parts[] = $r['product']->get_id() . ':' . $r['units'];
	}
	sort( $parts );
	$preview = array(
		'id'           => $id,
		'name'         => $p->get_name(),
		'sku'          => $p->get_sku( 'edit' ),
		'status'       => $p->get_status(),
		'variations'   => count( $vars ),
		'units'        => $units,
		'sales'        => $sales,
		'translations' => count( $group ) - 1,
		'days'         => (int) EMPTY_TRASH_DAYS,
		'fingerprint'  => substr( sha1( implode( '|', $parts ) ), 0, 16 ),
	);
	if ( 'preview' === $action ) {
		return $preview;
	}
	$confirm = is_scalar( $data['confirm'] ?? '' ) ? sanitize_key( (string) ( $data['confirm'] ?? '' ) ) : '';
	if ( '' === $confirm || ! hash_equals( $preview['fingerprint'], $confirm ) ) {
		return new WP_Error( 'dox_pos_papelera_cambio', __( 'The product changed while you were looking (units, orders or layaways). Open it again and review.', 'dox-pos' ) );
	}
	$user = dox_pos_actor();
	$done = array();
	$now  = time();
	foreach ( $group as $gid ) {
		$was = get_post_status( $gid );
		if ( 'trash' === $was ) {
			// Un plugin de idiomas ya la mandó junto con la principal: no es un fallo, solo se apunta.
			$was = (string) get_post_meta( $gid, '_wp_trash_meta_status', true );
		} elseif ( ! wp_trash_post( $gid ) || 'trash' !== get_post_status( $gid ) ) {
			foreach ( array_reverse( $done ) as $back ) { // Si una traducción no se pudo, ninguna: lo ya hecho vuelve.
				dox_pos_untrash_keep_status( $back );
				delete_post_meta( $back, DOX_POS_TRASH_META );
			}
			return new WP_Error( 'dox_pos_papelera_fallo', __( 'The product could not be moved to the trash, and nothing was changed.', 'dox-pos' ) );
		}
		$done[] = $gid;
		update_post_meta( $gid, DOX_POS_TRASH_META, array( 'user' => (int) $user->ID, 'name' => (string) $user->display_name, 'time' => $now, 'units' => $units, 'was' => (string) $was ) );
	}
	dox_pos_trash_log_add( $id, 'trash', $units );
	dox_pos_trash_ledger( 'trash', $rows, $p );
	dox_pos_trash_done( $done, 'dox_pos_product_trashed' );
	return array( 'id' => $id, 'name' => $preview['name'], 'units' => $units, 'days' => $preview['days'], 'trashed' => count( $done ) );
}

/**
 * Trae de vuelta un producto de la papelera (y sus traducciones), con el estado que tenía al irse.
 *
 * @param int $id Producto.
 * @return array|WP_Error
 */
function dox_pos_product_restore( $id ) {
	$id = (int) $id;
	if ( 'product' !== get_post_type( $id ) || 'trash' !== get_post_status( $id ) ) {
		return new WP_Error( 'dox_pos_papelera', __( 'That product is not in the trash.', 'dox-pos' ) );
	}
	$group = dox_pos_trash_group( $id, true );
	foreach ( $group as $gid ) {
		if ( ! dox_pos_trash_allowed( $gid ) ) {
			return new WP_Error( 'dox_pos_sin_permiso', __( 'You do not have permission to restore this product.', 'dox-pos' ), array( 'status' => 403 ) );
		}
	}
	// WooCommerce, al restaurar, cambiaría en silencio el código de quien lo repite: mejor decirlo.
	foreach ( $group as $gid ) {
		$bad = dox_pos_trash_sku_taken( $gid );
		if ( '' !== $bad ) {
			/* translators: %s: SKU */
			return new WP_Error( 'dox_pos_papelera_sku', sprintf( __( 'It cannot be restored: the SKU %s is now used by another product. Change that one first.', 'dox-pos' ), $bad ) );
		}
	}
	$done = array();
	foreach ( $group as $gid ) {
		if ( 'trash' !== get_post_status( $gid ) ) {
			$done[] = $gid; // Un plugin de idiomas ya la trajo de vuelta junto con la principal.
			delete_post_meta( $gid, DOX_POS_TRASH_META );
			continue;
		}
		if ( ! dox_pos_untrash_keep_status( $gid ) ) {
			foreach ( array_reverse( $done ) as $back ) {
				wp_trash_post( $back );
			}
			return new WP_Error( 'dox_pos_papelera_fallo', __( 'The product could not be restored, and nothing was changed.', 'dox-pos' ) );
		}
		$done[] = $gid;
		delete_post_meta( $gid, DOX_POS_TRASH_META ); // Si después se manda desde wp-admin, no debe salir quién y cuántas unidades de esta vez.
	}
	$p     = wc_get_product( $id );
	$rows  = $p ? dox_pos_trash_stock_rows( $p ) : array();
	$units = (int) array_sum( array_column( $rows, 'units' ) );
	dox_pos_trash_log_add( $id, 'restore', $units );
	if ( $p ) {
		dox_pos_trash_ledger( 'untrash', $rows, $p );
	}
	dox_pos_trash_done( $done, 'dox_pos_product_restored' );
	return array( 'id' => $id, 'name' => $p ? $p->get_name() : '', 'units' => $units, 'status' => get_post_status( $id ), 'restored' => count( $done ) );
}

/**
 * Restaura un producto con el estado que tenía al irse a la papelera (publicado, oculto, borrador). WordPress 5.6
 * lo deja en borrador y WooCommerce lo corrige, pero se asegura aquí por si cambia.
 *
 * @param int $id Producto.
 * @return bool
 */
function dox_pos_untrash_keep_status( $id ) {
	$keep = function ( $status, $post_id, $previous ) {
		return in_array( get_post_type( $post_id ), array( 'product', 'product_variation' ), true ) && in_array( $previous, array( 'publish', 'private', 'draft', 'pending', 'future' ), true ) ? $previous : $status;
	};
	add_filter( 'wp_untrash_post_status', $keep, 20, 3 );
	$ok = wp_untrash_post( (int) $id );
	remove_filter( 'wp_untrash_post_status', $keep, 20 );
	return (bool) $ok && 'trash' !== get_post_status( (int) $id );
}

/**
 * El primer código (SKU) de un producto en la papelera que otro producto ya usa; '' si ninguno.
 *
 * @param int $id Producto en la papelera.
 * @return string
 */
function dox_pos_trash_sku_taken( $id ) {
	$ids = array( (int) $id );
	foreach ( get_posts( array( 'post_type' => 'product_variation', 'post_parent' => (int) $id, 'post_status' => 'trash', 'fields' => 'ids', 'numberposts' => -1 ) ) as $vid ) {
		$ids[] = (int) $vid;
	}
	foreach ( $ids as $one ) {
		$sku = (string) get_post_meta( $one, '_sku', true );
		if ( '' === $sku ) {
			continue;
		}
		$other = (int) wc_get_product_id_by_sku( $sku ); // Solo mira lo que no está en la papelera.
		if ( $other && $other !== $one ) {
			return $sku;
		}
	}
	return '';
}

/**
 * Añade un hecho al historial del producto (_dox_pos_trash_log): quién, cuándo y cuántas unidades llevaba. Guarda los últimos 30.
 *
 * @param int    $id    Producto.
 * @param string $event trash | restore.
 * @param int    $units Unidades que llevaba.
 */
function dox_pos_trash_log_add( $id, $event, $units ) {
	$user = dox_pos_actor();
	$log  = get_post_meta( (int) $id, DOX_POS_TRASH_LOG_META, true );
	$log  = is_array( $log ) ? $log : array();
	$log[] = array( 'event' => (string) $event, 'user' => (int) $user->ID, 'name' => (string) $user->display_name, 'time' => time(), 'units' => (int) $units );
	update_post_meta( (int) $id, DOX_POS_TRASH_LOG_META, array_slice( $log, -30 ) );
}

/**
 * Apunta en el kardex que el producto se fue a la papelera o volvió: una fila por cada quien lleva unidades, y si no
 * lleva ninguna, una del producto. Con cambio 0: las unidades se quedan con el producto, no se descuentan.
 *
 * @param string     $reason trash | untrash.
 * @param array[]    $rows   Lo que devolvió dox_pos_trash_stock_rows().
 * @param WC_Product $p      El producto.
 */
function dox_pos_trash_ledger( $reason, $rows, $p ) {
	if ( ! $rows ) {
		dox_pos_stock_log_event( $reason, $p, null, '' );
		return;
	}
	foreach ( $rows as $r ) {
		$note = 'trash' === $reason ? __( 'The units stay with the product: restoring it brings them back.', 'dox-pos' ) : __( 'The units count again.', 'dox-pos' );
		dox_pos_stock_log_event( $reason, $r['product'], $r['units'], $note );
	}
}

/**
 * Lo que se limpia después de mandar un producto a la papelera o de traerlo de vuelta: los cachés de la tienda y el
 * de la caja, y el aviso a los añadidos.
 *
 * @param int[]  $ids    Los productos.
 * @param string $action dox_pos_product_trashed o dox_pos_product_restored.
 */
function dox_pos_trash_done( $ids, $action ) {
	dox_pos_pool_forget();
	delete_transient( 'dox_pos_product_form' );
	delete_transient( 'dox_pos_variation_taxes' );
	foreach ( $ids as $pid ) {
		wc_delete_product_transients( $pid );
		do_action( 'litespeed_purge_post', $pid );
		do_action( $action, $pid ); // Los añadidos la siguen (una vez por producto, las traducciones también).
	}
}

/**
 * La condición SQL de la papelera: productos del idioma principal y, con algo escrito, los que lo llevan en el
 * nombre, en su código o en el de una de sus tallas (WooCommerce manda las variaciones a la papelera con el producto
 * y les deja el código). Las tildes no cuentan: lo resuelve el cotejamiento de la base.
 *
 * @param string $q Lo que se escribió; vacío, toda la papelera.
 * @return string Ya preparada.
 */
function dox_pos_trash_where( $q = '' ) {
	global $wpdb;
	$where = "p.post_type = 'product' AND p.post_status = 'trash'" . dox_pos_lang_where( 'p' );
	if ( '' === $q ) {
		return $where;
	}
	$like = '%' . $wpdb->esc_like( $q ) . '%';
	return $where . ' AND ( ' . dox_pos_title_like( $q ) . $wpdb->prepare( " OR EXISTS ( SELECT 1 FROM {$wpdb->postmeta} s WHERE s.post_id = p.ID AND s.meta_key = '_sku' AND s.meta_value LIKE %s ) OR p.ID IN ( SELECT v.post_parent FROM {$wpdb->posts} v JOIN {$wpdb->postmeta} vm ON vm.post_id = v.ID AND vm.meta_key = '_sku' AND vm.meta_value LIKE %s WHERE v.post_type = 'product_variation' ) )", $like, $like );
}

/**
 * Los productos de la papelera (los del idioma principal), el que se fue hace menos tiempo primero; entre los que
 * se fueron en el mismo segundo, el de id mayor. Se sigue desde un cursor (hora e id del último que ya se tiene) y
 * no desde un número de fila: restaurar uno a mitad de la lista no salta ni repite ninguno.
 *
 * @param int    $limit Cuántos como máximo.
 * @param string $q     Nombre o código; vacío, todos.
 * @param string $after Cursor "hora-id"; vacío, desde el principio.
 * @param string $next  Sale con el cursor para los siguientes, o '' si no hay más.
 * @return array[]
 */
function dox_pos_trashed_products( $limit = 50, $q = '', $after = '', &$next = '' ) {
	global $wpdb;
	$limit  = max( 1, (int) $limit );
	$having = '';
	if ( preg_match( '/^(\d+)-(\d+)$/', (string) $after, $m ) ) {
		$having = $wpdb->prepare( ' HAVING ( stamp < %d OR ( stamp = %d AND p.ID < %d ) )', $m[1], $m[1], $m[2] );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Las partes variables salen ya preparadas de dox_pos_trash_where() y de arriba.
	$rows = $wpdb->get_results( "SELECT p.ID, COALESCE( MAX( CAST( t.meta_value AS UNSIGNED ) ), 0 ) AS stamp FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_wp_trash_meta_time' WHERE " . dox_pos_trash_where( $q ) . " GROUP BY p.ID{$having} ORDER BY stamp DESC, p.ID DESC LIMIT " . ( $limit + 1 ) );
	$next = '';
	if ( count( $rows ) > $limit ) { // Se pide uno de más solo para saber si hay siguientes.
		$rows = array_slice( $rows, 0, $limit );
		$last = end( $rows );
		$next = (int) $last->stamp . '-' . (int) $last->ID;
	}
	$ids = array_map( 'intval', wp_list_pluck( $rows, 'ID' ) );
	// Todo de una vez (entradas, metas, términos y miniaturas), sin consultas por fila.
	_prime_post_caches( $ids, true, true );
	$thumbs = array_filter( array_map( fn( $pid ) => (int) get_post_meta( $pid, '_thumbnail_id', true ), $ids ) );
	if ( $thumbs ) {
		_prime_post_caches( array_values( array_unique( $thumbs ) ), false, true );
	}
	$out = array();
	$now = time();
	foreach ( $ids as $pid ) {
		$p = wc_get_product( $pid );
		if ( ! $p ) {
			continue;
		}
		$rec  = get_post_meta( $pid, DOX_POS_TRASH_META, true );
		$rec  = is_array( $rec ) ? $rec : array();
		$when = (int) get_post_meta( $pid, '_wp_trash_meta_time', true );
		if ( $when && ! empty( $rec['time'] ) && abs( (int) $rec['time'] - $when ) > 60 ) {
			$rec = array(); // Un registro de otra vez: no es de este envío a la papelera.
		}
		$was  = (string) get_post_meta( $pid, '_wp_trash_meta_status', true );
		$out[] = array(
			'id'        => $pid,
			'name'      => $p->get_name(),
			'sku'       => $p->get_sku( 'edit' ),
			'type'      => $p->get_type(),
			'image'     => $p->get_image_id() ? wp_get_attachment_image_url( $p->get_image_id(), 'woocommerce_thumbnail' ) : '',
			'was'       => $was,
			'hidden'    => dox_pos_is_hidden( $pid, $was ),
			'by'        => (string) ( $rec['name'] ?? '' ), // Vacío si lo mandó alguien desde wp-admin: no hay registro nuestro.
			'units'     => isset( $rec['units'] ) ? (int) $rec['units'] : null,
			'date'      => $when ? wp_date( 'd/m/Y H:i', $when ) : '',
			'days_left' => $when ? max( 0, (int) ceil( ( $when + (int) EMPTY_TRASH_DAYS * DAY_IN_SECONDS - $now ) / DAY_IN_SECONDS ) ) : null,
		);
	}
	return $out;
}

/**
 * La lista de la papelera para la caja, con los días que WordPress la guarda. total es toda la papelera y found lo
 * que coincide con la búsqueda; next, el cursor para "Ver más".
 *
 * @param string $q     Nombre o código; vacío, todos.
 * @param string $after Cursor de la página anterior.
 * @return array
 */
function dox_pos_trash_list( $q = '', $after = '' ) {
	$q     = mb_substr( trim( (string) $q ), 0, 100 );
	$next  = '';
	$items = dox_pos_trashed_products( 50, $q, $after, $next );
	$total = max( count( $items ), dox_pos_trash_count() );
	$found = '' === $q ? $total : dox_pos_trash_count( $q );
	return array( 'items' => $items, 'total' => $total, 'shown' => count( $items ), 'days' => (int) EMPTY_TRASH_DAYS, 'found' => $found, 'next' => $next );
}

/**
 * Cuántos productos hay en la papelera (para el aviso "Papelera (3)" de la lista de Productos), o cuántos de ellos
 * coinciden con una búsqueda.
 *
 * @param string $q Nombre o código; vacío, todos.
 * @return int
 */
function dox_pos_trash_count( $q = '' ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- La condición sale ya preparada de dox_pos_trash_where().
	return (int) $wpdb->get_var( "SELECT COUNT( DISTINCT p.ID ) FROM {$wpdb->posts} p WHERE " . dox_pos_trash_where( $q ) );
}
