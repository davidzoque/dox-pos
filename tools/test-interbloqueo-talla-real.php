<?php
/**
 * Prueba que cruza includes/stock-retry.php con includes/stock-sync.php: un interbloqueo al vender la última unidad
 * de un grupo con una sola talla real. Tiene que quedar agotada, con su precio y sin venderse dos veces. Cada venta va
 * en su propio proceso, para que el final de la petición (donde trabaja stock-sync) sea el de verdad. Fuera del zip.
 *
 *     wp eval-file tools/test-interbloqueo-talla-real.php
 *
 * SOLO en una tienda local de pruebas: crea productos y pedidos y cambia ajustes; al terminar lo deja como estaba.
 *
 * @package DoxPos
 */

if ( ! defined( 'WP_CLI' ) || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	exit( "Solo en una tienda local.\n" );
}

global $wpdb;
wp_set_current_user( 1 );
add_filter( 'pre_wp_mail', '__return_true' );

/** La consulta con la que se cambian las existencias de $id. */
function x_is_stock_update( $q, $id ) {
	global $wpdb;
	return (bool) preg_match( "/^UPDATE {$wpdb->postmeta} SET meta_value = .* WHERE post_id = $id AND meta_key='_stock'/", $q );
}

/** Lanza este mismo archivo en otro proceso. */
function x_start( $job ) {
	$err  = tempnam( get_temp_dir(), 'dox-x-' );
	$cmd  = array( PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'error_reporting=0', realpath( $_SERVER['argv'][0] ), '--path=' . ABSPATH, 'eval-file', __FILE__, 'child', base64_encode( wp_json_encode( $job ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	$proc = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'file', $err, 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
	return array( $proc, $pipes[1], $err );
}

/** Espera a que termine y devuelve lo que dijo. */
function x_end( $started ) {
	list( $proc, $pipe, $err ) = $started;
	$text = stream_get_contents( $pipe );
	proc_close( $proc );
	$res = preg_match( '/^RESULT:(.*)$/m', $text, $m ) ? json_decode( $m[1], true ) : array( 'ok' => false, 'error' => 'crash: ' . substr( $text . file_get_contents( $err ), 0, 300 ) );
	unlink( $err );
	if ( ! empty( $res['order'] ) ) {
		$GLOBALS['x_orders'][] = $res['order'];
	}
	return $res;
}

/** Espera un archivo que deja otro proceso. */
function x_wait_file( $file ) {
	for ( $i = 0; $i < 3000 && ! file_exists( $file ); $i++ ) {
		usleep( 10000 );
		clearstatcache();
	}
}

/* ---------------------------------------------------------------------
 * Los otros procesos: una venta, una entrada, un cambio de pedido, o quien provoca el interbloqueo
 * ------------------------------------------------------------------- */
if ( isset( $args[0] ) && 'child' === $args[0] ) {
	$job = json_decode( base64_decode( $args[1] ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	if ( 'holder' === $job['do'] ) {
		// Un interbloqueo de verdad: cuando la venta va a descontar, esta conexión toma la fila de existencias; la venta
		// se queda esperándola con las filas anteriores del mismo producto en su poder, y entonces aquí se pide la
		// primera. Esta conexión pesa más, así que la base corta la venta.
		$rows  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id", $job['id'] ) ) );
		$stock = (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock'", $job['id'] ) );
		x_wait_file( $job['file'] . '-ask' );
		$wpdb->query( 'START TRANSACTION' );
		for ( $i = 0; $i < 300; $i++ ) {
			$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('dox_lock_weight_$i', '1', 'no')" );
		}
		$wpdb->query( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = $stock FOR UPDATE" );
		touch( $job['file'] . '-held' );
		$seen = false;
		for ( $i = 0; $i < 1000 && ! $seen; $i++ ) {
			usleep( 10000 );
			foreach ( $wpdb->get_results( 'SHOW FULL PROCESSLIST', ARRAY_A ) as $r ) {
				$seen = $seen || x_is_stock_update( (string) $r['Info'], $job['id'] );
			}
		}
		usleep( 200000 );
		$got = $wpdb->query( "UPDATE {$wpdb->postmeta} SET meta_value = meta_value WHERE meta_id = {$rows[0]}" );
		$wpdb->query( 'ROLLBACK' );
		echo 'RESULT:' . wp_json_encode( array( 'ok' => $seen && false !== $got && $rows[0] < $stock ) ) . "\n";
		return;
	}
	$hits = array(); // Los intentos.
	add_filter(
		'query',
		function ( $q ) use ( &$hits, $job ) {
			global $wpdb;
			static $n = 0;
			if ( empty( $job['watch'] ) || ! x_is_stock_update( $q, $job['watch'] ) ) {
				return $q;
			}
			$n++;
			$hits[] = $n;
			if ( 1 === $n && ! empty( $job['file'] ) ) { // Que la otra conexión tome la fila justo ahora.
				touch( $job['file'] . '-ask' );
				x_wait_file( $job['file'] . '-held' );
			}
			if ( $n <= ( $job['reject'] ?? 0 ) ) {
				if ( 'entry' === $job['do'] ) { // Dentro de una transacción, un interbloqueo la deshace entera.
					mysqli_query( $wpdb->dbh, 'ROLLBACK' ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
				}
				return "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'test'";
			}
			return $q;
		}
	);
	if ( ! empty( $job['go'] ) ) { // La carrera: todos a la vez.
		touch( $job['go'] . '-ready-' . getmypid() );
		x_wait_file( $job['go'] );
	}
	if ( 'sale' === $job['do'] ) {
		$out = dox_pos_create_order( array( 'ref' => wp_generate_uuid4(), 'lines' => array( array( 'id' => $job['id'], 'qty' => 1 ) ), 'payment' => 'efectivo' ), false );
	} elseif ( 'entry' === $job['do'] ) {
		$out = dox_pos_create_entry( array( 'ref' => wp_generate_uuid4(), 'lines' => array( array( 'id' => $job['id'], 'qty' => 5 ) ) ) );
	} else {
		$out = dox_pos_order_action( $job['id'], 'cancel' );
	}
	echo 'RESULT:' . wp_json_encode(
		array(
			'ok'    => ! is_wp_error( $out ),
			'error' => is_wp_error( $out ) ? $out->get_error_code() : '',
			'order' => 'sale' === $job['do'] && ! is_wp_error( $out ) ? (int) $out['order']['id'] : 0,
			'tries' => count( $hits ),
		)
	) . "\n";
	return;
}

$fails  = 0;
$assert = function ( $name, $cond, $detail = '' ) use ( &$fails ) {
	$fails += $cond ? 0 : 1;
	echo ( $cond ? '  [OK]   ' : '  [FAIL] ' ) . $name . ( $cond || '' === $detail ? '' : ' -> ' . $detail ) . "\n";
};

$GLOBALS['x_orders'] = array();
$made                = array();
$old_opt             = get_option( 'dox_pos_products', array() );
$old_hide            = get_option( 'woocommerce_hide_out_of_stock_items' );
$old_fix             = get_option( DOX_POS_STOCK_FIX_OPTION );
$tax                 = 'pa_talla'; // Tiene que ser una talla para la caja.
$new_tax             = ! wc_attribute_taxonomy_id_by_name( 'talla' );
$new_terms           = array();
$sizes               = array( '6-12 meses', '12-18 meses', '18-24 meses', '2-3 años' );
echo 'WooCommerce ' . WC()->version . ', HPOS ' . ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'on' : 'off' ) . "\n";

try {
	if ( $new_tax ) {
		wc_create_attribute( array( 'name' => 'Talla', 'slug' => 'talla' ) );
	}
	if ( ! taxonomy_exists( $tax ) ) {
		register_taxonomy( $tax, array( 'product', 'product_variation' ) );
	}
	$terms = array();
	foreach ( $sizes as $s ) {
		$t = get_term_by( 'name', $s, $tax );
		if ( ! $t ) {
			$t           = get_term( wp_insert_term( $s, $tax )['term_id'], $tax );
			$new_terms[] = $t->term_id;
		}
		$terms[] = $t;
	}

	// Una unidad para las cuatro tallas y una sola talla real, la primera. Con distancia 1 se ofrecen las dos primeras.
	$make = function ( $mode ) use ( $tax, $terms, &$made ) {
		$a = new WC_Product_Attribute();
		$a->set_id( wc_attribute_taxonomy_id_by_name( $tax ) );
		$a->set_name( $tax );
		$a->set_options( wp_list_pluck( $terms, 'term_id' ) );
		$a->set_variation( true );
		$p = new WC_Product_Variable();
		$p->set_name( 'Interbloqueo talla real ' . wp_generate_password( 6, false ) );
		$p->set_status( 'publish' );
		$p->set_attributes( array( $a ) );
		if ( 'parent' === $mode ) {
			$p->set_manage_stock( true );
			$p->set_stock_quantity( 1 );
		}
		$pid    = $p->save();
		$made[] = $pid;
		$ids    = array();
		foreach ( $terms as $i => $t ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $pid );
			$v->set_attributes( array( $tax => $t->slug ) );
			$v->set_regular_price( '50' );
			$v->set_status( 'publish' );
			if ( 'pool' === $mode ) {
				$v->set_manage_stock( true );
				$v->set_stock_quantity( 1 );
				$v->update_meta_data( DOX_POS_POOL_META, 'g' );
			}
			if ( 0 === $i ) {
				$v->update_meta_data( DOX_POS_REAL_SIZE_META, 'yes' );
			}
			$ids[] = $v->save();
		}
		WC_Product_Variable::sync( $pid );
		dox_pos_stock_flush();
		return array( $pid, $ids );
	};

	// Lo guardado, sin nada recordado: unidades, tallas que se ofrecen, tallas sin el término de agotado, estado y precio.
	// Con el producto agotado entero manda su propio término: el de cada talla queda como lo dejó WooCommerce.
	$look = function ( $pid, $ids, $mode ) use ( $wpdb ) {
		wp_cache_flush();
		dox_pos_pool_forget();
		dox_pos_real_forget();
		$units = $wpdb->get_col( "SELECT CAST( meta_value AS SIGNED ) FROM {$wpdb->postmeta} WHERE meta_key = '_stock' AND post_id IN ( " . implode( ',', 'pool' === $mode ? $ids : array( $pid ) ) . ' ) ORDER BY post_id' );
		$offer = implode( '', array_map( fn( $i ) => wc_get_product( $i )->is_in_stock() && 'instock' === wc_get_product( $i )->get_stock_status() ? '1' : '0', $ids ) );
		$shown = has_term( 'outofstock', 'product_visibility', $pid ) ? 'none' : implode( '', array_map( fn( $i ) => has_term( 'outofstock', 'product_visibility', $i ) ? '0' : '1', $ids ) );
		$price = get_post_meta( $pid, '_price', true ) . '/' . (float) $wpdb->get_var( $wpdb->prepare( "SELECT min_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $pid ) );
		return implode( '', $units ) . " $offer $shown " . get_post_meta( $pid, '_stock_status', true ) . " $price";
	};
	$moves = fn( $pid ) => implode( ',', $wpdb->get_col( $wpdb->prepare( "SELECT delta FROM %i WHERE product_id = %d AND reason <> 'create' ORDER BY id", dox_pos_stock_log_table(), $pid ) ) );
	$taken = fn( $oid ) => implode( ',', array_map( fn( $i ) => (string) $i->get_meta( '_reduced_stock' ), array_values( wc_get_order( $oid )->get_items() ) ) );
	$run   = fn( $job ) => x_end( x_start( $job ) );

	update_option( 'dox_pos_products', array_merge( (array) $old_opt, array( 'real_near' => 1 ) ) );
	foreach ( array( 'parent', 'pool' ) as $mode ) {
		$n       = 'pool' === $mode ? 4 : 1;
		$sold    = str_repeat( '0', $n ) . ' 0000 none outofstock 50/50';
		$one     = str_repeat( '1', $n ) . ' 1100 1100 instock 50/50';
		$carrier = fn( $pid, $id ) => 'pool' === $mode ? $id : $pid; // Quien lleva las existencias.
		foreach ( array( 'yes', 'no' ) as $hide ) {
			update_option( 'woocommerce_hide_out_of_stock_items', $hide );
			echo "$mode, hide out of stock: $hide\n";

			list( $pid, $ids ) = $make( $mode );
			$assert( 'before: the actual size and the next one are offered, with a price', $one === $look( $pid, $ids, $mode ), $look( $pid, $ids, $mode ) );
			$from = $moves( $pid );
			$file = get_temp_dir() . 'dox-x-hold-' . getmypid();
			$hold = x_start( array( 'do' => 'holder', 'id' => $carrier( $pid, $ids[0] ), 'file' => $file ) );
			$r    = $run( array( 'do' => 'sale', 'id' => $ids[0], 'watch' => $carrier( $pid, $ids[0] ), 'file' => $file ) );
			$h    = x_end( $hold );
			array_map( 'unlink', glob( $file . '-*' ) );
			$assert( 'a real deadlock while selling the last unit: the second attempt gets in', $h['ok'] && $r['ok'] && 2 === $r['tries'] && '1' === $taken( $r['order'] ), wp_json_encode( array( $h, $r ) ) );
			$assert( 'sold out in every size, and it keeps its price', $sold === $look( $pid, $ids, $mode ), $look( $pid, $ids, $mode ) );
			$assert( 'one movement of -1 in the ledger', '-1' === ltrim( substr( $moves( $pid ), strlen( $from ) ), ',' ), $moves( $pid ) );
			$again = array( $run( array( 'do' => 'sale', 'id' => $ids[0] ) ), $run( array( 'do' => 'sale', 'id' => $ids[1] ) ) );
			$assert( 'it is not sold twice, neither that size nor the next one', ! $again[0]['ok'] && ! $again[1]['ok'] && $sold === $look( $pid, $ids, $mode ), wp_json_encode( $again ) );
			$e = $run( array( 'do' => 'entry', 'id' => $ids[1], 'watch' => $carrier( $pid, $ids[1] ), 'reject' => 9 ) );
			$assert( 'a stock entry undone by a deadlock leaves it sold out, with its price', 'dox_pos_no_guardada' === $e['error'] && $sold === $look( $pid, $ids, $mode ), wp_json_encode( $e ) . ' ' . $look( $pid, $ids, $mode ) );
			$c = $run( array( 'do' => 'cancel', 'id' => $r['order'], 'watch' => $carrier( $pid, $ids[0] ), 'reject' => 2 ) );
			$assert( 'cancelling with two deadlocks: back as it was', $c['ok'] && 3 === $c['tries'] && $one === $look( $pid, $ids, $mode ), wp_json_encode( $c ) . ' ' . $look( $pid, $ids, $mode ) );

			list( $pid, $ids ) = $make( $mode );
			$r = $run( array( 'do' => 'sale', 'id' => $ids[0], 'watch' => $carrier( $pid, $ids[0] ), 'reject' => 9 ) );
			$assert( 'the unit could not be taken: still offered, with its price, and the order line says so', $r['ok'] && 3 === $r['tries'] && '' === $taken( $r['order'] ) && $one === $look( $pid, $ids, $mode ), wp_json_encode( $r ) . ' ' . $look( $pid, $ids, $mode ) );
			$c = $run( array( 'do' => 'cancel', 'id' => $r['order'] ) );
			$assert( 'and cancelling it does not add a second unit', $c['ok'] && $one === $look( $pid, $ids, $mode ), $look( $pid, $ids, $mode ) );

			if ( 'pool' === $mode ) {
				$r = $run( array( 'do' => 'sale', 'id' => $ids[0], 'watch' => $ids[1], 'reject' => 9 ) );
				$again = $run( array( 'do' => 'sale', 'id' => $ids[1] ) );
				$assert( 'a sister size that could not be moved is not sold: the pool is empty', $r['ok'] && ! $again['ok'], wp_json_encode( array( $r, $again ) ) . ' ' . $look( $pid, $ids, $mode ) );
			}
		}

		echo "$mode: four sales at once of the last unit, two deadlocks each\n";
		for ( $round = 1; $round <= 3; $round++ ) {
			list( $pid, $ids ) = $make( $mode );
			$go    = get_temp_dir() . 'dox-x-go-' . getmypid();
			$procs = array();
			foreach ( array( 0, 1, 0, 1 ) as $i ) {
				$procs[] = x_start( array( 'do' => 'sale', 'id' => $ids[ $i ], 'watch' => $carrier( $pid, $ids[ $i ] ), 'reject' => 2, 'go' => $go ) );
			}
			for ( $i = 0; $i < 3000 && count( glob( $go . '-ready-*' ) ) < 4; $i++ ) {
				usleep( 10000 );
			}
			touch( $go );
			$res = array_map( 'x_end', $procs );
			array_map( 'unlink', array_merge( array( $go ), glob( $go . '-ready-*' ) ) );
			$assert( "round $round: exactly one is sold, and it ends sold out with its price", 1 === count( array_filter( array_column( $res, 'ok' ) ) ) && $sold === $look( $pid, $ids, $mode ), wp_json_encode( $res ) . ' ' . $look( $pid, $ids, $mode ) );
		}
	}
} finally {
	foreach ( $GLOBALS['x_orders'] as $oid ) {
		$o = wc_get_order( $oid );
		if ( $o ) {
			$o->delete( true );
		}
	}
	foreach ( $made as $pid ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation'", $pid ) ) as $vid ) {
			wp_delete_post( $vid, true );
		}
		wp_delete_post( $pid, true );
		$wpdb->delete( dox_pos_stock_log_table(), array( 'product_id' => $pid ) );
	}
	foreach ( $new_terms as $tid ) {
		wp_delete_term( $tid, $tax );
	}
	if ( $new_tax ) {
		wc_delete_attribute( wc_attribute_taxonomy_id_by_name( $tax ) );
	}
	update_option( 'dox_pos_products', $old_opt );
	update_option( 'woocommerce_hide_out_of_stock_items', $old_hide );
	as_unschedule_all_actions( DOX_POS_STOCK_FIX_HOOK ); // La que encoló el cambio de distancia.
	update_option( DOX_POS_STOCK_FIX_OPTION, $old_fix );
	dox_pos_stock_dirty( 0, true );
}
echo $fails ? "FAILED: $fails\n" : "ALL OK\n";
