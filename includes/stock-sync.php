<?php
/**
 * El "agotado" guardado. WooCommerce escribe en cada variación el término product_visibility=outofstock cuando
 * cambia su estado, y con él decide qué tallas se ven (get_visible_children) y el precio del producto. Ese
 * término se queda viejo en dos casos: el estado calculado (la talla real, includes/real-sizes.php) se miró antes
 * de que la prenda volviera a su talla, o cambió el total del producto y las tallas que lo heredan no se
 * guardaron. Aquí se vuelve a comparar al final de la petición, cuando todo está en su sitio. No toca cantidades.
 *
 * @package DoxPOS
 */

defined( 'ABSPATH' ) || exit;

const DOX_POS_STOCK_FIX_OPTION = 'dox_pos_stock_terms_fix'; // La pasada que corrige lo guardado: pending o 1.
const DOX_POS_STOCK_FIX_HOOK   = 'dox_pos_stock_terms_batch';

/**
 * Los productos por revisar en esta petición.
 *
 * @param int  $product_id Uno más (0: ninguno).
 * @param bool $take       Devolverlos y vaciar la lista.
 * @return int[]
 */
function dox_pos_stock_dirty( $product_id = 0, $take = false ) {
	static $ids = array();
	if ( $product_id > 0 ) {
		$ids[ (int) $product_id ] = (int) $product_id;
	}
	$out = array_values( $ids );
	if ( $take ) {
		$ids = array();
	}
	return $out;
}

/**
 * Cambió el stock o el estado de un producto o de una de sus tallas.
 *
 * @param int|WC_Product $product El producto, o su id (entonces llega el objeto de tercero).
 * @param string         $status  Sin usar.
 * @param WC_Product     $object  El objeto, en los avisos de estado.
 */
function dox_pos_stock_touched( $product, $status = '', $object = null ) {
	$p = $product instanceof WC_Product ? $product : ( $object instanceof WC_Product ? $object : wc_get_product( $product ) );
	if ( $p ) {
		dox_pos_stock_dirty( $p->is_type( 'variation' ) ? $p->get_parent_id() : $p->get_id() );
	}
}
foreach ( array( 'woocommerce_product_set_stock', 'woocommerce_variation_set_stock' ) as $dox_pos_hook ) {
	add_action( $dox_pos_hook, 'dox_pos_stock_touched' );
}
foreach ( array( 'woocommerce_product_set_stock_status', 'woocommerce_variation_set_stock_status' ) as $dox_pos_hook ) {
	add_action( $dox_pos_hook, 'dox_pos_stock_touched', 10, 3 );
}
unset( $dox_pos_hook );

/**
 * Cambió la marca de talla real, sus prendas o la bolsa de una talla.
 *
 * @param mixed  $meta_id Sin usar.
 * @param int    $post_id Variación.
 * @param string $key     Meta.
 */
function dox_pos_stock_meta_touched( $meta_id, $post_id, $key ) {
	if ( in_array( $key, array( DOX_POS_REAL_SIZE_META, DOX_POS_REAL_QTY_META, DOX_POS_POOL_META ), true ) ) {
		dox_pos_stock_dirty( (int) wp_get_post_parent_id( $post_id ) );
	}
}
add_action( 'added_post_meta', 'dox_pos_stock_meta_touched', 10, 3 );
add_action( 'updated_post_meta', 'dox_pos_stock_meta_touched', 10, 3 );
add_action( 'deleted_post_meta', 'dox_pos_stock_meta_touched', 10, 3 );

add_action( 'shutdown', 'dox_pos_stock_flush', 20 );
/**
 * Revisa lo tocado. Si son muchos (una importación), lo que pasa de 20 va en segundo plano.
 */
