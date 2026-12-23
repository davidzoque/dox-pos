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
const DOX_POS_STOCK_FIX_LOTS   = 'dox_pos_stock_terms_lots'; // La cuenta propia de los lotes: cuáles empezaron y no han terminado.
const DOX_POS_STOCK_FIX_TRIES  = 3;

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
 * ¿Queda alguna talla en existencia en un producto marcado como agotado? Solo puede una con existencias propias
 * (una bolsa, con el total del producto en cero): las que heredan van con el producto.
 *
 * @param WC_Product $p Producto variable.
 * @return bool
 */
function dox_pos_stock_has_child_in_stock( $p ) {
	global $wpdb;
	return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT v.ID FROM {$wpdb->posts} v
			INNER JOIN {$wpdb->postmeta} s ON s.post_id = v.ID AND s.meta_key = '_stock_status' AND s.meta_value <> 'outofstock'
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = v.ID AND m.meta_key = '_manage_stock'
			WHERE v.post_parent = %d AND v.post_type = 'product_variation' AND v.post_status = 'publish' AND ( m.meta_value = 'yes' OR %d = 0 ) LIMIT 1",
			$p->get_id(),
			$p->managing_stock() ? 1 : 0
		)
	);
}

/**
 * Los precios que le tocan a un producto variable, de menor a mayor: los distintos de sus tallas publicadas a la
 * vista, igual que los reúne WooCommerce. Si no queda ninguna a la vista, los de todas: agotado no es sin precio.
 *
 * @param int $product_id Producto variable.
 * @return string[]
 */
