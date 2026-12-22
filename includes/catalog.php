<?php
/**
 * El buscador: productos y variaciones con foto, precio y existencias.
 *
 * Usa el mismo motor de búsqueda que el administrador de WooCommerce
 * (nombre, descripción y SKU, incluyendo el SKU de cada variación).
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Busca y devuelve productos agrupados, con sus variaciones.
 *
 * @param string $term  Lo que se escribió.
 * @param int    $limit Cuántos productos como máximo.
 * @return array
 */
function dox_pos_search( $term, $limit = 20 ) {
	$term = trim( (string) $term );
	if ( mb_strlen( $term ) < 2 ) {
		return array();
	}
	// Primero los que se llaman así (WooCommerce corta por orden alfabético y "Vestido Ella"
	// se quedaba fuera detrás de cuarenta "Body vestido"), después el resto del buscador.
	$ids   = dox_pos_title_matches( $term, $limit );
	$store = WC_Data_Store::load( 'product' );
	$ids   = array_merge( $ids, $store->search_products( $term, '', true, false, $limit * 4 ) );

	// Precargar posts para resolver padres y títulos del ranking sin consultas por cada ID.
	$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	if ( $ids ) {
		_prime_post_caches( $ids, false, false );
	}

	// Una variación encontrada por su SKU representa a su producto padre; se respeta el orden en que salieron.
	// En una tienda en varios idiomas, lo encontrado en otro idioma cuenta como su ficha principal.
	$parents = array();
	foreach ( $ids as $id ) {
		$pid = dox_pos_lang_main_id( dox_pos_parent_id( $id ) );
		if ( $pid ) {
			$parents[ $pid ] = true;
		}
	}

	// Los que se llaman como lo que se escribió van primero: WooCommerce devuelve por orden
	// alfabético y "Vestido Ella" saldría detrás de todos los "Body vestido". Se ordena por
	// el título antes de cargar cada producto, que es lo caro.
	$parent_keys = array_keys( $parents );
	if ( $parent_keys ) {
		_prime_post_caches( $parent_keys, false, false );
	}
	$ranked = dox_pos_rank( $parent_keys, $term );
	$slice  = array_slice( $ranked, 0, $limit );
	dox_pos_prime_products( $slice );

	$out = array();
	foreach ( $slice as $pid ) {
		$item = dox_pos_format_product( $pid );
		if ( $item ) {
			$out[] = $item;
		}
	}
	return $out;
}

/**
 * El catálogo entero por orden alfabético, de veinte en veinte y con la forma de una búsqueda: lo que
 * Inventario enseña antes de buscar nada, cargando más al llegar abajo. Solo los publicados.
 *
 * @param int $page Página (1...).
 * @param int $per  Cuántos por página.
 * @return array items, page, more, total
 */
function dox_pos_catalog_page( $page = 1, $per = 20 ) {
	global $wpdb;
	$page  = max( 1, (int) $page );
	$per   = max( 1, min( 50, (int) $per ) );
	$lang  = dox_pos_lang_where( 'p' ); // En una tienda en varios idiomas, solo los del principal.
	$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND p.post_status = 'publish'{$lang}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $lang lo arma dox_pos_lang_where().
	$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND p.post_status = 'publish'{$lang} ORDER BY p.post_title ASC, p.ID ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $lang lo arma dox_pos_lang_where().
			$per,
			( $page - 1 ) * $per
		)
	);
	$ids = array_map( 'intval', (array) $ids );
	dox_pos_prime_products( $ids );
	$items = array();
	foreach ( $ids as $id ) {
		$item = dox_pos_format_product( $id );
		if ( $item ) {
			$items[] = apply_filters( 'dox_pos_catalog_item', $item, $id, 'catalog' ); // Los añadidos le ponen sus marcas (el Pro: nolang).
		}
	}
	return array( 'items' => $items, 'page' => $page, 'more' => $page * $per < $total, 'total' => $total );
}

/**
 * Productos publicados cuyo título contiene lo escrito, tal cual.
 *
 * @param string $term  Lo que se escribió.
 * @param int    $limit Cuántos como máximo.
 * @return int[]
 */
