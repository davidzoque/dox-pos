<?php
/**
 * Prueba del pago repartido en Vender (parte en Nequi y parte en Daviplata): lo que se guarda, lo que se rechaza sin
 * dejar pedido ni tocar existencias, el saldo a favor, los informes y la devolución. Fuera del zip.
 *
 *     wp eval-file tools/test-pago-dividido.php
 *
 * SOLO en una tienda local de pruebas. Al terminar borra sus pedidos y deja los ajustes como estaban.
 *
 * @package DoxPos
 */

if ( ! defined( 'WP_CLI' ) || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	exit( "Solo en una tienda local.\n" );
}
wp_set_current_user( 1 );
dox_pos_force_locale( 'en_US' );
add_filter( 'pre_wp_mail', '__return_true' );
$bad   = 0;
$n     = 0;
$check = function ( $name, $ok, $got = '' ) use ( &$bad, &$n ) {
	++$n;
	if ( ! $ok ) {
		++$bad;
		echo 'MAL ', $name, ' => ', wp_json_encode( $got ), "\n";
	}
};
$sales = get_option( 'dox_pos_sales' );
$taxes = get_option( 'woocommerce_calc_taxes' );
$new   = is_array( $sales ) ? $sales : array();
$new['payments']        = array( 'efectivo' => array( 'on' => true, 'title' => 'Efectivo' ), 'contraentrega' => array( 'on' => true, 'title' => 'Contra entrega' ) );
$new['custom_payments'] = array( array( 'key' => 'p_nequi1', 'title' => 'Nequi', 'on' => true ), array( 'key' => 'p_davi11', 'title' => 'DaviPlata', 'on' => true ), array( 'key' => 'p_off111', 'title' => 'Vieja', 'on' => false ) );
update_option( 'dox_pos_sales', $new );
update_option( 'woocommerce_calc_taxes', 'no' );
$p = new WC_Product_Simple();
$p->set_name( 'Prueba pago dividido' );
$p->set_regular_price( '100' );
$p->set_manage_stock( true );
$p->set_stock_quantity( 50 );
$p->save();
$pid    = $p->get_id();
$made   = array();
$stock  = fn() => (int) wc_get_product( $pid )->get_stock_quantity();
$count  = fn() => count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids', 'status' => 'any' ) ) );
$sell   = function ( $extra ) use ( $pid, &$made ) {
	$r = new WP_REST_Request( 'POST', '/dox-pos/v1/orders' );
	$r->set_header( 'Content-Type', 'application/json' );
	$r->set_body( wp_json_encode( array_merge( array( 'ref' => wp_generate_uuid4(), 'lines' => array( array( 'id' => $pid, 'qty' => 1 ) ), 'payment' => 'p_nequi1', 'customer' => array( 'name' => 'Ana Prueba', 'phone' => '3001112233' ) ), $extra ) ) );
	$x = rest_do_request( $r );
	$d = $x->get_data();
	if ( ! empty( $d['order']['id'] ) ) {
		$made[] = (int) $d['order']['id'];
	}
	return array( $x->get_status(), $d, empty( $d['order']['id'] ) ? null : wc_get_order( $d['order']['id'] ) );
};
$parts = fn( ...$a ) => array_map( fn( $x ) => array( 'key' => $x[0], 'amount' => $x[1] ), $a );
$today = current_time( 'Y-m-d' );
$cash  = function () use ( $today ) {
	$r = new WP_REST_Request( 'GET', '/dox-pos/v1/history/cash' );
	$r->set_query_params( array( 'from' => $today, 'to' => $today ) );
	$d = rest_do_request( $r )->get_data();
	return array( array_column( $d['method_totals'], 'total', 'name' ), (float) $d['totals']['cashed'] );
};
$diff  = fn( $a, $b, $k ) => round( ( $b[0][ $k ] ?? 0 ) - ( $a[0][ $k ] ?? 0 ), 2 );

$c0                = $cash();
$s0                = $stock();
list( $st, $d, $o ) = $sell( array( 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) ) );
$check( 'se registra', 200 === $st && $o, $d );
$check( 'queda pagada', $o && 'processing' === $o->get_status() && $o->is_paid(), $o ? $o->get_status() : '' );
$check( 'nombre de las dos', 'Nequi + DaviPlata' === $o->get_payment_method_title() && 'dox_pos_split' === $o->get_payment_method(), $o->get_payment_method_title() );
$check( 'la respuesta trae cuánto en cada una', array( array( 'title' => 'Nequi', 'amount' => 60.0 ), array( 'title' => 'DaviPlata', 'amount' => 40.0 ) ) === ( $d['order']['payments'] ?? null ), $d['order']['payments'] ?? null );
$check( 'baja una unidad', $s0 - 1 === $stock(), $stock() );
$c1 = $cash();
$check( 'caja: 60 Nequi, 40 DaviPlata, 100 en total', 60.0 === $diff( $c0, $c1, 'Nequi' ) && 40.0 === $diff( $c0, $c1, 'DaviPlata' ) && 100.0 === round( $c1[1] - $c0[1], 2 ), $c1 );
$check( 'caja: sin fila con los dos nombres', ! isset( $c1[0]['Nequi + DaviPlata'] ), $c1 );