function dox_pos_stock_flush() {
	$ids = dox_pos_stock_dirty( 0, true );
	if ( ! $ids || ! function_exists( 'wc_get_product' ) ) {
		return;
	}
	if ( count( $ids ) > 20 && function_exists( 'as_enqueue_async_action' ) ) {
		foreach ( array_chunk( array_slice( $ids, 20 ), 20 ) as $chunk ) {
			as_enqueue_async_action( 'dox_pos_stock_terms_sync', array( $chunk ), 'dox-pos' );
		}
		$ids = array_slice( $ids, 0, 20 );
	}
	dox_pos_stock_sync_many( $ids );
}

add_action( 'dox_pos_stock_terms_sync', 'dox_pos_stock_sync_many' );
/**
 * @param int[] $ids   Productos.
 * @param bool  $force Rehacer también el filtro por talla aunque no cambie ningún término (la pasada).
 */
function dox_pos_stock_sync_many( $ids, $force = false ) {
	static $running = false;
	if ( $running ) {
		return;
	}
	$running = true;
	$waiting = dox_pos_stock_dirty( 0, true ); // Lo que ya estaba pendiente.
	$done    = array();
	try {
		foreach ( array_map( 'intval', (array) $ids ) as $id ) {
			try {
				dox_pos_stock_sync( $id, $force );
			} catch ( Throwable $e ) { // Uno que falle no deja sin revisar a los demás.
				wc_get_logger()->warning( sprintf( 'Stock visibility of product #%d could not be updated: %s', $id, $e->getMessage() ), array( 'source' => 'dox-pos' ) );
			}
			$done[] = $id;
		}
	} finally {
		$running = false;
		// Se devuelve lo que no se procesó; lo que se marcó al guardar los ya revisados sobra.
		foreach ( array_diff( array_merge( $waiting, dox_pos_stock_dirty( 0, true ) ), $done ) as $id ) {
			dox_pos_stock_dirty( $id );
		}
	}
}

/**
 * Los precios distintos que tienen guardados unas variaciones.
 *
 * @param int[] $ids Variaciones.
 * @return string[]
 */
function dox_pos_stock_prices( $ids ) {
	global $wpdb;
	if ( ! $ids ) {
		return array();
	}
	$in = implode( ',', array_map( 'intval', $ids ) );
	return $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_price' AND meta_value <> '' AND post_id IN ( $in )" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

/**
 * ¿Puede haber algo que corregir? Con talla real, bolsa o total en el producto, sí. Sin nada de eso el término
 * lo escribe WooCommerce al guardar cada talla: solo se mira si alguno no cuadra con su estado, de una consulta.
 *
 * @param WC_Product $p Producto variable.
 * @return bool
 */
function dox_pos_stock_needs_check( $p ) {
	global $wpdb;
	if ( $p->managing_stock() || dox_pos_real_size_ids( $p->get_id() ) ) {
		return true;
	}
	return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT v.ID FROM {$wpdb->posts} v
			LEFT JOIN {$wpdb->postmeta} s ON s.post_id = v.ID AND s.meta_key = '_stock_status'
			LEFT JOIN {$wpdb->postmeta} b ON b.post_id = v.ID AND b.meta_key = %s
			WHERE v.post_parent = %d AND v.post_type = 'product_variation' AND v.post_status IN ('publish','private')
			AND ( b.meta_value <> '' OR ( COALESCE( s.meta_value, '' ) = 'outofstock' ) <> EXISTS (
				SELECT 1 FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_visibility'
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = 'outofstock'
				WHERE tr.object_id = v.ID ) ) LIMIT 1",
			DOX_POS_POOL_META,
			$p->get_id()
		)
	);
}

/**
 * Deja el término de cada talla igual que su estado calculado, y con él el precio del producto, sus cachés y la
 * tabla del filtro por talla. Se puede repetir sin daño.
 *
 * @param int  $product_id Producto variable.
 * @param bool $force      Ver dox_pos_stock_sync_many().
 */