function dox_pos_stock_prices( $product_id ) {
	global $wpdb;
	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT m.meta_value AS price, MAX( NOT EXISTS (
				SELECT 1 FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_visibility'
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id AND t.slug = 'outofstock'
				WHERE tr.object_id = v.ID ) ) AS visible
			FROM {$wpdb->posts} v INNER JOIN {$wpdb->postmeta} m ON m.post_id = v.ID AND m.meta_key = '_price' AND m.meta_value <> ''
			WHERE v.post_parent = %d AND v.post_type = 'product_variation' AND v.post_status = 'publish' GROUP BY m.meta_value",
			$product_id
		)
	);
	$seen   = 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ? array_filter( $rows, fn( $row ) => (int) $row->visible > 0 ) : $rows;
	$prices = wp_list_pluck( $seen ? $seen : $rows, 'price' );
	sort( $prices, SORT_NUMERIC );
	return $prices;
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
	if ( ! $p || ! $p->is_type( 'variable' ) ) {
		return;
	}
	if ( ! dox_pos_stock_needs_check( $p ) ) {
		dox_pos_stock_fix_price( $product_id );
		return;
	}
	if ( ! $p->managing_stock() ) { // Su estado puede estar aún por recalcular (WooCommerce lo deja para el final).
		WC_Data_Store::load( 'product-variable' )->sync_stock_status( $p );
	}
	$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' AND post_status IN ('publish','private')", $product_id ) ) );
	// Un producto agotado entero no se toca: con "ocultar agotados" se quedaría sin tallas visibles y sin precio. Si las
	// tallas llevan sus existencias (una bolsa), WooCommerce ya se lo quitó al vender la última: se le devuelve.
	if ( 'outofstock' === $p->get_stock_status() && ! dox_pos_stock_has_child_in_stock( $p ) ) {
		dox_pos_stock_fix_price( $product_id );
		return;
	}
	if ( $p->managing_stock() ) { // Las que heredan el total, con el estado del producto.
		WC_Data_Store::load( 'product-variable' )->sync_managed_variation_stock_status( $p );
	}
	foreach ( $ids as $vid ) {
		clean_post_cache( $vid ); // Todas antes: la regla de cada talla mira las demás del grupo.
	}
	_prime_post_caches( $ids );
	$changed = false;
	foreach ( $ids as $vid ) {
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
	if ( $changed ) {
		clean_post_cache( $product_id ); // Otra petición pudo cambiar el precio mientras tanto.
		wc_delete_product_transients( $product_id );
		WC_Product_Variable::sync( $product_id );
	}
	dox_pos_stock_fix_price( $product_id );
	if ( $changed ) {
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
 * Los productos con el precio rehecho en esta petición, para la última comprobación.
 *
 * @param int  $product_id Uno más (0: ninguno).
 * @param bool $take       Devolverlos y vaciar la lista.
 * @return int[]
 */
function dox_pos_stock_repriced( $product_id = 0, $take = false ) {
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

add_action( 'woocommerce_updated_product_price', 'dox_pos_stock_price_synced', 5 ); // Antes de que WooCommerce (10) olvide sus respuestas guardadas.
/**
 * WooCommerce acaba de rehacer el precio de un producto: borra los _price y los pone uno a uno, sin candado. Con
 * varias ventas a la vez se cruzan y quedan repetidos, desordenados o a medias.
 *
 * @param int $product_id Producto variable (o agrupado: ese no se toca).
 */
function dox_pos_stock_price_synced( $product_id ) {
	if ( 'variable' === WC_Product_Factory::get_product_type( $product_id ) ) {
		dox_pos_stock_repriced( $product_id );
		dox_pos_stock_fix_price( $product_id );
	}
}

add_action( 'shutdown', 'dox_pos_stock_price_last_look', 30 );
/**
 * Al final de la petición, otra mirada: después de rehacer el precio WooCommerce guarda el producto y con él la tabla,
 * y pudo leer los precios a medio escribir por otra petición. En una importación grande basta con la primera.
 */
function dox_pos_stock_price_last_look() {
	$ids = dox_pos_stock_repriced( 0, true );
	if ( count( $ids ) <= 20 ) {
		array_map( 'dox_pos_stock_fix_price', $ids );
	}
}

/**
 * El precio guardado de un producto y su fila en la tabla de precios, de una sola consulta.
 *
 * @param int $product_id Producto.
 * @return array {rows: [meta_id => precio], min, max (null: sin fila en la tabla)}
 */
function dox_pos_stock_price_saved( $product_id ) {
	global $wpdb;
	$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"SELECT m.meta_id, m.meta_value, l.min_price, l.max_price FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_price'
			WHERE p.ID = %d ORDER BY m.meta_id",
			$product_id
		)
	);
	return array(
		'rows' => array_column( array_filter( $rows, fn( $row ) => null !== $row->meta_id ), 'meta_value', 'meta_id' ),
		'min'  => $rows[0]->min_price ?? null,
		'max'  => $rows[0]->max_price ?? null,
	);
}

/**
 * Deja el _price de un producto variable en orden, completo y sin repetir (WooCommerce toma el primero como el mínimo
 * y el último como el máximo), y su tabla de precios con ese mínimo y ese máximo. Si ya está bien son dos consultas.
 * Si no, escribe con candado y vuelve a mirar: WooCommerce puede estar escribiendo lo mismo desde otra petición, sin él.
 *
 * @param int $product_id Producto variable.
 */
function dox_pos_stock_fix_price( $product_id ) {
	$same   = fn( $a, $b ) => abs( (float) $a - (float) $b ) < 0.0001; // La tabla guarda cuatro decimales.
	$lock   = array( 'dox_pos_price_' . (int) $product_id );
	$held   = false;
	$locked = false;
	// Lo recordado puede ser de cuando otra petición iba a medias, y con eso WooCommerce escribe la tabla al guardar.
	wp_cache_delete( $product_id, 'post_meta' );
	try {
		for ( $try = 0; $try < 6; $try++ ) {
			$saved = dox_pos_stock_price_saved( $product_id );
			$rows  = array_values( $saved['rows'] );
			// Si otro plugin decide qué tallas se ven, vale lo que reunió WooCommerce: solo se ordena.
			$prices = has_filter( 'woocommerce_get_children' ) || has_filter( 'woocommerce_variable_children_args' ) ? array() : dox_pos_stock_prices( $product_id );
			if ( ! $prices ) {
				$prices = array_values( array_unique( array_filter( $rows, fn( $price ) => '' !== (string) $price ) ) );
				sort( $prices, SORT_NUMERIC );
			}
			$meta_ok  = count( $rows ) === count( $prices ) && ! array_filter( array_map( fn( $a, $b ) => '' === $a || ! $same( $a, $b ), $rows, $prices ) );
			$table_ok = ! $prices || ( null !== $saved['min'] && null !== $saved['max'] && $same( $saved['min'], reset( $prices ) ) && $same( $saved['max'], end( $prices ) ) );
			if ( $meta_ok && $table_ok ) {
				break;
			}
			if ( ! $held ) { // Con el candado en la mano se vuelve a leer antes de escribir.
				$held   = true;
				$locked = dox_pos_pool_lock_acquire( $lock, 5 );
				continue;
			}
			if ( ! $meta_ok ) {
				foreach ( $prices as $price ) { // Primero los buenos y luego fuera los viejos: nunca se queda sin precio.
					add_post_meta( $product_id, '_price', $price );
				}
				foreach ( array_keys( $saved['rows'] ) as $meta_id ) {
					delete_metadata_by_mid( 'post', (int) $meta_id );
				}
			}
			dox_pos_stock_refresh_lookup( $product_id, $prices );
		}
	} finally {
		if ( $locked ) {
			dox_pos_pool_lock_release( $lock );
		}
	}
}

/**
 * Pone el mínimo y el máximo en la tabla de precios de WooCommerce. Solo esas dos columnas: rehacer la fila entera
 * podría pisar las existencias que otra venta acaba de descontar.
 *
 * @param int      $product_id Producto.
 * @param string[] $prices     Sus precios, de menor a mayor.
 */
function dox_pos_stock_refresh_lookup( $product_id, $prices ) {
	global $wpdb;
	clean_post_cache( $product_id );
	wp_cache_delete( 'lookup_table', 'object_' . $product_id ); // Si WooCommerce cree que la fila ya está bien, no la escribe.
	if ( $prices ) {
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->wc_product_meta_lookup} SET min_price = %f, max_price = %f WHERE product_id = %d", reset( $prices ), end( $prices ), $product_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$store = WC_Data_Store::load( 'product' );
		if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT product_id FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $product_id ) ) && method_exists( $store->get_current_class_name(), 'refresh_product_lookup_table' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$store->refresh_product_lookup_table( $product_id ); // Ni siquiera tenía fila (WooCommerce 10.8 en adelante).
		}
	}
	do_action( 'litespeed_purge_post', $product_id );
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
		delete_option( DOX_POS_STOCK_FIX_LOTS );
	}
}