// El informe de ventas: cada forma de pago con lo suyo, y la suma es lo vendido.
$rep  = dox_pos_history_sales( $today, $today );
$rows = array_column( $rep['by_payment'], 'total', 'name' );
$check( 'ventas: por forma de pago, repartido y cuadrado', ! isset( $rows['Nequi + DaviPlata'] ) && ( $rows['DaviPlata'] ?? 0 ) >= 40 && abs( array_sum( $rows ) - $rep['totals']['sold'] ) < 0.01 && abs( array_sum( array_column( $rep['by_payment'], 'net_sales' ) ) - $rep['totals']['net_sales'] ) < 0.01, $rep['by_payment'] );

// Lo que la app pregunta antes de cobrar.
$quote = function ( $extra ) use ( $pid ) {
	$d = array_merge( array( 'lines' => array( array( 'id' => $pid, 'qty' => 1 ) ), 'payment' => 'p_nequi1', 'customer' => array( 'name' => 'Ana', 'phone' => '3001112233' ) ), $extra );
	$q = dox_pos_sale_quote( $d );
	$q = is_wp_error( $q ) ? $q : dox_pos_app_quote( $d, $q );
	return is_wp_error( $q ) ? array( 'ok' => false, 'errors' => array( array( 'code' => $q->get_error_code() ) ) ) : $q;
};
$q = $quote( array( 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) ) );
$check( 'cálculo previo: bien', $q['ok'] && 100.0 === (float) $q['pay_now'], $q );
$q = $quote( array( 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 30 ) ) ) );
$check( 'cálculo previo: no suma', ! $q['ok'] && 'dox_pos_reparto' === $q['errors'][0]['code'], $q );

// Lo que no vale: ni pedido, ni existencias, ni dinero.
$before = array( $count(), $stock(), $cash() );
foreach ( array(
	'falta'                => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 30 ) ),
	'sobra'                => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 50 ) ),
	'sobra en efectivo'    => $parts( array( 'p_nequi1', 60 ), array( 'efectivo', 50 ) ),
	'forma apagada'        => $parts( array( 'p_nequi1', 60 ), array( 'p_off111', 40 ) ),
	'forma inventada'      => $parts( array( 'p_nequi1', 100 ), array( 'zzz', 0 ) ),
	'contra entrega'       => $parts( array( 'p_nequi1', 60 ), array( 'contraentrega', 40 ) ),
	'negativo'             => $parts( array( 'p_nequi1', 140 ), array( 'p_davi11', -40 ) ),
	'basura'               => array( 'x', 'y' ),
) as $name => $ps ) {
	list( $st, $d, $o ) = $sell( array( 'payments' => $ps ) );
	$check( 'se rechaza: ' . $name, $st >= 400 && ! $o, array( $st, $d ) );
}
$check( 'los rechazos no dejan nada', array( $count(), $stock(), $cash() ) === $before, array( $count(), $stock() ) );

list( , $d, $o ) = $sell( array( 'payments' => $parts( array( 'p_nequi1', 33.35 ), array( 'p_davi11', 33.35 ), array( 'efectivo', 33.3 ) ) ) );
$check( 'tres formas con centavos', $o && 3 === count( $o->get_meta( '_dox_pos_payments' ) ), $d );
list( , $d, $o ) = $sell( array( 'payments' => $parts( array( 'p_davi11', 100 ) ) ) );
$check( 'una sola en la lista es un pago normal', $o && 'DaviPlata' === $o->get_payment_method_title() && 'dox_pos_p_davi11' === $o->get_payment_method() && array() === $d['order']['payments'], $d );
list( , $d, $o ) = $sell( array() );
$check( 'sin repartir, como siempre', $o && 'Nequi' === $o->get_payment_method_title() && '' === $o->get_meta( '_dox_pos_payments' ), $d );
list( , $d, $o ) = $sell( array( 'payment' => 'contraentrega' ) );
$check( 'contra entrega, como siempre', $o && 'cod' === $o->get_payment_method(), $d );
list( , $d, $o ) = $sell( array( 'discount' => 10, 'shipping' => array( 'label' => 'Envío', 'method_id' => 'dox_pos', 'instance_id' => 0, 'cost' => 15 ), 'payments' => $parts( array( 'p_nequi1', 100 ), array( 'p_davi11', 5 ) ) ) );
$check( 'con descuento y envío', $o && 105.0 === (float) $o->get_total(), $d );
list( , $d, $o ) = $sell( array( 'hold' => true, 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) ) );
$check( 'un apartado no se da por pagado', $o && 'on-hold' === $o->get_status() && '' === $o->get_meta( '_dox_pos_payments' ), $d );
list( , $d, $o ) = $sell( array( 'payment' => 'p_davi11', 'discount' => 100, 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) ) );
$check( 'con total cero queda la forma elegida', $o && 0.0 === (float) $o->get_total() && 'DaviPlata' === $o->get_payment_method_title() && '' === $o->get_meta( '_dox_pos_payments' ), $d );
$otro = array( 'payment' => 'contraentrega', 'backdate' => array( 'date' => gmdate( 'Y-m-d', strtotime( $today . ' -2 days' ) ), 'reason' => 'prueba' ), 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) );
$q    = $quote( $otro );
list( , $d, $o ) = $sell( $otro );
$check( 'de otro día: el cálculo previo y el registro dicen lo mismo', $q['ok'] && $o, array( $q, $d ) );

