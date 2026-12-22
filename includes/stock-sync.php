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
	try {
		foreach ( (array) $ids as $id ) {
			dox_pos_stock_sync( (int) $id, $force );
		}
	} finally {
		$running = false;
		dox_pos_stock_dirty( 0, true ); // Lo que se marcó al guardar el propio arreglo ya está revisado.
	}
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
	if ( ! $p || ! $p->is_type( 'variable' ) ) {
		return;
	}
	$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' AND post_status IN ('publish','private')", $product_id ) ) );
	if ( $p->managing_stock() ) { // Las que heredan el total, con el estado del producto.
		WC_Data_Store::load( 'product-variable' )->sync_managed_variation_stock_status( $p );
	}
	$changed = false;
	foreach ( $ids as $vid ) {
		clean_post_cache( $vid );
		$v = wc_get_product( $vid );
		if ( ! $v ) {
			continue;
		}
		$out = 'outofstock' === $v->get_stock_status(); // En vista: con la talla real ya contada.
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
	// Sin precio también se rehace: pudo quedarse así aunque los términos ya estén bien.
	if ( $changed || '' === (string) get_post_meta( $product_id, '_price', true ) ) {
		wc_delete_product_transients( $product_id );
		WC_Product_Variable::sync( $product_id );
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
 * Encola la pasada desde el principio (al actualizar el plugin y al cambiar la distancia).
 */
function dox_pos_stock_fix_start() {
	if ( ! function_exists( 'as_enqueue_async_action' ) ) {
		return;
	}
	update_option( DOX_POS_STOCK_FIX_OPTION, 'pending', true );
	if ( ! as_has_scheduled_action( DOX_POS_STOCK_FIX_HOOK, array( 0 ), 'dox-pos' ) ) {
		as_enqueue_async_action( DOX_POS_STOCK_FIX_HOOK, array( 0 ), 'dox-pos' );
	}
}

add_action( 'init', 'dox_pos_stock_fix_once', 30 );
/**
 * Una sola vez por tienda, para corregir lo que ya quedó mal guardado.
 */
function dox_pos_stock_fix_once() {
	if ( false === get_option( DOX_POS_STOCK_FIX_OPTION ) ) {
		dox_pos_stock_fix_start();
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
	dox_pos_stock_sync_many( $ids, true );
	if ( 20 === count( $ids ) ) {
		as_enqueue_async_action( DOX_POS_STOCK_FIX_HOOK, array( end( $ids ) ), 'dox-pos' );
	} else {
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