function dox_pos_title_matches( $term, $limit ) {
	global $wpdb;
	$like = '%' . $wpdb->esc_like( $term ) . '%';
	$lang = dox_pos_lang_where( 'p' );
	$ids  = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.post_title LIKE %s{$lang} ORDER BY p.post_title ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $lang lo arma dox_pos_lang_where().
			$like,
			$limit
		)
	);
	return array_map( 'intval', $ids );
}

/**
 * El producto padre de un ID que puede ser una variación, sin cargar el objeto entero.
 *
 * @param int $id ID de producto o de variación.
 * @return int
 */
function dox_pos_parent_id( $id ) {
	$post = get_post( $id );
	if ( ! $post ) {
		return 0;
	}
	return 'product_variation' === $post->post_type ? (int) $post->post_parent : (int) $post->ID;
}

/**
 * Ordena IDs de producto por lo que se parece su título a lo escrito.
 *
 * @param int[]  $ids  IDs de producto, en el orden en que salieron.
 * @param string $term Lo que se escribió.
 * @return int[]
 */
function dox_pos_rank( $ids, $term ) {
	$q     = dox_pos_fold( $term );
	$words = array_filter( explode( ' ', $q ) );
	$rows  = array();
	foreach ( $ids as $i => $pid ) {
		$name  = dox_pos_fold( get_the_title( $pid ) );
		$score = 0;
		if ( 0 === strpos( $name, $q ) ) {
			$score = 3; // Empieza igual.
		} elseif ( false !== strpos( $name, $q ) ) {
			$score = 2; // Lo contiene entero.
		} else {
			$score = 1;
			foreach ( $words as $w ) {
				if ( false === strpos( $name, $w ) ) {
					$score = 0; // Alguna palabra solo está en la descripción o en el SKU.
					break;
				}
			}
		}
		$rows[] = array( $pid, $score, $i );
	}
	usort(
		$rows,
		function ( $a, $b ) {
			return ( $b[1] <=> $a[1] ) ?: ( $a[2] <=> $b[2] );
		}
	);
	return array_column( $rows, 0 );
}

/**
 * Minúsculas y sin tildes, para comparar.
 *
 * @param string $s Texto.
 * @return string
 */
function dox_pos_fold( $s ) {
	return trim( preg_replace( '/\s+/', ' ', mb_strtolower( remove_accents( (string) $s ) ) ) );
}

/**
 * Precarga en bloque los posts, metas, términos, variaciones, miniaturas, bolsas compartidas y
 * etiquetas de atributos de un lote de productos padre para evitar consultas N+1 al formatear.
 *
 * @param int[] $parent_ids IDs de productos padre.
 */
function dox_pos_prime_products( $parent_ids ) {
	global $wpdb;
	$parent_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $parent_ids ) ) ) );
	if ( ! $parent_ids ) {
		return;
	}
	_prime_post_caches( $parent_ids, true, true );

	$in = implode( ',', $parent_ids );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in solo contiene enteros validados con intval().
	$var_rows       = $wpdb->get_results( "SELECT ID, post_parent FROM {$wpdb->posts} WHERE post_parent IN ({$in}) AND post_type = 'product_variation' AND post_status = 'publish' ORDER BY menu_order ASC, ID ASC", ARRAY_A );
	$vars_by_parent = array();
	$all_var_ids    = array();
	foreach ( (array) $var_rows as $r ) {
		$vid = (int) $r['ID'];
		$pid = (int) $r['post_parent'];
		$all_var_ids[]          = $vid;
		$vars_by_parent[ $pid ][] = $vid;
	}
	if ( $all_var_ids ) {
		_prime_post_caches( $all_var_ids, false, true );
	}

	// Precargar miniaturas de los productos padre.
	$thumb_ids = array();
	foreach ( $parent_ids as $pid ) {
		$tid = (int) get_post_meta( $pid, '_thumbnail_id', true );
		if ( $tid > 0 ) {
			$thumb_ids[] = $tid;
		}
	}
	if ( $thumb_ids ) {
		_prime_post_caches( array_values( array_unique( $thumb_ids ) ), false, true );
	}

	// Precargar bolsas compartidas y tallas reales desde los postmeta ya en memoria (0 queries).
	if ( function_exists( 'dox_pos_pool_prime' ) ) {
		dox_pos_pool_prime( $parent_ids, $vars_by_parent );
	}

	// Precargar términos de atributos usados en estas variaciones (1 query por taxonomía).
	if ( $all_var_ids ) {
		$taxes = array();
		foreach ( $all_var_ids as $vid ) {
			foreach ( array_keys( (array) get_post_meta( $vid ) ) as $mk ) {
				if ( 0 === strpos( $mk, 'attribute_pa_' ) ) {
					$taxes[ substr( $mk, 10 ) ] = true;
				}
			}
		}
		if ( $taxes ) {
			dox_pos_prime_attribute_labels( array_keys( $taxes ) );
		}
	}
}