// Una del Mostrador devuelta entera: la caja del día dice lo mismo que el cierre de su caja, que solo descuenta el efectivo devuelto.
list( , , $o ) = $sell( array( 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) ) );
$o->update_meta_data( '_dox_pos_shift', 999999 );
$o->save();
$cm = $cash();
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 100 ) );
$cn = $cash();
$check( 'Mostrador: la devolución no se reparte', 0.0 === $diff( $cm, $cn, 'Nequi' ) && -100.0 === $diff( $cm, $cn, 'Nequi + DaviPlata' ), array( $cm, $cn ) );

// El mismo envío dos veces.
$ref             = wp_generate_uuid4();
$pp              = array( 'ref' => $ref, 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) );
list( , , $a )   = $sell( $pp );
list( , , $b )   = $sell( $pp );
$check( 'el reintento devuelve la misma venta', $a && $b && $a->get_id() === $b->get_id() );

// Con saldo a favor: se reparte solo lo que queda por pagar.
$sell( array( 'lines' => array(), 'deposit' => array( 'name' => 'Abono', 'amount' => 30 ), 'customer' => array( 'name' => 'Ana', 'phone' => '3009998877' ) ) );
list( , $d, $o ) = $sell( array( 'credit' => 30, 'customer' => array( 'name' => 'Ana', 'phone' => '3009998877' ), 'payments' => $parts( array( 'p_nequi1', 50 ), array( 'p_davi11', 20 ) ) ) );
$check( 'con saldo a favor', $o && 70.0 === (float) $o->get_total() && 2 === count( $d['order']['payments'] ), $d );

// Otro día.
$c2              = $cash();
list( , $d, $o ) = $sell( array( 'backdate' => array( 'date' => gmdate( 'Y-m-d', strtotime( $today . ' -2 days' ) ), 'reason' => 'prueba' ), 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) ) );
$check( 'venta de otro día', (bool) $o && $cash() === $c2, $d );

// Devolución entera por donde entró: sale de cada una. Una parcial, con el nombre de las dos.
list( , , $o ) = $sell( array( 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) ) );
$c3            = $cash();
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 100 ) );
$c4 = $cash();
$check( 'devuelta entera: cada una lo suyo', abs( $c4[1] - $c3[1] + ( 'refunded' === wc_get_order( $o->get_id() )->get_status() ? 100 : 100 ) ) < 0.01 && 0.0 === $diff( $c3, $c4, 'Nequi + DaviPlata' ) && -60.0 === $diff( $c3, $c4, 'Nequi' ) && -40.0 === $diff( $c3, $c4, 'DaviPlata' ), array( $c3, $c4 ) );
list( , , $o ) = $sell( array( 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) ) );
$c5            = $cash();
wc_create_refund( array( 'order_id' => $o->get_id(), 'amount' => 25 ) );
$c6 = $cash();
$check( 'parcial: la caja baja 25', -25.0 === round( $c6[1] - $c5[1], 2 ) && -25.0 === $diff( $c5, $c6, 'Nequi + DaviPlata' ), array( $c5, $c6 ) );

// Anular y restaurar.
list( , , $o ) = $sell( array( 'payments' => $parts( array( 'p_nequi1', 60 ), array( 'p_davi11', 40 ) ) ) );
$s1            = $stock();
$c7            = $cash();
$o->update_status( 'cancelled' );
$check( 'anulada: vuelve la unidad y sale el dinero', $s1 + 1 === $stock() && -60.0 === $diff( $c7, $cash(), 'Nequi' ) );
$r = new WP_REST_Request( 'POST', '/dox-pos/v1/orders/' . $o->get_id() . '/restore' );
$x = rest_do_request( $r );
$check( 'restaurada: todo como estaba', $x->get_status() < 400 && $s1 === $stock() && $c7 === $cash(), array( $x->get_status(), $x->get_data(), $cash() ) );

foreach ( array_unique( $made ) as $id ) {
	$o = wc_get_order( $id );
	if ( $o ) {
		$o->delete( true );
	}
}
wp_delete_post( $pid, true );
update_option( 'dox_pos_sales', $sales );
update_option( 'woocommerce_calc_taxes', $taxes );
echo $n - $bad, ' bien, ', $bad, " mal\n";
