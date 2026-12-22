<?php
/**
 * Prueba de "una sola talla real en el grupo" con el ajuste de distancia (includes/real-sizes.php). Fuera del zip.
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
if ( ! taxonomy_exists( 'pa_talla' ) ) {
	if ( ! wc_attribute_taxonomy_id_by_name( 'talla' ) ) {
		wc_create_attribute( array( 'name' => 'Talla', 'slug' => 'talla' ) );
	}
	register_taxonomy( 'pa_talla', array( 'product', 'product_variation' ), array( 'hierarchical' => false ) );
}
$terms = array();
foreach ( $sizes as $s ) {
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
$make = function ( $name, $mode, $labels, $reals, $units, $colors = array( '' ) ) use ( $terms, &$made ) {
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
} finally {
	foreach ( $made['orders'] as $oid ) {
		$o = wc_get_order( $oid );
		if ( $o ) {
			$o->delete( true );
		}
	}
	foreach ( $made['products'] as $pid ) {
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
