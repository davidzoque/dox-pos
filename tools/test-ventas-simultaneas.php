<?php
/**
 * Dos ventas a la vez del mismo producto: ni se vende de más ni se rechaza una que sí cabía. La primera venta se detiene
 * unos segundos justo en el hueco (existencias ya bajadas y reserva todavía entera, o pedido ya pagado y existencias sin
 * bajar) y la segunda entra en ese momento, así que sin el turno por producto (dox_pos_stock_lock_names) falla siempre:
 * el primer hueco, con WooCommerce 11.3.1 o posterior; el segundo, con los anteriores (y, si otro plugin deja lo pagado en
 * un estado suyo, con todos). También con un plugin lento en medio, midiendo lo que espera la segunda. Fuera del zip.
 *
 *     wp eval-file tools/test-ventas-simultaneas.php
 *
 * SOLO en una tienda local de pruebas: crea productos y pedidos y al terminar los borra. Correrla con los pedidos en su
 * tabla (HPOS) y sin ella.
 *
 * @package DoxPos
 */

if ( ! defined( 'WP_CLI' ) || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	exit( "Solo en una tienda local.\n" );
}

global $wpdb;
wp_set_current_user( 1 );
add_filter( 'pre_wp_mail', '__return_true' );

const S_PAUSE = 2;  // Segundos que se detiene la primera venta: menos de lo que espera la segunda en total.
const S_SLOW  = 12; // Los del plugin lento.
const S_WAIT  = 5;  // Lo más que puede tardar la segunda con el plugin lento: unos 3 de espera y lo que tarda una venta.

/** Una venta de la caja, por su API. $lines: [ [id, unidades] ]. */
function s_sale( $lines, $extra = array() ) {
	$q = new WP_REST_Request( 'POST', '/dox-pos/v1/orders' );
	$q->set_header( 'content-type', 'application/json' );
	$q->set_body(
		wp_json_encode(
			$extra + array(
				'lines'    => array_map( fn( $l ) => array( 'id' => $l[0], 'qty' => $l[1] ), $lines ),
				'payment'  => 'transferencia',
				'customer' => array( 'name' => 'Simultanea Prueba', 'phone' => '3001112233', 'address' => 'x' ),
				'ref'      => 'sim-' . wp_generate_uuid4(),
			)
		)
	);
	$r = rest_do_request( $q );
	$d = json_decode( wp_json_encode( $r->get_data() ), true );
	return array( 'ok' => 200 === $r->get_status(), 'order' => (int) ( $d['order']['id'] ?? 0 ), 'message' => (string) ( $d['message'] ?? '' ) );
}

/** Lo que hace el checkout de la web: pedido pendiente, reserva y pago. */
function s_web( $lines ) {
	$o = wc_create_order( array( 'created_via' => 'checkout' ) );
	foreach ( $lines as $l ) {
		$o->add_product( wc_get_product( $l[0] ), $l[1] );
	}
	$o->calculate_totals();
	$o->save();
	try {
		wc_reserve_stock_for_order( $o );
	} catch ( Exception $e ) {
		$o->delete( true );
		return array( 'ok' => false, 'order' => 0, 'message' => $e->getMessage() );
	}
	$o->payment_complete();
	return array( 'ok' => true, 'order' => $o->get_id(), 'message' => '' );
}

