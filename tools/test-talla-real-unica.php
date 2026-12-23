<?php
/**
 * Prueba de la talla real con el ajuste de distancia (includes/real-sizes.php) y del "agotado" guardado
 * (includes/stock-sync.php). Fuera del zip.
 *
 *     wp eval-file tools/test-talla-real-unica.php
 *
 * SOLO en una tienda local de pruebas: crea productos, pedidos, entradas y bajas, cambia ajustes, y al terminar
 * borra los productos y pedidos que creó y deja los ajustes como estaban (las entradas y el kardex quedan).
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) || ! preg_match( '#//(localhost|127\.0\.0\.1|[^/]+\.test)([:/]|$)#', home_url() ) ) {
	echo "Solo en una tienda local de pruebas.\n";
	return;
}

global $wpdb;
wp_set_current_user( 1 );

$pass  = 0;
$fail  = 0;
$check = function ( $name, $cond, $detail = '' ) use ( &$pass, &$fail ) {
	if ( $cond ) {
		$pass++;
		echo "  [OK]   {$name}\n";
	} else {
		$fail++;
		echo "  [FAIL] {$name}" . ( '' !== $detail ? " -> {$detail}" : '' ) . "\n";
	}
};

$made      = array( 'products' => array(), 'orders' => array() );
$old_opt   = get_option( 'dox_pos_products', array() );
$old_hide  = get_option( 'woocommerce_hide_out_of_stock_items' );
$set_near  = function ( $n ) use ( $old_opt ) {
	update_option( 'dox_pos_products', array_merge( (array) $old_opt, array( 'real_near' => $n ) ) );
	dox_pos_pool_forget();
	dox_pos_real_forget();
};
$forget    = function () {
	wp_cache_flush();
	dox_pos_pool_forget();
	dox_pos_real_forget();
};

// La talla: el atributo pa_talla y sus valores.
$sizes = array( '0-6 meses', '6-12 meses', '12-18 meses', '18-24 meses', '2-3 años' );
$extra = array( 'Recién nacido', '2T', '3T', '4T', '5', 'Small', 'Medium', 'Large', 'S/M', 'L/XL', 'Varios', '0- Siempre' );
if ( ! taxonomy_exists( 'pa_talla' ) ) {
	if ( ! wc_attribute_taxonomy_id_by_name( 'talla' ) ) {
		wc_create_attribute( array( 'name' => 'Talla', 'slug' => 'talla' ) );
	}
	register_taxonomy( 'pa_talla', array( 'product', 'product_variation' ), array( 'hierarchical' => false ) );
}
$terms = array();
foreach ( array_merge( $sizes, $extra ) as $s ) {
	$t = get_term_by( 'name', $s, 'pa_talla' );
	if ( ! $t ) {
		$r = wp_insert_term( $s, 'pa_talla' );
		$t = get_term( $r['term_id'], 'pa_talla' );
	}
	$terms[ $s ] = $t;
}

/**
 * Un producto variable: $mode 'parent' (las tallas heredan el total) o 'pool' (bolsa). Devuelve [padre, [talla => id]].
 */
$make = function ( $name, $mode, $labels, $reals, $units, $colors = array( '' ) ) use ( &$terms, &$made ) {
	$p    = new WC_Product_Variable();
	$attr = new WC_Product_Attribute();
	$attr->set_id( wc_attribute_taxonomy_id_by_name( 'talla' ) );
	$attr->set_name( 'pa_talla' );
	$attr->set_options( array_map( fn( $l ) => (int) $terms[ $l ]->term_id, $labels ) );
	$attr->set_visible( true );
	$attr->set_variation( true );
	$attrs = array( $attr );
	if ( array( '' ) !== $colors ) {
		$c = new WC_Product_Attribute();
		$c->set_name( 'Color' );
		$c->set_options( $colors );
		$c->set_visible( true );
		$c->set_variation( true );
		$attrs[] = $c;
	}
	$p->set_attributes( $attrs );
	$p->set_name( $name );
	$p->set_status( 'publish' );
	if ( 'parent' === $mode ) {
		$p->set_manage_stock( true );
		$p->set_stock_quantity( $units );
	}
	$pid = $p->save();
	wp_set_object_terms( $pid, array_map( fn( $l ) => (int) $terms[ $l ]->term_id, $labels ), 'pa_talla' );
	$made['products'][] = $pid;
	$ids                = array();
	foreach ( $colors as $color ) {
		foreach ( $labels as $l ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $pid );
			$v->set_attributes( '' === $color ? array( 'pa_talla' => $terms[ $l ]->slug ) : array( 'pa_talla' => $terms[ $l ]->slug, 'color' => $color ) );
			$v->set_regular_price( '50' );
			$v->set_status( 'publish' );
			if ( 'own' === $mode ) {
				$v->set_manage_stock( true );
				$v->set_stock_quantity( $units );
			}
			if ( 'pool' === $mode ) {
				$v->set_manage_stock( true );
				$v->set_stock_quantity( $units );
				$v->update_meta_data( DOX_POS_POOL_META, 'g' );
			}
			if ( in_array( $l, $reals, true ) && ( '' === $color || $color === $colors[0] ) ) {
				$v->update_meta_data( DOX_POS_REAL_SIZE_META, 'yes' );
			}
			$ids[ trim( $color . ' ' . $l ) ] = $v->save();
		}
	}
	WC_Product_Variable::sync( $pid );
	dox_pos_pool_forget();
	dox_pos_real_forget();
	return array( $pid, $ids );
};