/**
 * Un producto tal como lo entiende la caja.
 *
 * @param int $pid ID del producto padre (o del simple).
 * @return array|null
 */
function dox_pos_format_product( $pid, $any_status = false ) {
	$p = wc_get_product( $pid );
	if ( ! $p || ( ! $any_status && 'publish' !== $p->get_status() ) ) {
		return null;
	}
	$image = $p->get_image_id() ? wp_get_attachment_image_url( $p->get_image_id(), 'woocommerce_thumbnail' ) : '';

	$variations = array();
	if ( $p->is_type( 'variable' ) ) {
		foreach ( $p->get_children() as $vid ) {
			$v = wc_get_product( $vid );
			if ( $v && 'publish' === $v->get_status() ) {
				$variations[] = dox_pos_format_variation( $v, false, $p );
			}
		}
		// Dentro de cada color, las tallas en su orden: las que se añaden al editar se crean al final y salía M antes que S.
		$first = array();
		foreach ( $variations as $i => $v ) {
			$first[ $v['color'] ] = $first[ $v['color'] ] ?? $i;
		}
		$keyed = array();
		foreach ( $variations as $i => $v ) {
			$keyed[] = array( $first[ $v['color'] ], '' !== $v['talla'] ? dox_pos_size_sort_key( $v['talla'] ) : $i, $i, $v );
		}
		usort( $keyed, fn( $a, $b ) => array( $a[0], $a[1], $a[2] ) <=> array( $b[0], $b[1], $b[2] ) );
		$variations = array_column( $keyed, 3 );
	} else {
		$variations[] = dox_pos_format_variation( $p, true );
	}

	return array(
		'id'         => (int) $pid,
		'name'       => $p->get_name(),
		'sku'        => $p->get_sku( 'edit' ),
		'type'       => $p->get_type(),
		'price'      => dox_pos_product_price( $p, 'list' ),
		'image'      => $image ? $image : '',
		'variations' => $variations,
	);
}

/**
 * Una variación (o un producto simple, como talla única).
 *
 * @param WC_Product $v      La variación o el producto.
 * @param bool       $simple Si es un producto simple.
 * @return array
 */