add_action( 'init', 'dox_pos_stock_fix_once', 30 );
/**
 * Una vez por tienda, para corregir lo que ya quedó mal guardado. Si se quedó pendiente sin nada en la cola (un
 * lote murió), se retoma, como mucho una vez por hora. No se mira si hay uno en marcha: al cortarse el proceso
 * Action Scheduler lo sigue dando por en marcha un rato.
 */
function dox_pos_stock_fix_once() {
	$state = get_option( DOX_POS_STOCK_FIX_OPTION );
	if ( false === $state ) {
		dox_pos_stock_fix_start();
	} elseif ( 'pending' === $state && function_exists( 'as_has_scheduled_action' ) && ! get_transient( 'dox_pos_stock_terms_retry' ) ) {
		set_transient( 'dox_pos_stock_terms_retry', 1, HOUR_IN_SECONDS );
		if ( ! dox_pos_stock_fix_queued() ) {
			dox_pos_stock_fix_resume();
		}
	}
}

/**
 * ¿Hay algún lote esperando en la cola? (Los que ya están en marcha no cuentan.)
 *
 * @param int|null $after Ese lote en concreto (null: cualquiera).
 * @return bool
 */
function dox_pos_stock_fix_queued( $after = null ) {
	$args = array( 'hook' => DOX_POS_STOCK_FIX_HOOK, 'group' => 'dox-pos', 'status' => 'pending', 'per_page' => 1 );
	if ( null !== $after ) {
		$args['args'] = array( (int) $after );
	}
	return function_exists( 'as_get_scheduled_actions' ) && (bool) as_get_scheduled_actions( $args, 'ids' );
}