$var    = fn( $id ) => wc_get_product( $id );
$states = function ( $ids ) use ( $var, $forget ) {
	$forget();
	return implode( '', array_map( fn( $id ) => $var( $id )->is_in_stock() && 'instock' === $var( $id )->get_stock_status() ? '1' : '0', $ids ) );
};
$qty    = function ( $pid, $id ) use ( $forget ) {
	$forget();
	$v = wc_get_product( $id );
	return 'parent' === $v->get_manage_stock() ? (int) wc_get_product( $pid )->get_stock_quantity() : (int) $v->get_stock_quantity();
};
$sell   = function ( $id, $n = 1, $hold = false ) use ( &$made, $forget ) {
	$forget();
	$r = dox_pos_create_order(
		array(
			'ref'      => wp_generate_uuid4(),
			'lines'    => array( array( 'id' => $id, 'qty' => $n ) ),
			'payment'  => 'efectivo',
			'customer' => array( 'name' => 'Prueba Talla', 'phone' => '3000000001' ),
		),
		$hold
	);
	if ( is_wp_error( $r ) ) {
		return $r;
	}
	$made['orders'][] = (int) $r['order']['id'];
	return (int) $r['order']['id'];
};

try {
	$S = array( '6-12 meses', '12-18 meses', '18-24 meses', '2-3 años' ); // La real es la primera: 1, 1, 0, 0 con distancia 1.

	foreach ( array( 'parent', 'pool' ) as $mode ) {
		echo "=== {$mode}: 1 unidad, una sola talla real (6-12), distancia 1 ===\n";
		list( $pid, $ids ) = $make( "Talla unica {$mode}", $mode, $S, array( '6-12 meses' ), 1 );
		$set_near( 0 );
		$check( 'distancia 0: todas disponibles', '1111' === $states( $ids ), $states( $ids ) );
		$set_near( 1 );
		$check( 'distancia 1: la real y la de justo al lado sí, las de más allá no', '1100' === $states( $ids ), $states( $ids ) );
		$set_near( 2 );
		$check( 'distancia 2: una más', '1110' === $states( $ids ), $states( $ids ) );
		$set_near( 1 );
		foreach ( array( '', '0', '7' ) as $stale ) {
			update_post_meta( $ids['6-12 meses'], DOX_POS_REAL_QTY_META, $stale );
			$check( "_dox_pos_real_qty viejo '{$stale}' no cuenta", '1100' === $states( $ids ), $states( $ids ) );
		}
		$far  = $var( $ids['18-24 meses'] );
		$near = $var( $ids['12-18 meses'] );
		$check( 'tope de compra: 0 lejos, el del grupo cerca', 0 === (int) $far->get_max_purchase_quantity() && 1 === (int) $near->get_max_purchase_quantity(), $far->get_max_purchase_quantity() . '/' . $near->get_max_purchase_quantity() );
		$check( 'sin reparto ni aviso en la caja (split null)', null === dox_pos_real_info( $far ) && null === dox_pos_real_split( $near ) );

		// Caja.
		$f    = dox_pos_format_product( $pid, true );
		$by   = array_column( $f['variations'], null, 'id' );
		$v_f  = $by[ $ids['18-24 meses'] ];
		$check( 'la caja la recibe agotada', 'outofstock' === $v_f['status'] && null === $v_f['split'] && 'instock' === $by[ $ids['12-18 meses'] ]['status'], $v_f['status'] );
		$r = $sell( $ids['18-24 meses'] );
		$check( 'caja: no vende la lejana', is_wp_error( $r ) && 1 === $qty( $pid, $ids['18-24 meses'] ) );
		$r = $sell( $ids['18-24 meses'], 1, true );
		$check( 'caja: no la aparta', is_wp_error( $r ) );
		$forget();
		$req = new WP_REST_Request( 'POST', '/dox-pos/v1/orders' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( array( 'ref' => wp_generate_uuid4(), 'payment' => 'efectivo', 'lines' => array( array( 'id' => $ids['2-3 años'], 'qty' => 1 ) ) ) ) );
		$res = rest_do_request( $req );
		$check( 'API de la caja: rechaza la lejana', $res->get_status() >= 400 && 1 === $qty( $pid, $ids['2-3 años'] ), (string) $res->get_status() );

		// Web: carrito y checkout.
		$forget();
		if ( null === WC()->cart ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		$attrs = $var( $ids['18-24 meses'] )->get_variation_attributes();
		$added = WC()->cart->add_to_cart( $pid, 1, $ids['18-24 meses'], $attrs );
		$check( 'carrito web: no entra la lejana', ! $added );
		WC()->cart->empty_cart();
		$set_near( 0 ); // Entra con el límite apagado y el checkout la rechaza al encenderlo.
		$added = WC()->cart->add_to_cart( $pid, 1, $ids['18-24 meses'], $attrs );
		$set_near( 1 );
		wc_clear_notices();
		$check( 'checkout: una ya en el carrito se rechaza', $added && dox_pos_pool_cart_errors( WC()->cart, 0, true ) );
		WC()->cart->empty_cart();
		wc_clear_notices();

		// Última unidad por la caja: la cercana, y después cancelar.
		$o = $sell( $ids['12-18 meses'] );
		$check( 'caja: vende la de al lado (última unidad)', ! is_wp_error( $o ) && 0 === $qty( $pid, $ids['12-18 meses'] ) && '0000' === $states( $ids ), is_wp_error( $o ) ? $o->get_error_message() : $states( $ids ) );
		$r = dox_pos_order_action( $o, 'cancel' );
		$check( 'cancelar: vuelve, y la lejana sigue agotada', ! is_wp_error( $r ) && 1 === $qty( $pid, $ids['12-18 meses'] ) && '1100' === $states( $ids ), $states( $ids ) );

		// Apartado y liberar.
		$o = $sell( $ids['12-18 meses'], 1, true );
		$check( 'apartado de la cercana', ! is_wp_error( $o ) && '0000' === $states( $ids ) );
		$r = dox_pos_order_action( $o, 'release' );
		$check( 'liberar el apartado', ! is_wp_error( $r ) && '1100' === $states( $ids ), $states( $ids ) );

		// Devolución y cambio de talla.
		$o     = $sell( $ids['12-18 meses'] );
		$order = wc_get_order( $o );
		$item  = current( $order->get_items() );
		$forget();
		wc_create_refund( array( 'order_id' => $o, 'amount' => 50, 'restock_items' => true, 'line_items' => array( $item->get_id() => array( 'qty' => 1, 'refund_total' => 50 ) ) ) );
		$check( 'devolución al stock', 1 === $qty( $pid, $ids['12-18 meses'] ) && '1100' === $states( $ids ), $states( $ids ) );
		$check( 'cambio de talla: la lejana no, la real sí', is_wp_error( $sell( $ids['18-24 meses'] ) ) && ! is_wp_error( $o2 = $sell( $ids['6-12 meses'] ) ) );
		dox_pos_order_action( $o2, 'cancel' );

		// Venta de la web (pedido pendiente que baja el stock) y cancelación.
		$forget();
		$order = wc_create_order( array( 'status' => 'pending' ) );
		$order->add_product( $var( $ids['12-18 meses'] ), 1 );
		$order->save();
		$made['orders'][] = $order->get_id();
		$order->update_status( 'processing' );
		$check( 'venta web', '0000' === $states( $ids ) );
		$forget();
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$check( 'cancelar la venta web', '1100' === $states( $ids ), $states( $ids ) );

		// Entrada y baja sobre una talla lejana: siguen permitidas (no son ventas).
		$forget();
		$e = dox_pos_create_entry( array( 'ref' => wp_generate_uuid4(), 'lines' => array( array( 'id' => $ids['18-24 meses'], 'qty' => 2 ) ) ) );
		$check( 'entrada a la lejana: suma al grupo', ! is_wp_error( $e ) && 3 === $qty( $pid, $ids['18-24 meses'] ) && '1100' === $states( $ids ), is_wp_error( $e ) ? $e->get_error_message() : $states( $ids ) );
		$forget();
		$w = dox_pos_write_off( array( 'ref' => wp_generate_uuid4(), 'reason' => array_key_first( dox_pos_writeoff_reasons() ), 'lines' => array( array( 'id' => $ids['18-24 meses'], 'qty' => 2 ) ) ) );
		$check( 'baja desde la lejana', ! is_wp_error( $w ) && 1 === $qty( $pid, $ids['18-24 meses'] ), is_wp_error( $w ) ? $w->get_error_message() : '' );

		// Lo que ve la tienda cuando oculta lo agotado.
		update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
		$forget();
		$shown = array_column( wc_get_product( $pid )->get_available_variations(), 'variation_id' );
		$check( 'ficha con "ocultar agotados": las lejanas no salen', ! in_array( $ids['18-24 meses'], $shown, true ) && in_array( $ids['12-18 meses'], $shown, true ), implode( ',', $shown ) );
		update_option( 'woocommerce_hide_out_of_stock_items', $old_hide );
	}

	echo "=== Casos que no cambian ===\n";
	$set_near( 1 );
	list( , $ids ) = $make( 'Sin talla real', 'parent', $S, array(), 1 );
	$check( 'sin talla real: todas disponibles', '1111' === $states( $ids ), $states( $ids ) );
	list( , $ids ) = $make( 'Dos reales', 'parent', $S, array( '6-12 meses', '2-3 años' ), 2 );
	$check( 'dos reales sin repartir: todas disponibles', '1111' === $states( $ids ) && 'unsplit' === dox_pos_real_split( $var( $ids['12-18 meses'] ) )['state'], $states( $ids ) );
	update_post_meta( $ids['6-12 meses'], DOX_POS_REAL_QTY_META, 2 );
	update_post_meta( $ids['2-3 años'], DOX_POS_REAL_QTY_META, 0 );
	$check( 'dos reales repartidas: manda el reparto', '1100' === $states( $ids ), $states( $ids ) );

	echo "=== Real en medio y colores que comparten el total ===\n";
	list( , $ids ) = $make( 'Real en medio', 'pool', $sizes, array( '12-18 meses' ), 3 );
	$check( 'una a cada lado', '01110' === $states( $ids ), $states( $ids ) );
	list( , $ids ) = $make( 'Dos colores', 'parent', array( '6-12 meses', '12-18 meses', '18-24 meses' ), array( '6-12 meses' ), 2, array( 'Rojo', 'Azul' ) );
	$check( 'la misma talla en otro color está a distancia 0', '110110' === $states( $ids ), $states( $ids ) );

	echo "=== Dos líneas del mismo grupo ===\n";
	list( $pid, $ids ) = $make( 'Dos lineas', 'parent', $S, array( '6-12 meses' ), 1 );
	$forget();
	$r = dox_pos_create_order( array( 'ref' => wp_generate_uuid4(), 'payment' => 'efectivo', 'lines' => array( array( 'id' => $ids['6-12 meses'], 'qty' => 1 ), array( 'id' => $ids['12-18 meses'], 'qty' => 1 ) ) ), false );
	$check( 'dos tallas cercanas y una sola unidad: no', is_wp_error( $r ) && 1 === $qty( $pid, $ids['6-12 meses'] ) );

	echo "=== Tallas que antes no sabía ordenar ===\n";
	$orden = array( 'NB', 'Recién nacido', '0-3 meses', '18-24 meses', '2T', '2T/3T', '3T' );
	$keys  = array_map( 'dox_pos_size_sort_key', $orden );
	$s     = $keys;
	sort( $s );
	$check( 'recién nacido, meses y 2T en orden', $keys === $s && max( $keys ) < 8000000, implode( ' ', $keys ) );
	$orden = array( 'XS', 'Small', 'S/M', 'Medium', 'M/L', 'Large', 'L/XL', 'XL' );
	$keys  = array_map( 'dox_pos_size_sort_key', $orden );
	$s     = array_unique( $keys );
	sort( $s );
	$check( 'letras y pares en orden', $keys === $s, implode( ' ', $keys ) );
	$check( '6X entre la 6 y la 7', dox_pos_size_sort_key( '6' ) < dox_pos_size_sort_key( '6X' ) && dox_pos_size_sort_key( '6X' ) < dox_pos_size_sort_key( '7' ) );
	$check( 'chica, mediana, grande', dox_pos_size_sort_key( 'Chica' ) < dox_pos_size_sort_key( 'Mediana' ) && dox_pos_size_sort_key( 'Mediana' ) < dox_pos_size_sort_key( 'Grande' ) );
	$set_near( 1 );
	foreach ( array(
		array( 'recién nacido real', array( 'Recién nacido', '0-6 meses', '6-12 meses' ), 'Recién nacido', '110' ),
		array( '2T/3T', array( '18-24 meses', '2T', '3T', '4T' ), '2T', '1110' ),
		array( 'Small/Medium/Large', array( 'Large', 'Small', 'Medium' ), 'Small', '011' ),
		array( 'S/M y L/XL', array( 'S/M', 'L/XL' ), 'S/M', '11' ),
		array( 'real que no se entiende', array( '6-12 meses', '12-18 meses', '18-24 meses', 'Varios' ), 'Varios', '1111' ),
		array( 'talla que no se entiende', array( '6-12 meses', '12-18 meses', '18-24 meses', 'Varios' ), '6-12 meses', '1101' ),
		array( 'talla única real', array( '0-6 meses', '6-12 meses', '12-18 meses', '0- Siempre' ), '0- Siempre', '1111' ),
		array( 'número suelto junto a tallas T', array( '2T', '3T', '4T', '5' ), '2T', '1111' ),
	) as $c ) {
		list( $name, $labels, $real, $want ) = $c;
		list( , $ids ) = $make( "Orden {$name}", 'parent', $labels, array( $real ), 1 );
		$check( $name, $want === $states( $ids ), $states( $ids ) );
	}
	list( , $ids ) = $make( 'Colores dos reales', 'parent', array( '6-12 meses', '12-18 meses', '18-24 meses', '2-3 años' ), array( '6-12 meses', '2-3 años' ), 1, array( 'Rojo', 'Azul' ) );
	update_post_meta( $ids['Rojo 6-12 meses'], DOX_POS_REAL_QTY_META, 1 );
	update_post_meta( $ids['Rojo 2-3 años'], DOX_POS_REAL_QTY_META, 0 );
	$check( 'dos reales y dos colores: la distancia cuenta tallas', '11001100' === $states( $ids ), $states( $ids ) );

	echo "=== Lo que queda guardado ===\n";
	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
	// Cada talla con el término que le toca, y precio mientras quede alguna.
	$saved = function ( $pid, $ids ) use ( $var, $forget ) {
		dox_pos_stock_flush();
		$forget();
		$bad = array();
		$any = false;
		foreach ( $ids as $l => $id ) {
			$in  = 'outofstock' !== $var( $id )->get_stock_status();
			$any = $any || $in;
			if ( $in === has_term( 'outofstock', 'product_visibility', $id ) ) {
				$bad[] = $l;
			}
		}
		$forget();
		$p     = wc_get_product( $pid );
		// Agotado entero: el sync no lo toca, lo guardado es lo que dejó WooCommerce.
		if ( 'outofstock' === $p->get_stock_status() ) {
			return '';
		}
		$shown = array_map( 'intval', $p->get_visible_children() );
		foreach ( $ids as $l => $id ) {
			if ( in_array( $id, $shown, true ) !== ! has_term( 'outofstock', 'product_visibility', $id ) ) {
				$bad[] = "visible {$l}";
			}
		}
		if ( $any && '' === $p->get_price_html() ) {
			$bad[] = 'sin precio';
		}
		return implode( ', ', $bad );
	};
	$ok = function ( $name, $pid, $ids ) use ( $check, $saved ) {
		$bad = $saved( $pid, $ids );
		$check( $name, '' === $bad, $bad );
	};
	$set_near( 1 );
	foreach ( array(
		'una real, total'  => array( 'parent', array( '6-12 meses' ) ),
		'una real, bolsa'  => array( 'pool', array( '6-12 meses' ) ),
		'dos reales, total' => array( 'parent', array( '6-12 meses', '2-3 años' ) ),
		'dos reales, bolsa' => array( 'pool', array( '6-12 meses', '2-3 años' ) ),
	) as $name => $c ) {
		list( $pid, $ids ) = $make( "Guardado {$name}", $c[0], array( '6-12 meses', '12-18 meses', '18-24 meses', '2-3 años' ), $c[1], 1 );
		if ( 2 === count( $c[1] ) ) {
			update_post_meta( $ids['6-12 meses'], DOX_POS_REAL_QTY_META, 1 );
			update_post_meta( $ids['2-3 años'], DOX_POS_REAL_QTY_META, 0 );
		}
		$id = $ids['12-18 meses'];
		$ok( "{$name}: recién creado", $pid, $ids );
		$o = $sell( $id );
		$ok( "{$name}: venta de la última", $pid, $ids );
		dox_pos_order_action( $o, 'cancel' );
		$ok( "{$name}: cancelación", $pid, $ids );
		$o = $sell( $id, 1, true );
		$ok( "{$name}: apartado", $pid, $ids );
		dox_pos_order_action( $o, 'release' );
		$ok( "{$name}: liberación", $pid, $ids );
		$o    = $sell( $id );
		$item = current( wc_get_order( $o )->get_items() );
		dox_pos_stock_flush();
		$forget();
		wc_create_refund( array( 'order_id' => $o, 'amount' => 50, 'restock_items' => true, 'line_items' => array( $item->get_id() => array( 'qty' => 1, 'refund_total' => 50 ) ) ) );
		$ok( "{$name}: devolución", $pid, $ids );
		$o = $sell( $id );
		dox_pos_stock_flush();
		$forget();
		$e = dox_pos_create_entry( array( 'ref' => wp_generate_uuid4(), 'lines' => array( array( 'id' => $id, 'qty' => 1 ) ) ) );
		$ok( "{$name}: entrada", $pid, $ids );
	}

	// El total del producto lo cambia la caja al editar: a 0 y otra vez a 1, pasando las tallas propias al total.
	$edit = function ( $pid, $ids, $shared, $total, $real ) use ( $forget ) {
		$forget();
		$d     = rest_do_request( new WP_REST_Request( 'GET', "/dox-pos/v1/products/{$pid}" ) )->get_data();
		$d     = $d['product'] ?? $d;
		$cells = array_map( fn( $l ) => '|' . get_term_by( 'name', $l, 'pa_talla' )->term_id, $shared );
		$req   = new WP_REST_Request( 'POST', "/dox-pos/v1/products/{$pid}" );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( wp_json_encode( array(
			'ref' => wp_generate_uuid4(), 'name' => $d['name'], 'price' => '50', 'sizes' => $d['sizes'], 'size_attr' => $d['size_attr'], 'color_attr' => $d['color_attr'], 'colors' => array(), 'qty' => new stdClass(),
			'shared_cells' => $cells, 'shared_groups' => (object) array_fill_keys( $cells, 1 ), 'pool_stock' => array( '' => $total ), 'real_cells' => $real ? array( '|' . get_term_by( 'name', $real, 'pa_talla' )->term_id ) : array(), 'publish' => true, 'categories' => array( (int) get_option( 'default_product_cat' ) ),
		) ) );
		$res = rest_do_request( $req );
		return $res->get_status() < 300;
	};
	foreach ( array( 'con talla real' => '12-18 meses', 'sin talla real' => '' ) as $name => $real ) {
		$labels = array( '6-12 meses', '12-18 meses', '18-24 meses' );
		list( $pid, $ids ) = $make( "Edicion {$name}", 'parent', $labels, array(), 0 );
		$p = wc_get_product( $pid );
		$p->set_manage_stock( false );
		$p->save();
		foreach ( $ids as $vid ) {
			$v = wc_get_product( $vid );
			$v->set_manage_stock( true );
			$v->set_stock_quantity( 0 );
			$v->save();
		}
		WC_Product_Variable::sync( $pid );
		$shared = array( '12-18 meses', '18-24 meses' );
		$check( "edición {$name}: total a 0", $edit( $pid, $ids, $shared, 0, $real ) );
		$ok( "edición {$name}: en 0 todo agotado y guardado", $pid, $ids );
		$check( "edición {$name}: total a 1", $edit( $pid, $ids, $shared, 1, $real ) );
		$ok( "edición {$name}: vuelve a verse con precio", $pid, $ids );
		$check( "edición {$name}: las dos del total en existencia", '011' === $states( $ids ), $states( $ids ) );
		// Una talla nueva añadida después, que hereda el total y no tiene _stock.
		$v = new WC_Product_Variation();
		$v->set_parent_id( $pid );
		$v->set_attributes( array( 'pa_talla' => $terms['2-3 años']->slug ) );
		$v->set_regular_price( '50' );
		$v->set_stock_status( 'outofstock' );
		$nid = $v->save();
		delete_post_meta( $nid, '_stock' );
		$p = wc_get_product( $pid );
		$p->set_stock_quantity( 2 );
		$p->save();
		$ok( "talla nueva {$name}: se ve", $pid, $ids + array( 'nueva' => $nid ) );
	}

	// La pasada: se estropea lo guardado como lo dejaba la versión anterior y se corrige sin tocar cantidades.
	list( $pid, $ids ) = $make( 'Pasada', 'parent', array( '6-12 meses', '12-18 meses', '18-24 meses' ), array(), 1 );
	list( $rpid, $rids ) = $make( 'Pasada con real', 'parent', $S, array( '6-12 meses' ), 1 );
	dox_pos_stock_flush();
	foreach ( $ids as $vid ) {
		wp_set_object_terms( $vid, 'outofstock', 'product_visibility' );
	}
	delete_post_meta( $pid, '_price' );
	$wpdb->update( $wpdb->wc_product_meta_lookup, array( 'min_price' => 0, 'max_price' => 0 ), array( 'product_id' => $pid ) );
	foreach ( $rids as $vid ) {
		wp_remove_object_terms( $vid, 'outofstock', 'product_visibility' ); // Las lejanas sin su término.
	}
	wc_delete_product_transients( $pid );
	wc_delete_product_transients( $rpid );
	$qtys = fn() => $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT(CONCAT(post_id, ':', meta_key, '=', meta_value) ORDER BY post_id, meta_key) FROM {$wpdb->postmeta} WHERE meta_key IN ('_stock', '_dox_pos_real_qty') AND post_id IN (" . implode( ',', array_fill( 0, count( $made['products'] ), '%d' ) ) . ')', $made['products'] ) );
	$run  = function () {
		$after = 0;
		for ( $i = 0; $i < 50; $i++ ) {
			dox_pos_stock_fix_batch( $after );
			$a = as_get_scheduled_actions( array( 'hook' => DOX_POS_STOCK_FIX_HOOK, 'status' => 'pending', 'per_page' => 1 ) );
			if ( ! $a ) {
				return;
			}
			$after = (int) current( $a )->get_args()[0];
			as_unschedule_all_actions( DOX_POS_STOCK_FIX_HOOK );
		}
	};
	as_unschedule_all_actions( DOX_POS_STOCK_FIX_HOOK );
	$before = $qtys();
	wp_cache_flush(); // Lo estropeado a mano no pasó por las cachés de WooCommerce: como en una petición nueva.
	$run();
	$ok( 'pasada: producto sin reales', $pid, $ids );
	$ok( 'pasada: producto con real', $rpid, $rids );
	$m = $wpdb->get_row( $wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $pid ) );
	$check( 'pasada: _price y wc_product_meta_lookup del padre', '50' === get_post_meta( $pid, '_price', true ) && 50.0 === (float) $m->min_price && 50.0 === (float) $m->max_price );
	$run();
	$ok( 'pasada repetida', $pid, $ids );
	$check( 'pasada: no toca cantidades', $before === $qtys() && '1' === get_option( DOX_POS_STOCK_FIX_OPTION ) );

	// Cambiar la distancia vuelve a encolar la pasada.
	$set_near( 0 );
	$check( 'cambiar la distancia encola la pasada', 'pending' === get_option( DOX_POS_STOCK_FIX_OPTION ) && as_has_scheduled_action( DOX_POS_STOCK_FIX_HOOK ) );
	as_unschedule_all_actions( DOX_POS_STOCK_FIX_HOOK );
	$run();
	$ok( 'distancia 0: se quita el agotado de las lejanas', $rpid, $rids );
	$set_near( 1 );
	as_unschedule_all_actions( DOX_POS_STOCK_FIX_HOOK );
	$run();
	$ok( 'distancia 1: vuelve', $rpid, $rids );

	// El filtro por talla de la web.
	$old_lookup = array( get_option( 'woocommerce_attribute_lookup_enabled' ), get_option( 'woocommerce_attribute_lookup_direct_updates' ) );
	update_option( 'woocommerce_attribute_lookup_enabled', 'yes' );
	update_option( 'woocommerce_attribute_lookup_direct_updates', 'yes' );
	$table = $wpdb->prefix . 'wc_product_attributes_lookup';
	$look  = fn( $pid ) => implode( '', $wpdb->get_col( $wpdb->prepare( "SELECT in_stock FROM %i WHERE product_or_parent_id = %d ORDER BY product_id", $table, $pid ) ) );
	$set_near( 2 );
	$run();
	$check( 'filtro por talla: sigue la distancia 2', '1110' === $look( $rpid ), $look( $rpid ) );
	$set_near( 1 );
	$run();
	$check( 'filtro por talla: sigue la distancia 1', '1100' === $look( $rpid ), $look( $rpid ) );
	update_option( 'woocommerce_attribute_lookup_enabled', $old_lookup[0] );
	update_option( 'woocommerce_attribute_lookup_direct_updates', $old_lookup[1] );

	echo "=== Agotado de verdad (A) ===\n";
	$set_near( 1 );
	$price = function ( $pid ) use ( $wpdb ) {
		return get_post_meta( $pid, '_price', true ) . '/' . (float) $wpdb->get_var( $wpdb->prepare( "SELECT min_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $pid ) );
	};
	$flush = function () use ( $forget ) {
		if ( function_exists( 'wc_deferred_product_sync' ) ) {
			WC_Post_Data::do_deferred_product_sync();
		}
		dox_pos_stock_flush();
		$forget();
	};
	foreach ( array( 'yes', 'no' ) as $hide ) {
		update_option( 'woocommerce_hide_out_of_stock_items', $hide );
		foreach ( array( 'sin tallas reales' => array(), 'con talla real' => array( '6-12 meses' ) ) as $name => $reals ) {
			list( $pid, $ids ) = $make( "Agotado {$name} {$hide}", 'parent', array( '6-12 meses', '12-18 meses' ), $reals, 1 );
			$flush();
			$o = $sell( $ids['6-12 meses'] );
			$flush();
			$check( "hide {$hide}, {$name}: se vende la última y conserva el precio", '50/50' === $price( $pid ), $price( $pid ) );
			dox_pos_order_action( $o, 'cancel' );
			$flush();
			$ok( "hide {$hide}, {$name}: repuesto, bien", $pid, $ids );
			$check( "hide {$hide}, {$name}: y con precio", '50/50' === $price( $pid ), $price( $pid ) );
			$p = wc_get_product( $pid );
			$p->set_backorders( 'yes' );
			$p->set_stock_quantity( 0 );
			$p->save();
			$flush();
			$ok( "hide {$hide}, {$name}: por encargo", $pid, $ids );
			$check( "hide {$hide}, {$name}: por encargo con precio", 'onbackorder' === wc_get_product( $pid )->get_stock_status() && '50/50' === $price( $pid ), $price( $pid ) );
		}
	}
	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
	list( $pid, $ids ) = $make( 'Agotado con bolsa', 'pool', array( '6-12 meses', '12-18 meses' ), array( '6-12 meses' ), 1 );
	$flush();
	$o = $sell( $ids['6-12 meses'] );
	$flush();
	$check( 'bolsa: se vende la última y conserva el precio', 'outofstock' === wc_get_product( $pid )->get_stock_status() && '50/50' === $price( $pid ), $price( $pid ) );
	dox_pos_order_action( $o, 'cancel' );
	$ok( 'bolsa: repuesto, bien', $pid, $ids );
	list( $pid, $ids ) = $make( 'Nunca sin precio', 'parent', array( '6-12 meses', '12-18 meses' ), array(), 3 );
	$flush();
	$all_out = fn( $st, $v ) => (int) $v->get_parent_id() === $pid ? 'outofstock' : $st;
	add_filter( 'woocommerce_product_variation_get_stock_status', $all_out, 99, 2 );
	dox_pos_stock_sync_many( array( $pid ) );
	remove_filter( 'woocommerce_product_variation_get_stock_status', $all_out, 99 );
	$check( 'padre en existencia sin tallas a la vista: conserva el precio', '50/50' === $price( $pid ), $price( $pid ) );

	echo "=== Pasada y lista de pendientes (B, C) ===\n";
	list( $bad, $bids )   = $make( 'Falla', 'parent', array( '6-12 meses', '12-18 meses' ), array( '6-12 meses' ), 1 );
	list( $good, $gids )  = $make( 'Sigue', 'parent', array( '6-12 meses', '12-18 meses' ), array(), 1 );
	wp_set_object_terms( $gids['6-12 meses'], 'outofstock', 'product_visibility' );
	$boom = function ( $st, $v ) use ( $bad ) {
		if ( (int) $v->get_parent_id() === $bad ) {
			throw new Error( 'boom' );
		}
		return $st;
	};
	add_filter( 'woocommerce_product_variation_get_stock_status', $boom, 99, 2 );
	dox_pos_stock_sync_many( array( $bad, $good ), true );
	remove_filter( 'woocommerce_product_variation_get_stock_status', $boom, 99 );
	$check( 'un producto que falla no detiene a los demás', ! has_term( 'outofstock', 'product_visibility', $gids['6-12 meses'] ) );
	dox_pos_stock_dirty( 0, true );
	dox_pos_stock_dirty( $bad );
	dox_pos_stock_dirty( $good );
	dox_pos_stock_sync_many( array( $good ) );
	$left = dox_pos_stock_dirty( 0, true );
	$check( 'lo no procesado sigue pendiente', array( $bad ) === $left, implode( ',', $left ) );
	as_unschedule_all_actions( DOX_POS_STOCK_FIX_HOOK );
	update_option( DOX_POS_STOCK_FIX_OPTION, 'pending' );
	delete_transient( 'dox_pos_stock_terms_retry' );
	dox_pos_stock_fix_once();
	$check( 'pendiente sin nada en la cola: se retoma', as_has_scheduled_action( DOX_POS_STOCK_FIX_HOOK ) );
	as_unschedule_all_actions( DOX_POS_STOCK_FIX_HOOK );

	echo "=== Total propio en cero con bolsa ===\n";
	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );
	$set_near( 1 );
	list( $pid, $ids ) = $make( 'Bolsa con total cero', 'pool', array( '6-12 meses', '12-18 meses' ), array( '6-12 meses', '12-18 meses' ), 1 );
	$p = wc_get_product( $pid );
	$p->set_manage_stock( true );
	$p->set_stock_quantity( 0 );
	$p->save();
	update_post_meta( $ids['6-12 meses'], DOX_POS_REAL_QTY_META, 1 );
	update_post_meta( $ids['12-18 meses'], DOX_POS_REAL_QTY_META, 0 );
	$flush();
	$o = $sell( $ids['6-12 meses'] );
	$flush();
	$check( 'bolsa con total cero: se vende la última', ! is_wp_error( $o ), is_wp_error( $o ) ? $o->get_error_message() : '' );
	dox_pos_order_action( $o, 'cancel' );
	$flush();
	$terms_out = count( array_filter( $ids, fn( $i ) => has_term( 'outofstock', 'product_visibility', $i ) ) );
	$check( 'bolsa con total cero: al cancelar quedan a la vista y con precio', '11' === $states( $ids ) && 0 === $terms_out && '' !== wc_get_product( $pid )->get_price_html() && '50/50' === $price( $pid ), "{$terms_out} {$price( $pid )}" );
	$v = new WC_Product_Variation();
	$v->set_parent_id( $pid );
	$v->set_regular_price( '999' );
	$v->set_status( 'private' );
	$priv = $v->save();
	$check( 'precios: solo de variaciones publicadas', ! in_array( '999', dox_pos_stock_prices( array_merge( array_values( $ids ), array( $priv ) ) ), true ) );

	echo "=== Consultas (D, E) y sin precio (H) ===\n";
	$many = array();
	for ( $i = 1; $i <= 60; $i++ ) {
		$l = "{$i} meses";
		$t = get_term_by( 'name', $l, 'pa_talla' );
		if ( ! $t ) {
			$r = wp_insert_term( $l, 'pa_talla' );
			$t = get_term( $r['term_id'], 'pa_talla' );
		}
		$terms[ $l ] = $t;
		$many[]      = $l;
	}
	$count  = function ( $pid ) use ( $forget, $wpdb ) {
		$forget();
		$n = $wpdb->num_queries;
		dox_pos_stock_sync_many( array( $pid ) );
		return $wpdb->num_queries - $n;
	};
	foreach ( array( 'una real' => array( '1 meses' ), 'dos reales' => array( '1 meses', '60 meses' ) ) as $name => $reals ) {
		list( $pid ) = $make( "Grande {$name}", 'parent', $many, $reals, 2 );
		dox_pos_stock_sync_many( array( $pid ) );
		dox_pos_stock_dirty( 0, true );
		$n = $count( $pid );
		$check( "60 tallas, {$name}: menos de 1000 consultas", $n < 1000, (string) $n );
		echo "         consultas: {$n}\n";
	}
	list( $pid, $ids ) = $make( 'Grande sin nada', 'own', $many, array(), 1 );
	$n = $count( $pid );
	$check( '60 tallas sin real, bolsa ni total: salida temprana', $n < 25, (string) $n );
	echo "         consultas: {$n}\n";
	list( $pid, $ids ) = $make( 'Sin precio', 'parent', array( '6-12 meses', '12-18 meses' ), array(), 1 );
	foreach ( $ids as $vid ) {
		$v = wc_get_product( $vid );
		$v->set_regular_price( '' );
		$v->save();
	}
	WC_Product_Variable::sync( $pid );
	$flush();
	$saves = 0;
	$spy   = function () use ( &$saves ) {
		$saves++;
	};
	add_action( 'woocommerce_update_product', $spy );
	dox_pos_stock_sync_many( array( $pid ) );
	remove_action( 'woocommerce_update_product', $spy );
	$check( 'sin precio de verdad: no se vuelve a guardar', 0 === $saves, (string) $saves );

	echo "=== Más nombres (F) ===\n";
	$k = 'dox_pos_size_sort_key';
	$check( 'S-M y L-XL como S/M y L/XL', $k( 'S-M' ) === $k( 'S/M' ) && $k( 'L-XL' ) === $k( 'L/XL' ) && $k( 'S-M' ) < 9000000 );
	$check( '10T y 12T después de 6T', $k( '6T' ) < $k( '10T' ) && $k( '10T' ) < $k( '12T' ) && $k( '12T' ) < 8000000 );
	$check( '2X-Large es 2XL; X-Large es XL', $k( '2X-Large' ) === $k( '2XL' ) && $k( 'X-Large' ) === $k( 'XL' ) );
	$check( 'prematuro antes que recién nacido', $k( 'Preemie' ) === $k( 'Prematuro' ) && $k( 'Prematuro' ) < $k( 'RN' ) && $k( 'RN' ) < $k( '0-3 meses' ) );
	list( , $ids ) = $make( 'Meses y sueltos', 'parent', array( '6-12 meses', '12-18 meses', '18-24 meses', '5' ), array( '6-12 meses' ), 1 );
	$set_near( 1 );
	$check( 'meses junto a un número suelto: no se agota nada', '1111' === $states( $ids ), $states( $ids ) );
} finally {
	foreach ( $made['orders'] as $oid ) {
		$o = wc_get_order( $oid );
		if ( $o ) {
			$o->delete( true );
		}
	}
	// Al editar desde la caja, con el Pro y Polylang se crea la ficha en el otro idioma: también se borra.
	foreach ( array_merge( $made['products'], ...array_map( 'dox_pos_lang_translation_ids', $made['products'] ) ) as $pid ) {
		$p = wc_get_product( $pid );
		if ( $p ) {
			foreach ( $p->get_children() as $vid ) {
				wp_delete_post( $vid, true );
			}
			$p->delete( true );
		}
	}
	update_option( 'dox_pos_products', $old_opt );
	update_option( 'woocommerce_hide_out_of_stock_items', $old_hide );
}

echo "\n{$pass} bien, {$fail} mal\n";