/* Un proceso aparte: hace una venta (o restaura un pedido), deteniéndose en el punto que le digan. */
if ( isset( $args[0] ) && 'child' === $args[0] ) {
	$job  = json_decode( base64_decode( $args[1] ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	$once = function () use ( $job ) {
		static $done = false;
		if ( ! $done ) {
			$done = true;
			touch( $job['dir'] . '/paused' );
			sleep( $job['pause'] );
		}
	};
	if ( ! empty( $job['own_status'] ) ) { // Otro plugin deja lo pagado en un estado suyo, que WooCommerce no cuenta como reservado.
		register_post_status( 'wc-revisado', array( 'label' => 'Revisado', 'public' => true ) );
		add_filter( 'wc_order_statuses', fn( $l ) => $l + array( 'wc-revisado' => 'Revisado' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', fn( $l ) => array_merge( $l, array( 'revisado' ) ) );
		add_filter( 'woocommerce_payment_complete_order_status', fn() => 'revisado', 99 );
	}
	if ( 'taken' === $job['at'] ) { // Existencias bajadas, reserva entera.
		add_action( 'woocommerce_updated_product_stock', $once, 1, 0 );
	} elseif ( 'paid' === $job['at'] ) { // Pedido pagado, existencias sin bajar.
		add_action(
			'woocommerce_after_order_object_save',
			function ( $o ) use ( $once ) {
				if ( $o instanceof WC_Order && $o->has_status( array( 'processing', 'on-hold', 'revisado' ) ) && ! $o->get_data_store()->get_stock_reduced( $o->get_id() ) ) {
					$once();
				}
			},
			1
		);
	} elseif ( 'item' === $job['at'] ) { // Línea ya descontada, y su reserva también.
		add_action( 'woocommerce_reduce_order_item_stock', $once, 20, 0 );
	} elseif ( 'mail' === $job['at'] ) { // El correo de "agotado" o "quedan pocas", lento.
		add_action( 'woocommerce_no_stock', $once, 1, 0 );
		add_action( 'woocommerce_low_stock', $once, 1, 0 );
	}
	rest_get_server();
	touch( $job['dir'] . '/ready-' . $job['n'] );
	for ( $t = time(); ! file_exists( $job['dir'] . '/' . $job['wait'] ) && time() - $t < 60; clearstatcache() ) {
		usleep( 5000 );
	}
	$start = microtime( true );
	if ( 'web' === $job['kind'] ) {
		$res = s_web( $job['lines'] );
	} elseif ( 'restore' === $job['kind'] ) {
		$r   = dox_pos_order_action( $job['order'], 'restore' );
		$res = array( 'ok' => ! is_wp_error( $r ), 'order' => 0, 'message' => is_wp_error( $r ) ? $r->get_error_message() : '' );
	} else {
		$res = s_sale( $job['lines'], $job['extra'] ?? array() );
	}
	echo "\nRESULT:" . wp_json_encode( $res + array( 'start' => $start, 'end' => microtime( true ) ) ) . "\n";
	return;
}

$fails  = 0;
$assert = function ( $name, $cond, $detail = '' ) use ( &$fails ) {
	$fails += $cond ? 0 : 1;
	echo ( $cond ? '  [OK]   ' : '  [FAIL] ' ) . $name . ( $cond ? '' : ' -> ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) ) . "\n";
};
$made   = array();
$orders = array();

/** Un producto con esas unidades: simple, own (tallas con las suyas), parent (total del producto) o pool (bolsa por color). Devuelve lo que se vende. */
$make = function ( $type, $units ) use ( &$made ) {
	if ( 'simple' === $type ) {
		$p = new WC_Product_Simple();
		$p->set_regular_price( '10' );
	} else {
		$a = new WC_Product_Attribute();
		$a->set_name( 'Talla' );
		$a->set_options( array( 'S', 'M' ) );
		$a->set_variation( true );
		$p = new WC_Product_Variable();
		$p->set_attributes( array( $a ) );
	}
	$p->set_name( 'Simultanea ' . $type . ' ' . wp_generate_password( 6, false ) );
	$p->set_low_stock_amount( 0 );
	if ( in_array( $type, array( 'simple', 'parent' ), true ) ) {
		$p->set_manage_stock( true );
		$p->set_stock_quantity( $units );
	}
	$p->save();
	$made[] = $p->get_id();
	if ( 'simple' === $type ) {
		return array( $p->get_id(), $p->get_id() );
	}
	$ids = array();
	foreach ( array( 'S', 'M' ) as $size ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $p->get_id() );
		$v->set_attributes( array( 'talla' => $size ) );
		$v->set_regular_price( '10' );
		if ( 'parent' !== $type ) {
			$v->set_manage_stock( true );
			$v->set_stock_quantity( $units );
			if ( 'pool' === $type ) {
				$v->update_meta_data( DOX_POS_POOL_META, 'coral' );
			}
		}
		$v->save();
		$ids[] = $v->get_id();
	}
	WC_Product_Variable::sync( $p->get_id() );
	return 'own' === $type ? array( $ids[0], $ids[0] ) : $ids; // Con las suyas compite la misma talla; con el total o la bolsa, dos distintas.
};
$left = function ( $id ) {
	dox_pos_pool_forget();
	clean_post_cache( (int) wp_get_post_parent_id( $id ) );
	clean_post_cache( $id );
	return (int) wc_get_product( $id )->get_stock_quantity();
};

/** Corre los trabajos a la vez: el primero arranca y los demás, cuando el primero se detiene (o todos juntos si ninguno se detiene). */
$run = function ( $jobs ) use ( &$orders ) {
	$dir = get_temp_dir() . 'dox-sim-' . wp_generate_password( 8, false );
	wp_mkdir_p( $dir );
	$procs = array();
	foreach ( $jobs as $n => $job ) {
		$job    += array( 'dir' => $dir, 'n' => $n, 'at' => '', 'kind' => 'sale', 'pause' => S_PAUSE, 'wait' => $n && ! empty( $jobs[0]['at'] ) ? 'paused' : 'go' );
		$cmd     = array( PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'error_reporting=0', realpath( $_SERVER['argv'][0] ), '--path=' . ABSPATH, 'eval-file', __FILE__, 'child', base64_encode( wp_json_encode( $job ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$proc    = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'file', $dir . '/err-' . $n, 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
		$procs[] = array( $proc, $pipes[1] );
	}
	for ( $t = time(); count( glob( $dir . '/ready-*' ) ) < count( $jobs ) && time() - $t < 60; ) {
		usleep( 20000 );
	}
	touch( $dir . '/go' );
	$out = array();
	foreach ( $procs as $n => list( $proc, $pipe ) ) {
		$text = stream_get_contents( $pipe );
		proc_close( $proc );
		$res                 = preg_match( '/^RESULT:(.*)$/m', $text, $m ) ? json_decode( $m[1], true ) : array( 'ok' => null, 'order' => 0, 'message' => substr( $text . file_get_contents( $dir . '/err-' . $n ), 0, 300 ), 'start' => 0, 'end' => 0 );
		$res['paused']       = file_exists( $dir . '/paused' );
		$orders[]            = $res['order'];
		$out[]               = $res;
	}
	array_map( 'unlink', glob( $dir . '/*' ) );
	rmdir( $dir );
	return $out;
};

echo 'WooCommerce ' . WC()->version . ', HPOS ' . ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'on' : 'off' ) . "\n";
try {
	echo "== La segunda venta cae a mitad del descuento de la primera ==\n";
	foreach ( array( 'simple', 'own', 'parent', 'pool' ) as $type ) {
		list( $a, $b ) = $make( $type, 2 );
		$r             = $run( array( array( 'lines' => array( array( $a, 1 ) ), 'at' => 'taken' ), array( 'lines' => array( array( $b, 1 ) ) ) ) );
		$assert( "$type, quedan 2: entran las dos y queda en 0", $r[0]['paused'] && $r[0]['ok'] && $r[1]['ok'] && 0 === $left( $a ) && 0 === $left( $b ), array( $r, $left( $a ), $left( $b ) ) );
		list( $a, $b ) = $make( $type, 1 );
		$r             = $run( array( array( 'lines' => array( array( $a, 1 ) ), 'at' => 'taken' ), array( 'lines' => array( array( $b, 1 ) ) ) ) );
		$assert( "$type, queda 1: entra una sola y queda en 0", $r[0]['ok'] && false === $r[1]['ok'] && 0 === $left( $a ) && 0 === $left( $b ), array( $r, $left( $a ), $left( $b ) ) );
	}

	echo "== La segunda venta cae entre el pago y el descuento de la primera ==\n";
	foreach ( array( 'simple', 'own', 'parent', 'pool' ) as $type ) {
		list( $a, $b ) = $make( $type, 1 );
		$r             = $run( array( array( 'lines' => array( array( $a, 1 ) ), 'at' => 'paid' ), array( 'lines' => array( array( $b, 1 ) ) ) ) );
		$assert( "$type, queda 1: entra una sola y queda en 0", $r[0]['paused'] && $r[0]['ok'] && false === $r[1]['ok'] && 0 === $left( $a ) && 0 === $left( $b ), array( $r, $left( $a ), $left( $b ) ) );
	}
	foreach ( array( 'apartado' => array( 'hold' => true, 'hold_hours' => 24 ), 'contraentrega' => array( 'payment' => 'contraentrega' ) ) as $name => $extra ) {
		list( $a ) = $make( 'simple', 1 );
		$r         = $run( array( array( 'lines' => array( array( $a, 1 ) ), 'at' => 'paid', 'extra' => $extra ), array( 'lines' => array( array( $a, 1 ) ) ) ) );
		$assert( "$name, queda 1: entra una sola y queda en 0", $r[0]['paused'] && $r[0]['ok'] && false === $r[1]['ok'] && 0 === $left( $a ), array( $r, $left( $a ) ) );
	}

	list( $a ) = $make( 'simple', 1 );
	$r         = $run( array( array( 'lines' => array( array( $a, 1 ) ), 'at' => 'paid', 'own_status' => true ), array( 'lines' => array( array( $a, 1 ) ), 'own_status' => true ) ) );
	$assert( 'con un estado de pagado propio de la tienda, queda 1: entra una sola y queda en 0', $r[0]['paused'] && $r[0]['ok'] && false === $r[1]['ok'] && 0 === $left( $a ), array( $r, $left( $a ) ) );

	echo "== Con un pedido de la web y con una restauración ==\n";
	list( $a ) = $make( 'simple', 2 );
	$r         = $run( array( array( 'kind' => 'web', 'lines' => array( array( $a, 1 ) ), 'at' => 'taken' ), array( 'lines' => array( array( $a, 1 ) ) ) ) );
	$assert( 'la web se está descontando y la caja vende la otra unidad: entran las dos', $r[0]['paused'] && $r[0]['ok'] && $r[1]['ok'] && 0 === $left( $a ), array( $r, $left( $a ) ) );
	if ( version_compare( WC()->version, '11.3.1', '>=' ) ) { // Antes, WooCommerce no baja la reserva al descontar: la otra venta espera a que el pedido quede restaurado.
		list( $a ) = $make( 'simple', 2 );
		$old       = s_sale( array( array( $a, 1 ) ) );
		$orders[]  = $old['order'];
		dox_pos_order_action( $old['order'], 'cancel' );
		$r = $run( array( array( 'kind' => 'restore', 'order' => $old['order'], 'at' => 'taken' ), array( 'lines' => array( array( $a, 1 ) ) ) ) );
		$assert( 'se está restaurando un pedido y la caja vende la otra unidad: entran los dos', $r[0]['paused'] && $r[0]['ok'] && $r[1]['ok'] && 0 === $left( $a ), array( $r, $left( $a ) ) );
	}

	echo "== Varias líneas ==\n";
	list( $a ) = $make( 'simple', 2 );
	list( $b ) = $make( 'own', 2 );
	list( $c ) = $make( 'pool', 2 );
	$r         = $run( array( array( 'lines' => array( array( $a, 1 ), array( $b, 1 ), array( $c, 1 ) ), 'at' => 'taken' ), array( 'lines' => array( array( $c, 1 ), array( $b, 1 ), array( $a, 1 ) ) ) ) );
	$assert( 'las mismas tres en orden contrario: entran las dos sin trabarse', $r[0]['paused'] && $r[0]['ok'] && $r[1]['ok'] && $r[1]['end'] - $r[1]['start'] < S_PAUSE + 5 && array( 0, 0, 0 ) === array( $left( $a ), $left( $b ), $left( $c ) ), $r );
	list( $a ) = $make( 'simple', 6 );
	list( $b ) = $make( 'simple', 6 );
	$r         = $run( array_map( fn( $i ) => array( 'lines' => $i % 2 ? array( array( $a, 1 ), array( $b, 1 ) ) : array( array( $b, 1 ), array( $a, 1 ) ) ), range( 0, 7 ) ) );
	$assert( 'ocho a la vez en orden cruzado, 6 unidades: entran seis y queda en 0', 6 === count( array_filter( array_column( $r, 'ok' ) ) ) && 0 === $left( $a ) && 0 === $left( $b ), array( $r, $left( $a ), $left( $b ) ) );

	echo "== Un plugin tarda " . S_SLOW . " s dentro del descuento de la primera ==\n";
	$took = fn( $x ) => round( $x['end'] - $x['start'], 1 );
	foreach ( array( 'simple', 'own', 'parent', 'pool', 'cuatro líneas' ) as $type ) {
		foreach ( array( array( 'taken', 5, true, 3 ), array( 'item', 2, true, 3 ), array( 'taken', 2, null, S_WAIT ), array( 'taken', 1, false, S_WAIT ), array( 'paid', 1, false, S_WAIT ) ) as list( $at, $units, $enters, $max ) ) {
			$pairs = 'cuatro líneas' === $type ? array( $make( 'simple', $units ), $make( 'own', $units ), $make( 'parent', $units ), $make( 'pool', $units ) ) : array( $make( $type, $units ) );
			$r     = $run( array( array( 'lines' => array_map( fn( $p ) => array( $p[0], 1 ), $pairs ), 'at' => $at, 'pause' => S_SLOW ), array( 'lines' => array_map( fn( $p ) => array( $p[1], 1 ), $pairs ) ) ) );
			$now   = array_map( fn( $p ) => $left( $p[1] ), $pairs );
			$good  = array_fill( 0, count( $pairs ), $units - 1 - ( $r[1]['ok'] ? 1 : 0 ) );
			$name  = "$type, " . ( 1 === $units ? 'queda 1' : "quedan $units" ) . ", $at: " . ( $enters ? 'entra' : ( null === $enters ? 'entra o se rechaza' : 'no entra' ) ) . ' sin esperar al plugin';
			$assert( $name . ' (' . $took( $r[1] ) . ' s' . ( null === $enters ? ( $r[1]['ok'] ? ', entró' : ', rechazada' ) : '' ) . ')', $r[0]['paused'] && $r[0]['ok'] && ( null === $enters ? null !== $r[1]['ok'] : $enters === $r[1]['ok'] ) && $took( $r[1] ) < $max && $good === $now, array( $r, $now ) );
		}
	}

	echo "== El turno se suelta ==\n";
	list( $a ) = $make( 'simple', 2 );
	update_post_meta( $a, '_low_stock_amount', 1 );
	$r = $run( array( array( 'lines' => array( array( $a, 1 ) ), 'at' => 'mail' ), array( 'lines' => array( array( $a, 1 ) ) ) ) );
	$assert( 'con el correo de "quedan pocas" lento, la otra venta no lo espera', $r[0]['paused'] && $r[0]['ok'] && $r[1]['ok'] && $r[1]['end'] < $r[0]['end'] && $r[1]['end'] - $r[1]['start'] < S_PAUSE, $r );
	$locks = fn( $id ) => function_exists( 'dox_pos_stock_lock_names' ) ? array_filter( dox_pos_stock_lock_names( array( wc_get_product( $id ) ) ), fn( $l ) => null !== $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $l ) ) ) : array( 'no existe' );
	list( $a ) = $make( 'simple', 3 );
	$ok        = s_sale( array( array( $a, 1 ) ) );
	$no        = s_sale( array( array( $a, 9 ) ) );
	$orders[]  = $ok['order'];
	$assert( 'después de una venta y de una rechazada no queda ninguno puesto', $ok['ok'] && ! $no['ok'] && ! $locks( $a ) && ! dox_pos_pool_lock_depth(), array( $ok, $no, $locks( $a ), dox_pos_pool_lock_depth() ) );
	foreach ( array( 'woocommerce_order_status_processing' => 5, 'woocommerce_updated_product_stock' => 1 ) as $hook => $priority ) {
		$boom = function () {
			throw new Exception( 'plugin roto' );
		};
		add_action( $hook, $boom, $priority );
		$r = s_sale( array( array( $a, 1 ) ) );
		remove_action( $hook, $boom, $priority );
		$orders[] = $r['order'];
		$assert( "otro plugin revienta en $hook: tampoco", ! $locks( $a ) && ! dox_pos_pool_lock_depth(), array( $r, $locks( $a ), dox_pos_pool_lock_depth() ) );
	}
	// Un pedido que no es de la caja: nadie más suelta el turno por él.
	foreach ( array( 'revienta al descontar' => 'woocommerce_updated_product_stock', 'dice que no se descuente cuando el turno ya está tomado' => 'woocommerce_can_reduce_order_stock' ) as $name => $hook ) {
		list( $a ) = $make( 'simple', 3 );
		$held      = null;
		$boom      = function ( $can ) use ( $hook, $a, $locks, &$held ) {
			$held = count( $locks( $a ) );
			if ( 'woocommerce_can_reduce_order_stock' === $hook ) {
				return false;
			}
			throw new Exception( 'plugin roto' );
		};
		$o         = wc_create_order( array( 'created_via' => 'checkout' ) );
		$orders[]  = $o->get_id();
		$o->add_product( wc_get_product( $a ), 1 );
		$o->calculate_totals();
		$o->save();
		add_filter( $hook, $boom, PHP_INT_MAX );
		$o->payment_complete();
		remove_filter( $hook, $boom, PHP_INT_MAX );
		$assert( "pedido de la web y otro plugin $name: tampoco", 1 === $held && ! $locks( $a ) && ! dox_pos_pool_lock_depth(), array( $held, $locks( $a ), dox_pos_pool_lock_depth() ) );
	}
	list( $a, $b ) = $make( 'pool', 1 );
	list( $c )     = $make( 'parent', 1 );
	$names         = fn() => array_merge( dox_pos_pool_lock_names( array( wc_get_product( $a ), wc_get_product( $c ) ) ), dox_pos_stock_lock_names( array( wc_get_product( $a ), wc_get_product( $c ) ) ) );
	$here          = $names();
	$real          = $wpdb->prefix;
	$wpdb->prefix  = $real . 'otra_';
	$there         = $names();
	$wpdb->prefix  = $real;
	$assert( 'los candados de otra tienda del mismo servidor se llaman distinto y ninguno pasa de 64 letras', 4 === count( $here ) && 4 === count( $there ) && ! array_intersect( $here, $there ) && max( array_map( 'strlen', $here ) ) <= 64, array( $here, $there ) );
} finally {
	foreach ( array_filter( array_unique( $orders ) ) as $oid ) {
		$o = wc_get_order( $oid );
		if ( $o ) {
			$o->delete( true );
		}
	}
	foreach ( $made as $id ) {
		$wpdb->delete( dox_pos_stock_log_table(), array( 'product_id' => $id ) );
		$p = wc_get_product( $id );
		if ( $p ) {
			$p->delete( true );
		}
	}
}
echo $fails ? "FAILED: $fails\n" : "ALL OK\n";
exit( $fails ? 1 : 0 );