/**
 * La cuenta de la pasada.
 *
 * @return array {lots: [desde => {tries, next, chained}] sin terminar, end: ya empezó el último lote}
 */
function dox_pos_stock_fix_run() {
	$run = get_option( DOX_POS_STOCK_FIX_LOTS );
	return is_array( $run ) ? $run : array( 'lots' => array(), 'end' => false );
}

/**
 * Vuelve a encolar solo los lotes que no terminaron. El que ya se intentó DOX_POS_STOCK_FIX_TRIES veces se deja,
 * con aviso en el registro. Sin nada pendiente, la pasada se da por hecha.
 */
function dox_pos_stock_fix_resume() {
	$run = dox_pos_stock_fix_run();
	foreach ( $run['lots'] as $after => $lot ) {
		if ( $lot['tries'] < DOX_POS_STOCK_FIX_TRIES ) {
			if ( ! dox_pos_stock_fix_queued( $after ) ) {
				as_enqueue_async_action( DOX_POS_STOCK_FIX_HOOK, array( (int) $after ), 'dox-pos' );
			}
			continue;
		}
		if ( $lot['next'] && ! $lot['chained'] ) { // Murió sin dejar encolado el siguiente.
			as_enqueue_async_action( DOX_POS_STOCK_FIX_HOOK, array( $lot['next'] ), 'dox-pos' );
		}
		wc_get_logger()->warning( sprintf( 'Stock visibility pass: the batch after product #%d did not finish after %d attempts and was skipped.', $after, DOX_POS_STOCK_FIX_TRIES ), array( 'source' => 'dox-pos' ) );
		unset( $run['lots'][ $after ] );
	}
	update_option( DOX_POS_STOCK_FIX_LOTS, $run, false );
	if ( dox_pos_stock_fix_queued() ) {
		return;
	}
	if ( ! $run['lots'] && $run['end'] ) {
		update_option( DOX_POS_STOCK_FIX_OPTION, '1', true );
		delete_option( DOX_POS_STOCK_FIX_LOTS );
	} elseif ( ! $run['lots'] ) {
		dox_pos_stock_fix_start(); // La cadena se cortó sin dejar rastro: desde el principio.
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
	// Antes de trabajar se apunta el lote y se encola el siguiente: si este muere, la pasada sigue y se sabe cuál faltó.
	$after = (int) $after;
	$more  = 20 === count( $ids );
	$run   = dox_pos_stock_fix_run();
	$lot   = $run['lots'][ $after ] ?? array( 'tries' => 0, 'next' => $more ? end( $ids ) : 0, 'chained' => false );
	$chain = $lot['next'] && ! $lot['chained']; // Un reintento no vuelve a encolar lo que ya siguió.
	++$lot['tries'];
	$run['lots'][ $after ] = $lot;
	$run['end']            = $run['end'] || ! $more;
	update_option( DOX_POS_STOCK_FIX_LOTS, $run, false );
	if ( $chain && as_enqueue_async_action( DOX_POS_STOCK_FIX_HOOK, array( $lot['next'] ), 'dox-pos' ) ) {
		$run['lots'][ $after ]['chained'] = true;
		update_option( DOX_POS_STOCK_FIX_LOTS, $run, false );
	}
	dox_pos_stock_sync_many( $ids, true );
	$run = dox_pos_stock_fix_run();
	unset( $run['lots'][ $after ] );
	update_option( DOX_POS_STOCK_FIX_LOTS, $run, false );
	if ( $run['end'] && ! dox_pos_stock_fix_queued() ) {
		dox_pos_stock_fix_resume();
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