function dox_pos_stock_sync( $product_id, $force = false ) {
	global $wpdb;
	clean_post_cache( $product_id );
	dox_pos_pool_forget();
	dox_pos_real_forget();
	$p = wc_get_product( $product_id );
	if ( ! $p || ! $p->is_type( 'variable' ) || ! dox_pos_stock_needs_check( $p ) ) {
		return;
	}
	if ( ! $p->managing_stock() ) { // Su estado puede estar aún por recalcular (WooCommerce lo deja para el final).
		WC_Data_Store::load( 'product-variable' )->sync_stock_status( $p );
	}
	// Un producto agotado entero no se toca: con "ocultar agotados" se quedaría sin tallas visibles y sin precio.
	if ( 'outofstock' === $p->get_stock_status() ) {
		return;
	}
	$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' AND post_status IN ('publish','private')", $product_id ) ) );
	if ( $p->managing_stock() ) { // Las que heredan el total, con el estado del producto.
		WC_Data_Store::load( 'product-variable' )->sync_managed_variation_stock_status( $p );
	}
	foreach ( $ids as $vid ) {
		clean_post_cache( $vid ); // Todas antes: la regla de cada talla mira las demás del grupo.
	}
	_prime_post_caches( $ids );
	$changed = false;
	$visible = array();
	foreach ( $ids as $vid ) {
		$v = wc_get_product( $vid );
		if ( ! $v ) {
			continue;
		}
		$out = 'outofstock' === $v->get_stock_status(); // En vista: con la talla real ya contada.
		if ( ! $out || 'yes' !== get_option( 'woocommerce_hide_out_of_stock_items' ) ) {
			$visible[] = $vid;
		}
		if ( $out === has_term( 'outofstock', 'product_visibility', $vid ) ) {
			continue;
		}
		if ( $out ) {
			wp_add_object_terms( $vid, 'outofstock', 'product_visibility' );
		} else {
			wp_remove_object_terms( $vid, 'outofstock', 'product_visibility' );
		}
		$changed = true;
	}
	// Sin precio teniendo tallas a la vista con precio también se rehace, aunque los términos ya estén bien.
	$had = '' !== (string) get_post_meta( $product_id, '_price', true );
	if ( $changed || ( ! $had && dox_pos_stock_prices( $visible ) ) ) {
		wc_delete_product_transients( $product_id );
		WC_Product_Variable::sync( $product_id );
		// Nunca dejar sin precio a un producto que lo tenía: se queda con los de todas sus tallas.
		if ( $had && '' === (string) get_post_meta( $product_id, '_price', true ) ) {
			foreach ( dox_pos_stock_prices( $ids ) as $price ) {
				add_post_meta( $product_id, '_price', $price );
			}
			WC_Data_Store::load( 'product' )->refresh_product_lookup_table( $product_id );
		}
		wc_delete_product_transients( $product_id );
		do_action( 'litespeed_purge_post', $product_id );
	}
	// El filtro por talla guarda su propio "en existencia": WooCommerce rehace las filas del producto en segundo plano.
	if ( ( $changed || $force ) && dox_pos_real_size_ids( $product_id ) && 'yes' === get_option( 'woocommerce_attribute_lookup_enabled' ) ) {
		$store = 'Automattic\WooCommerce\Internal\ProductAttributesLookup\LookupDataStore';
		if ( class_exists( $store ) ) {
			wc_get_container()->get( $store )->on_product_changed( $product_id );
		}
	}
}

/**
 * Encola la pasada desde el principio (al actualizar el plugin y al cambiar la distancia). Solo queda pendiente
 * si de verdad hay una tarea en la cola.
 */
function dox_pos_stock_fix_start() {
	if ( ! function_exists( 'as_enqueue_async_action' ) ) {
		return;
	}
	$queued = as_get_scheduled_actions( array( 'hook' => DOX_POS_STOCK_FIX_HOOK, 'args' => array( 0 ), 'group' => 'dox-pos', 'status' => 'pending', 'per_page' => 1 ), 'ids' );
	if ( $queued || as_enqueue_async_action( DOX_POS_STOCK_FIX_HOOK, array( 0 ), 'dox-pos' ) ) {
		update_option( DOX_POS_STOCK_FIX_OPTION, 'pending', true );
	}
}