function dox_pos_format_variation( $v, $simple = false, $parent = null ) {
	$talla  = '';
	$color  = '';
	$others = array();
	if ( ! $simple ) {
		foreach ( $v->get_attributes() as $tax => $slug ) {
			$name = dox_pos_attribute_label( $tax, $slug );
			if ( '' === $talla && dox_pos_is_size_attribute( $tax ) ) { // pa_talla, pa_talla-calzado...: cualquiera de talla.
				$talla = $name;
			} elseif ( '' === $color && dox_pos_is_color_attribute( $tax ) ) { // pa_color, o el que se llame como un color.
				$color = $name;
			} else {
				$others[] = $name;
			}
		}
	}
	// Lo que no es talla ni color (una capacidad, un modelo, un material) va entre los dos: "500 ml · Rojo".
	$label = implode( ' · ', array_filter( array_merge( array( $talla ), $others, array( $color ) ) ) );

	// get_manage_stock() devuelve 'parent' cuando la variación hereda el stock del producto: también cuenta.
	$manage = $v->get_manage_stock();
	// La bolsa de su color (unidades compartidas por color, includes/pools.php): lo que queda es lo de la bolsa.
	$pool  = $simple ? '' : dox_pos_pool_key( $v );
	$stock = $manage ? (int) $v->get_stock_quantity() : null;
	if ( '' !== $pool ) {
		$stock = dox_pos_pool_stock( (int) $v->get_parent_id(), $pool );
	}
	// La talla real de la pieza cuando comparte unidades con otras tallas (includes/pools.php).
	$real = $simple ? array( 'real' => false, 'of' => '' ) : dox_pos_real_size( $v );

	return array(
		'id'        => (int) $v->get_id(),
		'sku'       => $v->get_sku( 'edit' ),
		'label'     => $label ? $label : __( 'One size', 'dox-pos' ),
		'talla'     => $talla,
		'color'     => $color,
		'fila'      => '' !== $talla ? $talla : (string) ( $others[0] ?? '' ), // La primera opción: la talla, o la capacidad de un termo.
		'opciones'  => $others, // Lo demás por lo que varía, sin la talla ni el color.
		'price'     => dox_pos_product_price( $v, 'list' ),
		'cost'      => dox_pos_can_see_costs() ? dox_pos_product_cost( $v, $parent ) : null, // Solo para quien administra: la entrada lo propone como costo de compra.
		'stock'     => $stock,
		'status'    => $v->get_stock_status(),
		'shared'    => 'parent' === $manage || '' !== $pool, // Comparte unidades: con todas las tallas del producto, o con las de su color.
		'pool'      => '' !== $pool ? $pool : ( 'parent' === $manage ? '*' : '' ), // Con quién: '*' todas las tallas, la clave del color, o '' (lleva las suyas).
		'pool_name' => '' !== $pool ? dox_pos_pool_name( $v ) : '', // "Coral", o "Coral (grupo 2)" si el color tiene varios grupos.
		'parent'    => $simple ? 0 : (int) $v->get_parent_id(),
		'real'      => $real['real'], // Es la talla de la pieza física.
		'real_of'   => $real['of'],   // O sirve también, y la pieza es de esta otra talla ("18-24 meses").
		// Cuántas prendas hay de cada talla real del grupo y cuál saldría (includes/real-sizes.php); null si no aplica.
		'split'     => $simple ? null : dox_pos_real_info( $v ),
		// Quedan unidades en el grupo, pero ninguna prenda con etiqueta cerca de esta talla.
		'far'       => ! $simple && $stock > 0 && false === dox_pos_real_available( $v ),
	);
}

/**
 * Precarga todos los términos de una o más taxonomías de atributos para resolver
 * dox_pos_attribute_label() en memoria sin llamadas repetidas a get_term_by().
 *
 * @param string[] $taxonomies Taxonomías (pa_talla, pa_color...).
 */
function dox_pos_prime_attribute_labels( $taxonomies ) {
	dox_pos_attribute_label( '', '', (array) $taxonomies );
}

/**
 * El nombre legible de un valor de atributo ("18-24-meses" -> "18-24 meses").
 *
 * @param string        $tax   El atributo (pa_talla, pa_color...).
 * @param string        $slug  El valor guardado en la variación.
 * @param string[]|null $prime Solo precargar taxonomías en el caché estático.
 * @return string
 */
function dox_pos_attribute_label( $tax, $slug, $prime = null ) {
	static $cache = array();
	if ( is_array( $prime ) ) {
		foreach ( $prime as $t ) {
			if ( isset( $cache[ $t ] ) || ! taxonomy_exists( $t ) ) {
				continue;
			}
			$cache[ $t ] = array();
			// lang => '' evita que Polylang for WooCommerce oculte términos de atributos en otros idiomas.
			$terms       = get_terms( array( 'taxonomy' => $t, 'hide_empty' => false, 'lang' => '' ) );
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$cache[ $t ][ $term->slug ] = $term->name;
				}
			}
		}
		return '';
	}
	if ( '' === $slug ) {
		return __( 'Any', 'dox-pos' );
	}
	if ( isset( $cache[ $tax ][ $slug ] ) ) {
		return $cache[ $tax ][ $slug ];
	}
	if ( taxonomy_exists( $tax ) ) {
		$term = get_term_by( 'slug', $slug, $tax );
		if ( $term && ! is_wp_error( $term ) ) {
			if ( isset( $cache[ $tax ] ) ) {
				$cache[ $tax ][ $slug ] = $term->name;
			}
			return $term->name;
		}
	}
	return $slug;
}