add_action( 'init', 'dox_pos_stock_fix_once', 30 );
/**
 * Una vez por tienda, para corregir lo que ya quedó mal guardado. Si se quedó pendiente sin nada en la cola (la
 * tarea murió), se retoma, como mucho una vez por hora.
 */
function dox_pos_stock_fix_once() {
	$state = get_option( DOX_POS_STOCK_FIX_OPTION );
	if ( false === $state ) {
		dox_pos_stock_fix_start();
	} elseif ( 'pending' === $state && function_exists( 'as_has_scheduled_action' ) && ! get_transient( 'dox_pos_stock_terms_retry' ) ) {
		set_transient( 'dox_pos_stock_terms_retry', 1, HOUR_IN_SECONDS );
		if ( ! as_has_scheduled_action( DOX_POS_STOCK_FIX_HOOK, null, 'dox-pos' ) ) {
			dox_pos_stock_fix_start();
		}
	}
}

add_action( DOX_POS_STOCK_FIX_HOOK, 'dox_pos_stock_fix_batch' );
/**
 * Un lote: los productos con tallas reales, y los que tengan una talla en existencia marcada como agotada (con
 * tallas reales o sin ellas).
 *
 * @param int $after Seguir desde este producto.
 */
function dox_pos_stock_fix_batch( $after = 0 ) {
	global $wpdb;
	$ids = array_map(
		'intval',
		$wpdb->get_col(
			$wpdb->prepare(
				"SELECT v.post_parent AS id FROM {$wpdb->posts} v
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = v.ID AND m.meta_key = %s AND m.meta_value = 'yes'
				WHERE v.post_type = 'product_variation' AND v.post_parent > %d
				UNION
				SELECT v.post_parent FROM {$wpdb->posts} v
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = v.ID
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_visibility'
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = 'outofstock'
				LEFT JOIN {$wpdb->postmeta} vs ON vs.post_id = v.ID AND vs.meta_key = '_stock_status'
				LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = v.post_parent AND pm.meta_key = '_manage_stock'
				LEFT JOIN {$wpdb->postmeta} ps ON ps.post_id = v.post_parent AND ps.meta_key = '_stock_status'
				WHERE v.post_type = 'product_variation' AND v.post_parent > %d AND ( vs.meta_value = 'instock' OR ( pm.meta_value = 'yes' AND ps.meta_value = 'instock' ) )
				ORDER BY id LIMIT 20",
				DOX_POS_REAL_SIZE_META,
				(int) $after,
				(int) $after
			)
		)
	);
	// El siguiente lote se encola antes de trabajar: si este muere, la pasada sigue.
	$more = 20 === count( $ids );
	if ( $more ) {
		as_enqueue_async_action( DOX_POS_STOCK_FIX_HOOK, array( end( $ids ) ), 'dox-pos' );
	}
	dox_pos_stock_sync_many( $ids, true );
	if ( ! $more ) {
		update_option( DOX_POS_STOCK_FIX_OPTION, '1', true );
	}
}

add_action( 'update_option_dox_pos_products', 'dox_pos_stock_near_changed', 10, 2 );
add_action( 'add_option_dox_pos_products', 'dox_pos_stock_near_changed', 10, 2 );
/**
 * Al cambiar la distancia (o encenderla o apagarla) cambia qué tallas salen agotadas.
 *
 * @param mixed $old Lo de antes (al crear la opción, su nombre).
 * @param mixed $new Lo de ahora.
 */
function dox_pos_stock_near_changed( $old, $new ) {
	$near = fn( $o ) => (int) ( is_array( $o ) ? ( $o['real_near'] ?? 0 ) : 0 );
	if ( $near( $old ) !== $near( $new ) ) {
		dox_pos_stock_fix_start();
	}
}
