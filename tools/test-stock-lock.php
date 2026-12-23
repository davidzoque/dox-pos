<?php
/**
 * Pruebas de includes/stock-retry.php (que una venta no se quede sin descontar) y de la edición que mueve la
 * diferencia. Solo en una tienda local de pruebas: crea productos y pedidos, y al final los borra.
 *
 *   wp eval-file tools/test-stock-lock.php              Forzadas: otra conexión bloquea la fila.
 *   wp eval-file tools/test-stock-lock.php null         Solo los productos sin número (_stock en NULL).
 *   wp eval-file tools/test-stock-lock.php race 10      Carrera libre: 10 rondas de 12 ventas y una edición a la vez.
 *
 * @package DoxPos
 */

if ( ! defined( 'WP_CLI' ) || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	exit( "Solo en una tienda local.\n" );
}

global $wpdb;
wp_set_current_user( 1 );
add_filter( 'pre_wp_mail', '__return_true' );

// Lo que llega al registro de WooCommerce desde la consulta de existencias.
$GLOBALS['t_log'] = array();
add_filter(
	'woocommerce_logger_log_message',
	function ( $message, $level, $context ) {
		if ( 'dox-pos-stock' === ( $context['source'] ?? '' ) ) {
			$GLOBALS['t_log'][] = $message;
		}
		return $message;
	},
	10,
	3
);

function t_stock( $id ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock'", $id ) );
}

function t_lookup( $id ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT stock_quantity FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id = %d", $id ) );
}

function t_kardex( $id ) {
	global $wpdb;
	$col = 'product_variation' === get_post_type( $id ) ? 'variation_id' : 'product_id';
	return $wpdb->get_results( $wpdb->prepare( 'SELECT delta, reason FROM %i WHERE %i = %d ORDER BY id', dox_pos_stock_log_table(), $col, $id ), ARRAY_A );
}

function t_cat() {
	return (int) get_option( 'default_product_cat' );
}

function t_product( $stock, $manage = true ) {
	$p = new WC_Product_Simple();
	$p->set_name( 'Lock test ' . wp_generate_password( 6, false ) );
	$p->set_regular_price( '10' );
	$p->set_category_ids( array( t_cat() ) );
	$p->set_manage_stock( $manage );
	if ( $manage && null !== $stock ) {
		$p->set_stock_quantity( $stock );
	}
	$p->save();
	$GLOBALS['t_made'][] = $p->get_id();
	return $p->get_id();
}

/**
 * Un producto variable con dos tallas. $mode: own (cada una las suyas), pool (una bolsa) o parent (el total).
 */
function t_variable( $stock, $mode ) {
	$tax = 'pa_locktalla';
	if ( ! taxonomy_exists( $tax ) ) {
		if ( ! wc_attribute_taxonomy_id_by_name( $tax ) ) {
			wc_create_attribute( array( 'name' => 'locktalla', 'slug' => 'locktalla' ) );
		}
		register_taxonomy( $tax, 'product' );
	}
	$terms = array();
	foreach ( array( 'uno', 'dos' ) as $n ) {
		$t       = term_exists( $n, $tax ) ?: wp_insert_term( $n, $tax );
		$terms[] = (int) $t['term_id'];
	}
	$a = new WC_Product_Attribute();
	$a->set_id( wc_attribute_taxonomy_id_by_name( $tax ) );
	$a->set_name( $tax );
	$a->set_options( $terms );
	$a->set_variation( true );
	$p = new WC_Product_Variable();
	$p->set_name( 'Lock test ' . wp_generate_password( 6, false ) );
	$p->set_attributes( array( $a ) );
	$p->set_category_ids( array( t_cat() ) );
	if ( 'parent' === $mode ) {
		$p->set_manage_stock( true );
		$p->set_stock_quantity( $stock );
	}
	$p->save();
	wp_set_object_terms( $p->get_id(), $terms, $tax );
	$vids = array();
	foreach ( array( 'uno', 'dos' ) as $n ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $p->get_id() );
		$v->set_attributes( array( $tax => $n ) );
		$v->set_regular_price( '10' );
		if ( 'parent' !== $mode ) {
			$v->set_manage_stock( true );
			$v->set_stock_quantity( $stock );
		}
		if ( 'pool' === $mode ) {
			$v->update_meta_data( DOX_POS_POOL_META, 'g' );
		}
		dox_pos_stock_quiet( true );
		$v->save();
		dox_pos_stock_quiet( false );
		$vids[] = $v->get_id();
	}
	$GLOBALS['t_made'] = array_merge( $GLOBALS['t_made'] ?? array(), $vids, array( $p->get_id() ) );
	return array( $p->get_id(), $vids, $terms );
}

function t_sale( $id ) {
	$out = dox_pos_create_order( array( 'lines' => array( array( 'id' => $id, 'qty' => 1 ) ), 'payment' => 'efectivo', 'ref' => wp_generate_uuid4() ), false );
	if ( ! is_wp_error( $out ) ) {
		$GLOBALS['t_orders'][] = (int) $out['order']['id'];
	}
	return $out;
}

function t_edit( $id, $qty, $base ) {
	return dox_pos_update_product( $id, array( 'name' => get_post( $id )->post_title, 'publish' => true, 'price' => '10', 'categories' => array( t_cat() ), 'qty' => $qty, 'qty_base' => $base ) );
}

/** Deja un producto como lo deja "Gestionar inventario" en lote de WooCommerce: controla existencias y no tiene número. */
function t_null( $id ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = NULL WHERE post_id = %d AND meta_key = '_stock'", $id ) );
	clean_post_cache( $id );
	dox_pos_pool_forget();
}

/** Lo que hay de verdad: "NULL" o el número. */
function t_raw( $id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock'", $id ) );
	return ! $row ? 'none' : ( null === $row->meta_value ? 'NULL' : (string) (int) $row->meta_value );
}

/** Los movimientos del kardex desde la fila $from, separados por comas. */
function t_deltas( $id, $from = 0 ) {
	return implode( ',', array_slice( array_column( t_kardex( $id ), 'delta' ), $from ) );
}

function t_entry( $id, $qty ) {
	$out = dox_pos_create_entry( array( 'lines' => array( array( 'id' => $id, 'qty' => $qty ) ) ) );
	if ( ! is_wp_error( $out ) ) {
		$GLOBALS['t_entries'][] = (int) $out['id'];
	}
	return $out;
}

/** Productos que controlan existencias sin tener número. */
function t_null_cases( $assert ) {
	echo "No number in _stock: editing\n";
	$id = t_product( null ); // Así lo crea la API con manage_stock y sin cantidad.
	$assert( 'simple product: it starts as NULL', 'NULL' === t_raw( $id ), t_raw( $id ) );
	$out = t_edit( $id, array( '' => array( '0' => 7 ) ), array( '' => array( '0' => 0 ) ) );
	$assert( 'simple product to 7: stored, in the lookup table, in stock, one ledger row of +7', ! is_wp_error( $out ) && '7' === t_raw( $id ) && 7 === t_lookup( $id ) && 'instock' === wc_get_product( $id )->get_stock_status() && '7' === t_deltas( $id ), t_raw( $id ) . ' ledger ' . t_deltas( $id ) );
	t_edit( $id, array( '' => array( '0' => 9 ) ), array( '' => array( '0' => 7 ) ) );
	$assert( 'and from there to 9', '9' === t_raw( $id ) && '7,2' === t_deltas( $id ), t_raw( $id ) . ' ledger ' . t_deltas( $id ) );

	list( $pid, $vids, $terms ) = t_variable( 5, 'own' );
	t_null( $vids[0] );
	$model = dox_pos_product_model( wc_get_product( $pid ) );
	$col   = (string) ( $model['variations'][0]['color'] ?? '' );
	$out   = t_edit( $pid, array( $col => array( $terms[0] => 7, $terms[1] => 5 ) ), array( $col => array( $terms[0] => 0, $terms[1] => 5 ) ) );
	$assert( 'variation to 7: stored, in stock, +7 in the ledger; the other stays at 5', ! is_wp_error( $out ) && '7' === t_raw( $vids[0] ) && 7 === t_lookup( $vids[0] ) && 'instock' === wc_get_product( $vids[0] )->get_stock_status() && '7' === t_deltas( $vids[0] ) && '5' === t_raw( $vids[1] ) && '' === t_deltas( $vids[1] ), t_raw( $vids[0] ) . '/' . t_raw( $vids[1] ) . ' ledger ' . t_deltas( $vids[0] ) . ( is_wp_error( $out ) ? $out->get_error_message() : '' ) );

	echo "No number in _stock: everything else that adds or subtracts\n";
	$id  = t_product( null );
	$out = t_entry( $id, 5 );
	$assert( 'stock entry of 5: 5 stored, +5', '5' === t_raw( $id ) && '5' === t_deltas( $id ) && 'instock' === wc_get_product( $id )->get_stock_status(), t_raw( $id ) . ' ledger ' . t_deltas( $id ) );
	if ( ! is_wp_error( $out ) ) {
		dox_pos_cancel_entry( (int) $out['id'] );
	}
	$assert( 'voiding it: back to 0, out of stock', '0' === t_raw( $id ) && 'outofstock' === wc_get_product( $id )->get_stock_status(), t_raw( $id ) );
	$id = t_product( null );
	wc_update_product_stock( wc_get_product( $id ), 2, 'decrease' );
	wc_update_product_stock( wc_get_product( $id ), 2, 'increase' );
	$assert( 'taking 2 and giving them back leaves 0', '0' === t_raw( $id ) && '-2,2' === t_deltas( $id ), t_raw( $id ) . ' ledger ' . t_deltas( $id ) );
	list( $pid, $vids ) = t_variable( 0, 'parent' );
	t_null( $pid );
	t_entry( $vids[0], 5 );
	$assert( 'stock entry when the parent carries the total', '5' === t_raw( $pid ), t_raw( $pid ) );

	// En una bolsa, la talla sin número tiene lo de la bolsa.
	foreach ( array( 'the size without a number' => 0, 'its sister' => 1 ) as $who => $i ) {
		list( $pid, $vids ) = t_variable( 10, 'pool' );
		t_null( $vids[0] );
		t_entry( $vids[ $i ], 5 );
		$assert( "shared pool of 10, entry of 5 on $who: 15 in both, +5", '15' === t_raw( $vids[0] ) && '15' === t_raw( $vids[1] ) && '5' === t_deltas( $vids[ $i ] ), t_raw( $vids[0] ) . '/' . t_raw( $vids[1] ) . ' ledger ' . t_deltas( $vids[ $i ] ) );
	}
	list( $pid, $vids ) = t_variable( 10, 'pool' );
	t_null( $vids[0] );
	$out = dox_pos_write_off( array( 'reason' => 'damaged', 'lines' => array( array( 'id' => $vids[1], 'qty' => 2 ) ) ) );
	$assert( 'write-off of 2 on its sister: 8 in both', ! is_wp_error( $out ) && '8' === t_raw( $vids[0] ) && '8' === t_raw( $vids[1] ), t_raw( $vids[0] ) . '/' . t_raw( $vids[1] ) . ( is_wp_error( $out ) ? ' ' . $out->get_error_message() : '' ) );
	list( $pid, $vids ) = t_variable( 10, 'pool' );
	t_null( $vids[0] );
	t_sale( $vids[1] );
	$assert( 'sale of its sister: 9 in both', '9' === t_raw( $vids[0] ) && '9' === t_raw( $vids[1] ), t_raw( $vids[0] ) . '/' . t_raw( $vids[1] ) );
	list( $pid, $vids ) = t_variable( 10, 'pool' );
	t_null( $vids[0] );
	$v = wc_get_product( $vids[0] );
	$v->set_stock_quantity( 12 );
	$v->save();
	$assert( 'writing 12 on it: 12 in both, +2 in the ledger', '12' === t_raw( $vids[0] ) && '12' === t_raw( $vids[1] ) && '2' === t_deltas( $vids[0] ), t_raw( $vids[0] ) . '/' . t_raw( $vids[1] ) . ' ledger ' . t_deltas( $vids[0] ) );
	list( $pid, $vids ) = t_variable( 10, 'pool' );
	t_null( $vids[0] );
	t_null( $vids[1] );
	t_entry( $vids[0], 5 );
	$assert( 'nobody in the pool has a number: 5 in both', '5' === t_raw( $vids[0] ) && '5' === t_raw( $vids[1] ), t_raw( $vids[0] ) . '/' . t_raw( $vids[1] ) );
}

/* ---------------------------------------------------------------------
 * Los procesos de la carrera
 * ------------------------------------------------------------------- */
if ( isset( $args[0] ) && 'child' === $args[0] ) {
	$job = json_decode( base64_decode( $args[1] ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	touch( $job['dir'] . '/ready-' . getmypid() );
	while ( ! file_exists( $job['dir'] . '/go' ) ) {
		usleep( 2000 );
		clearstatcache();
	}
	usleep( (int) $job['delay'] );
	$out = 'sale' === $job['kind']
		? t_sale( $job['id'] )
		: t_edit( $job['id'], array( '' => array( '0' => 120 ) ), array( '' => array( '0' => 100 ) ) );
	echo 'RESULT:' . wp_json_encode(
		array(
			'kind'  => $job['kind'],
			'ok'    => ! is_wp_error( $out ),
			'error' => is_wp_error( $out ) ? $out->get_error_code() : '',
			'order' => 'sale' === $job['kind'] && ! is_wp_error( $out ) ? (int) $out['order']['id'] : 0,
			'log'   => $GLOBALS['t_log'],
		)
	) . "\n";
	return;
}

$fails  = 0;
$assert = function ( $name, $cond, $detail = '' ) use ( &$fails ) {
	if ( ! $cond ) {
		$fails++;
	}
	echo ( $cond ? '  [OK]   ' : '  [FAIL] ' ) . $name . ( $cond || '' === $detail ? '' : ' -> ' . $detail ) . "\n";
};
$GLOBALS['t_made']   = array();
$GLOBALS['t_orders'] = array();
$hpos                = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
echo 'WooCommerce ' . WC()->version . ', HPOS ' . ( $hpos ? 'on' : 'off' ) . "\n";

try {
	if ( isset( $args[0] ) && 'race' === $args[0] ) {
		$rounds = (int) ( $args[1] ?? 10 );
		$dir    = get_temp_dir() . 'dox-race-' . getmypid();
		$seen   = array( 'edit_saved' => 0, 'edit_refused' => 0, 'log' => 0, 'lookup_off' => 0, 'ledger_off' => 0 );
		for ( $r = 1; $r <= $rounds; $r++ ) {
			wp_mkdir_p( $dir );
			$id    = t_product( 100 );
			$procs = array();
			for ( $i = 0; $i < 13; $i++ ) {
				$job     = array( 'kind' => $i < 12 ? 'sale' : 'edit', 'id' => $id, 'dir' => $dir, 'delay' => $i < 12 ? wp_rand( 0, 30000 ) : wp_rand( 0, 120000 ) );
				$cmd     = array( PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'error_reporting=0', realpath( $_SERVER['argv'][0] ), '--path=' . ABSPATH, 'eval-file', __FILE__, 'child', base64_encode( wp_json_encode( $job ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				$proc    = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'file', $dir . '/err-' . $i, 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
				$procs[] = array( $proc, $pipes[1] );
			}
			$limit = time() + 120;
			while ( count( glob( $dir . '/ready-*' ) ) < 13 && time() < $limit ) {
				usleep( 20000 );
			}
			touch( $dir . '/go' );
			$ok    = 0;
			$edit  = null;
			$logs  = array();
			$bad   = array();
			foreach ( $procs as $i => list( $proc, $pipe ) ) {
				$text = stream_get_contents( $pipe );
				proc_close( $proc );
				$res = preg_match( '/^RESULT:(.*)$/m', $text, $m ) ? json_decode( $m[1], true ) : null;
				if ( ! $res ) {
					$bad[] = substr( $text . file_get_contents( $dir . '/err-' . $i ), 0, 300 );
					continue;
				}
				$logs = array_merge( $logs, $res['log'] );
				if ( 'edit' === $res['kind'] ) {
					$edit = $res;
				} elseif ( $res['ok'] ) {
					$ok++;
					$GLOBALS['t_orders'][] = $res['order'];
				} else {
					$bad[] = 'sale refused: ' . $res['error'];
				}
			}
			array_map( 'unlink', glob( $dir . '/*' ) );
			rmdir( $dir );
			$want = 100 - $ok + ( $edit && $edit['ok'] ? 20 : 0 );
			wp_cache_flush();
			$have = t_stock( $id );
			$sum  = array_sum( array_column( t_kardex( $id ), 'delta' ) ) - 100; // La primera fila es la creación (+100).
			$seen['edit_refused'] += $edit && ! $edit['ok'] ? 1 : 0;
			$seen['edit_saved']   += $edit && $edit['ok'] ? 1 : 0;
			$seen['log']          += count( $logs );
			// Aparte: WooCommerce anota la tabla de búsqueda y el "antes" del kardex con lo que leyó cada proceso, y con
			// ventas simultáneas pueden quedar corridos aunque las existencias estén bien. Se cuentan, no hacen fallar.
			$seen['lookup_off'] += t_lookup( $id ) !== $want ? 1 : 0;
			$seen['ledger_off'] += $sum !== $want - 100 ? 1 : 0;
			$assert(
				"round $r: 12 sales, edit " . ( $edit && $edit['ok'] ? 'saved' : ( $edit['error'] ?? 'missing' ) ) . ", stock $have",
				! $bad && 12 === $ok && $have === $want && ! $logs,
				"want $want, " . wp_json_encode( array( $bad, $logs ) )
			);
		}
		echo '  ' . wp_json_encode( $seen ) . "\n";
	} elseif ( isset( $args[0] ) && 'null' === $args[0] ) {
		t_null_cases( $assert );
	} else {
		// Otra conexión, que se queda con la fila de existencias.
		$parts  = explode( ':', DB_HOST );
		$holder = new mysqli( $parts[0], DB_USER, DB_PASSWORD, DB_NAME, (int) ( $parts[1] ?? 3306 ) );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );

		// La fila se pide por su clave primaria: así no se bloquea nada más (ni otras filas por un índice).
		$row  = function ( $id ) use ( $wpdb ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_stock'", $id ) );
		};
		$lock = function ( $mid ) use ( $holder, $wpdb ) {
			if ( ! $holder->query( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = $mid FOR UPDATE" ) ) {
				echo '  holder: ' . $holder->error . "\n";
			}
		};

		// Antes del intento número 1 de la consulta de $id se bloquea la fila; antes del número $free se suelta.
		$block = function ( $id, $free ) use ( $holder, $wpdb, $row, $lock ) {
			$n   = 0;
			$mid = $row( $id );
			$fn  = function ( $q ) use ( &$n, $id, $free, $holder, $wpdb, $mid, $lock ) {
				if ( preg_match( "/^UPDATE {$wpdb->postmeta} SET meta_value = .* WHERE post_id = $id AND meta_key='_stock'/", $q ) ) {
					$n++;
					if ( 1 === $n ) {
						$holder->begin_transaction();
						$lock( $mid );
					} elseif ( $n === $free ) {
						$holder->commit();
					}
				}
				return $q;
			};
			add_filter( 'query', $fn );
			return function () use ( &$n, $fn, $holder ) {
				remove_filter( 'query', $fn );
				$holder->commit();
				return $n;
			};
		};

		echo "Retry\n";
		$id            = t_product( 100 );
		$GLOBALS['t_log'] = array();
		$done          = $block( $id, 2 );
		$out           = t_sale( $id );
		$tries         = $done();
		$rows          = array_slice( t_kardex( $id ), 1 );
		$assert( 'sale with one blocked attempt: 99 in stock and in the lookup table', ! is_wp_error( $out ) && 99 === t_stock( $id ) && 99 === t_lookup( $id ), t_stock( $id ) . '/' . t_lookup( $id ) );
		$assert( 'two attempts, one ledger row of -1, nothing in the log', 2 === $tries && 1 === count( $rows ) && -1 === (int) $rows[0]['delta'] && ! $GLOBALS['t_log'], wp_json_encode( array( $tries, $rows, $GLOBALS['t_log'] ) ) );
		foreach ( array( 'increase' => 104, 'decrease' => 96, 'set' => 4 ) as $op => $want ) {
			$id    = t_product( 100 );
			$done  = $block( $id, 2 );
			$after = wc_update_product_stock( wc_get_product( $id ), 4, $op );
			$done();
			$assert( "$op: returns $want and stores $want", $want === (int) $after && $want === t_stock( $id ) && $want === t_lookup( $id ), $after . '/' . t_stock( $id ) );
		}

		// La base rechaza la consulta de $id con $errno las primeras $times veces, sin que otra conexión tenga que chocar.
		$reject = function ( $id, $errno, $times = 99 ) use ( $wpdb ) {
			$n  = 0;
			$fn = function ( $q ) use ( &$n, $id, $errno, $times, $wpdb ) {
				if ( preg_match( "/^UPDATE {$wpdb->postmeta} SET meta_value = .* WHERE post_id = $id AND meta_key='_stock'/", $q ) && ++$n <= $times ) {
					return "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = $errno, MESSAGE_TEXT = 'test'";
				}
				return $q;
			};
			add_filter( 'query', $fn );
			return function () use ( &$n, $fn ) {
				remove_filter( 'query', $fn );
				return $n;
			};
		};
		$id   = t_product( 100 );
		$done = $reject( $id, 1213, 2 );
		wc_update_product_stock( wc_get_product( $id ), 1, 'decrease' );
		$tries = $done();
		$assert( 'two deadlocks and the third attempt gets in', 3 === $tries && 99 === t_stock( $id ), $tries . '/' . t_stock( $id ) );

		echo "All attempts fail\n";
		foreach ( array( 1213 => 3, 1020 => 3, 1205 => 2 ) as $errno => $want ) {
			$id               = t_product( 100 );
			$GLOBALS['t_log'] = array();
			$done             = $reject( $id, $errno );
			wc_update_product_stock( wc_get_product( $id ), 1, 'decrease' );
			$tries = $done();
			$assert( "error $errno: $want attempts, and the log says so", $want === $tries && 100 === t_stock( $id ) && false !== strpos( (string) ( $GLOBALS['t_log'][0] ?? '' ), "after $want attempt" ), $tries . ' ' . wp_json_encode( $GLOBALS['t_log'] ) );
		}
		$id = t_product( 100 );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 21' );
		$done = $block( $id, 99 );
		$t0   = microtime( true );
		wc_update_product_stock( wc_get_product( $id ), 1, 'decrease' );
		$t0    = microtime( true ) - $t0;
		$tries = $done();
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
		$assert( 'a wait of more than 20 s is not repeated', 1 === $tries && $t0 < 40, $tries . ' in ' . round( $t0 ) . ' s' );
		$id               = t_product( 100 );
		$GLOBALS['t_log'] = array();
		$done             = $block( $id, 99 );
		$out              = t_sale( $id );
		$tries            = $done();
		$assert( 'row taken by somebody else: two attempts and no third one', 2 === $tries, (string) $tries );
		$assert( 'the sale goes through, stock stays at 100', ! is_wp_error( $out ) && 100 === t_stock( $id ), (string) t_stock( $id ) );
		$assert( 'no ledger row for a movement that did not happen', 1 === count( t_kardex( $id ) ), wp_json_encode( t_kardex( $id ) ) );
		$assert( 'one line in the WooCommerce log with product and order', 1 === count( array_unique( $GLOBALS['t_log'] ) ) && false !== strpos( $GLOBALS['t_log'][0], "#$id (order #" ) && false !== strpos( $GLOBALS['t_log'][0], '1205' ), wp_json_encode( $GLOBALS['t_log'] ) );

		echo "An order whose units could not be taken\n";
		$marks = function ( $oid ) {
			return implode( ',', array_map( fn( $i ) => (string) $i->get_meta( '_reduced_stock' ), array_values( wc_get_order( $oid )->get_items() ) ) );
		};
		$one   = t_product( 1 );
		$other = t_product( 10 );
		$done  = $reject( $one, 1213 );
		$out   = dox_pos_create_order( array( 'lines' => array( array( 'id' => $one, 'qty' => 1 ), array( 'id' => $other, 'qty' => 2 ) ), 'payment' => 'efectivo', 'ref' => wp_generate_uuid4() ), false );
		$done();
		$oid                   = (int) $out['order']['id'];
		$GLOBALS['t_orders'][] = $oid;
		$notes                 = implode( ' | ', array_column( array_map( fn( $n ) => (array) $n, wc_get_order_notes( array( 'order_id' => $oid ) ) ), 'content' ) );
		$assert( 'only the line that did move is marked as reduced', ',2' === $marks( $oid ) && 1 === t_stock( $one ) && 8 === t_stock( $other ), $marks( $oid ) . ' ' . t_stock( $one ) . '/' . t_stock( $other ) );
		$assert( 'one note in the order names the product', 1 === substr_count( $notes, get_post( $one )->post_title . ' was NOT' ) + substr_count( $notes, get_post( $one )->post_title . ' NO se' ), $notes );
		$assert( 'one unit left is not shown as out of stock', 'instock' === wc_get_product( $one )->get_stock_status() );
		$status = wc_get_order( $oid )->get_status();
		$go     = function ( $to ) use ( $oid ) {
			$o = wc_get_order( $oid );
			$o->update_status( $to );
		};
		$go( 'completed' === $status ? 'processing' : 'completed' );
		$assert( 'another status that reduces does not take the units again', 1 === t_stock( $one ) && 8 === t_stock( $other ), t_stock( $one ) . '/' . t_stock( $other ) );
		$go( 'cancelled' );
		$assert( 'cancelling gives back only what was taken', 1 === t_stock( $one ) && 10 === t_stock( $other ) && '' === t_deltas( $one, 1 ), t_stock( $one ) . '/' . t_stock( $other ) . ' ledger ' . t_deltas( $one, 1 ) );
		$go( 'processing' );
		$assert( 'back to processing: each line is taken once', 0 === t_stock( $one ) && 8 === t_stock( $other ) && '1,2' === $marks( $oid ), t_stock( $one ) . '/' . t_stock( $other ) . ' ' . $marks( $oid ) );
		$go( 'completed' );
		$assert( 'and not twice when it is completed', 0 === t_stock( $one ) && 8 === t_stock( $other ), t_stock( $one ) . '/' . t_stock( $other ) );
		$go( 'cancelled' );
		$assert( 'cancelled again: everything is back', 1 === t_stock( $one ) && 10 === t_stock( $other ) && '-1,1' === t_deltas( $one, 1 ), t_stock( $one ) . '/' . t_stock( $other ) . ' ledger ' . t_deltas( $one, 1 ) );
		list( $pid, $vids ) = t_variable( 3, 'parent' );
		$done               = $reject( $pid, 1213 );
		$out                = t_sale( $vids[0] );
		$done();
		$oid = (int) $out['order']['id'];
		$go2 = wc_get_order( $oid );
		$assert( 'the parent carries the total: the line is not marked either', '' === $marks( $oid ) && 3 === t_stock( $pid ), $marks( $oid ) . ' ' . t_stock( $pid ) );
		$go2->update_status( 'cancelled' );
		$assert( 'and cancelling leaves the total as it was', 3 === t_stock( $pid ), (string) t_stock( $pid ) );

		list( $pid, $vids ) = t_variable( 10, 'pool' );
		foreach ( $vids as $vid ) { // Las prendas de cada talla real: 5 y 5.
			update_post_meta( $vid, DOX_POS_REAL_SIZE_META, 'yes' );
			update_post_meta( $vid, DOX_POS_REAL_QTY_META, 5 );
		}
		dox_pos_pool_forget();
		dox_pos_real_forget();
		$pieces = fn() => implode( '/', array_map( fn( $i ) => get_post_meta( $i, DOX_POS_REAL_QTY_META, true ), $vids ) );
		$done   = $reject( $vids[0], 1213 );
		t_sale( $vids[0] );
		$done();
		$assert( 'actual sizes: no piece leaves if the units did not', '5/5' === $pieces() && 10 === t_stock( $vids[0] ), $pieces() . ' ' . t_stock( $vids[0] ) );
		t_sale( $vids[0] );
		$assert( 'and a normal sale takes one piece', '4/5' === $pieces() && 9 === t_stock( $vids[0] ) && 9 === t_stock( $vids[1] ), $pieces() . ' ' . t_stock( $vids[0] ) );

		list( $pid, $vids ) = t_variable( 10, 'pool' );
		$done               = $block( $vids[0], 99 );
		wc_update_product_stock( wc_get_product( $vids[0] ), 1, 'decrease' );
		$done();
		$assert( 'shared pool: if one size could not move, the others stay', 10 === t_stock( $vids[0] ) && 10 === t_stock( $vids[1] ), t_stock( $vids[0] ) . '/' . t_stock( $vids[1] ) );

		// Lo perdido no se arrastra al cambio siguiente de la misma petición, aunque se guarde con el número escrito.
		list( $pid, $vids ) = t_variable( 10, 'pool' );
		dox_pos_pool_forget();
		$done               = $reject( $vids[0], 1213 );
		wc_update_product_stock( wc_get_product( $vids[0] ), 1, 'decrease' );
		$done();
		$v = wc_get_product( $vids[0] );
		$v->set_stock_quantity( 4 );
		$v->save();
		$assert( 'a later save in the same request counts: both sizes at 4, -6 in the ledger', 4 === t_stock( $vids[0] ) && 4 === t_stock( $vids[1] ) && '-6' === t_deltas( $vids[0] ), t_stock( $vids[0] ) . '/' . t_stock( $vids[1] ) . ' ledger ' . t_deltas( $vids[0] ) );

		echo "Inside a transaction\n";
		$assert( 'detects no transaction', ! dox_pos_db_in_transaction() );
		$id = t_product( 100 );
		wc_transaction_query( 'start' );
		$inside = dox_pos_db_in_transaction();
		$done   = $block( $id, 2 );
		wc_update_product_stock( wc_get_product( $id ), 1, 'decrease' );
		$tries = $done();
		wc_transaction_query( 'rollback' );
		$assert( 'detects the open one and does not retry', $inside && 1 === $tries, (string) $tries );

		// La entrada de mercancía va en una transacción: con la fila ocupada (1205) y con un interbloqueo (1213).
		foreach ( array( 1205, 1213 ) as $errno ) {
			$a = t_product( 100 );
			$b = t_product( 0 ); // Sin unidades: no puede quedar disponible.
			wp_cache_flush();
			$before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . dox_pos_entries_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$mid_a = $row( $a );
			$mid_b = $row( $b );
			if ( 1205 === $errno ) {
				$holder->begin_transaction();
				$lock( $mid_b );
			} else {
				// La otra conexión tiene la fila de B y pide la de A, que la entrada ya movió. Se le da peso escribiendo
				// muchas filas, para que la base elija como víctima a la entrada.
				$holder->begin_transaction();
				for ( $i = 0; $i < 300; $i++ ) {
					$holder->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('dox_lock_weight_$i', '1', 'no')" );
				}
				$lock( $mid_b );
				$asked = false;
				$cross = function ( $q ) use ( &$asked, $holder, $wpdb, $mid_a, $b ) {
					if ( ! $asked && preg_match( "/^UPDATE {$wpdb->postmeta} SET meta_value = .* WHERE post_id = $b AND meta_key='_stock'/", $q ) ) {
						$asked = true;
						$holder->query( "UPDATE {$wpdb->postmeta} SET meta_value = meta_value WHERE meta_id = $mid_a", MYSQLI_ASYNC );
						usleep( 300000 );
					}
					return $q;
				};
				add_filter( 'query', $cross );
			}
			$GLOBALS['t_log'] = array();
			$out              = dox_pos_create_entry( array( 'lines' => array( array( 'id' => $a, 'qty' => 5 ), array( 'id' => $b, 'qty' => 5 ) ) ) );
			if ( 1205 === $errno ) {
				$holder->rollback();
			} else {
				remove_filter( 'query', $cross );
				$holder->reap_async_query();
				$holder->rollback();
			}
			$seen_b = wc_get_product( $b );
			$seen_a = wc_get_product( $a );
			$assert( "stock entry with error $errno: each product shows its real units and status", ! $seen_b->is_in_stock() && 0 === (int) $seen_b->get_stock_quantity() && $seen_a->is_in_stock() && 100 === (int) $seen_a->get_stock_quantity(), $seen_a->get_stock_quantity() . ' ' . $seen_a->get_stock_status() . ' / ' . $seen_b->get_stock_quantity() . ' ' . $seen_b->get_stock_status() );
			wp_cache_flush();
			$status = $wpdb->get_var( $wpdb->prepare( "SELECT CONCAT( m.meta_value, ' ', l.stock_status ) FROM {$wpdb->postmeta} m JOIN {$wpdb->prefix}wc_product_meta_lookup l ON l.product_id = m.post_id WHERE m.post_id = %d AND m.meta_key = '_stock_status'", $b ) );
			$assert( "stock entry with error $errno: and so does the database", 'outofstock outofstock' === $status, (string) $status );
			$after = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . dox_pos_entries_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$assert( "stock entry with error $errno: it says nothing was saved", is_wp_error( $out ) && 'dox_pos_no_guardada' === $out->get_error_code() && false !== strpos( (string) ( $GLOBALS['t_log'][0] ?? '' ), "error $errno" ), wp_json_encode( array( is_wp_error( $out ) ? $out->get_error_code() : 'saved', $GLOBALS['t_log'] ) ) );
			$assert( "stock entry with error $errno: and nothing was", 100 === t_stock( $a ) && 0 === t_stock( $b ) && $before === $after && 1 === count( t_kardex( $a ) ) && 0 === count( t_kardex( $b ) ), t_stock( $a ) . '/' . t_stock( $b ) . " entries $before/$after" );
		}

		// La entrada que se deshace no deja números viejos en la caché de las hermanas ni del que lleva el total.
		foreach ( array( 'pool', 'parent' ) as $mode ) {
			list( $pid, $vids ) = t_variable( 10, $mode );
			$b                  = t_product( 0 );
			$done               = $reject( $b, 1205 );
			$out                = dox_pos_create_entry( array( 'lines' => array( array( 'id' => $vids[0], 'qty' => 5 ), array( 'id' => $b, 'qty' => 5 ) ) ) );
			$done();
			$see = array_map( fn( $i ) => (int) wc_get_product( $i )->get_stock_quantity(), 'pool' === $mode ? $vids : array_merge( $vids, array( $pid ) ) );
			$assert( "undone entry ($mode): 10 for everyone, without emptying the cache", is_wp_error( $out ) && array( 10 ) === array_values( array_unique( $see ) ), wp_json_encode( $see ) );
		}
		// Y la talla perdida de una bolsa, o de un total en el padre, vuelve a su estado con las demás.
		foreach ( array( 'pool', 'parent' ) as $mode ) {
			list( $pid, $vids ) = t_variable( 0, $mode );
			$a                  = t_product( 100 );
			$holder_id          = 'pool' === $mode ? $vids[1] : $pid; // En la bolsa se pierde la hermana.
			$fn                 = function ( $q ) use ( $wpdb, $holder_id ) { // Como un interbloqueo: la transacción entera se deshace y da el error.
				if ( preg_match( "/^UPDATE {$wpdb->postmeta} SET meta_value = .* WHERE post_id = $holder_id AND meta_key='_stock'/", $q ) ) {
					mysqli_query( $wpdb->dbh, 'ROLLBACK' ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
					return "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'test'";
				}
				return $q;
			};
			add_filter( 'query', $fn );
			$out = dox_pos_create_entry( array( 'lines' => array( array( 'id' => $a, 'qty' => 5 ), array( 'id' => $vids[0], 'qty' => 5 ) ) ) );
			remove_filter( 'query', $fn );
			WC_Product_Variable::sync( $pid ); // Lo que WooCommerce deja para el final de la petición.
			wp_cache_flush();
			$see = array_map( fn( $i ) => get_post_meta( $i, '_stock_status', true ), array_merge( $vids, array( $pid ) ) );
			$assert( "deadlock in the entry ($mode): sizes and product out of stock with 0", is_wp_error( $out ) && array( 'outofstock' ) === array_values( array_unique( $see ) ) && 100 === t_stock( $a ), wp_json_encode( $see ) );
		}

		// La base deshace la transacción por otra tabla (error 1020): ninguna consulta de existencias falla, y sin más
		// lo que ya se había sumado se perdería y el resto quedaría suelto.
		$log_table = dox_pos_stock_log_table();
		$moments   = array(
			'after the first line' => "/^\s*INSERT INTO `?{$log_table}`?/",
			'before the second'    => null, // Se llena abajo: la escritura de sus unidades.
			'saving the entry'     => '/^\s*INSERT INTO `?' . dox_pos_entries_table() . '`?/',
		);
		foreach ( $moments as $when => $regex ) {
			foreach ( array( 1, 99 ) as $times ) {
				$a      = t_product( 100 );
				$b      = t_product( 0 );
				$regex  = 'before the second' === $when ? "/^UPDATE {$wpdb->postmeta} SET meta_value = .* WHERE post_id = $b AND meta_key='_stock'/" : $regex;
				$before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . dox_pos_entries_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$n      = 0;
				$fn     = function ( $q ) use ( $wpdb, $regex, $times, &$n ) {
					if ( $n < $times && preg_match( $regex, $q ) ) {
						$n++;
						mysqli_query( $wpdb->dbh, 'ROLLBACK' ); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
					}
					return $q;
				};
				add_filter( 'query', $fn );
				$suppress = $wpdb->suppress_errors( true );
				$out      = dox_pos_create_entry( array( 'lines' => array( array( 'id' => $a, 'qty' => 5 ), array( 'id' => $b, 'qty' => 5 ) ) ) );
				$wpdb->suppress_errors( $suppress );
				remove_filter( 'query', $fn );
				$seen  = array( (int) wc_get_product( $a )->get_stock_quantity(), (int) wc_get_product( $b )->get_stock_quantity() );
				$after = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . dox_pos_entries_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				$have  = array( t_stock( $a ), t_stock( $b ), count( t_kardex( $a ) ), count( t_kardex( $b ) ), $after - $before, get_post_meta( $b, '_stock_status', true ) );
				if ( 1 === $times ) {
					if ( ! is_wp_error( $out ) ) {
						$GLOBALS['t_entries'][] = (int) $out['id'];
					}
					$assert( "transaction undone once, $when: it tries again and everything is in, once", ! is_wp_error( $out ) && 1 === $n && array( 105, 5, 2, 1, 1, 'instock' ) === $have && array( 105, 5 ) === $seen, wp_json_encode( array( $out, $n, $have, $seen ) ) );
				} else {
					$assert( "transaction undone every time, $when: it says so and nothing is in", is_wp_error( $out ) && 'dox_pos_no_guardada' === $out->get_error_code() && 3 === $n && array( 100, 0, 1, 0, 0, 'outofstock' ) === $have && array( 100, 0 ) === $seen, wp_json_encode( array( $out, $n, $have, $seen ) ) );
				}
			}
		}

		t_null_cases( $assert );

		echo "Editing moves the difference\n";
		// Una venta entra entre la comprobación de la edición y su escritura: otra conexión resta 1.
		$sneak = function ( $id ) use ( $holder, $wpdb ) {
			$fn = function () use ( $holder, $wpdb, $id ) {
				static $hit = false;
				if ( ! $hit ) {
					$hit = true;
					$holder->query( "UPDATE {$wpdb->postmeta} SET meta_value = meta_value - 1 WHERE post_id = $id AND meta_key = '_stock'" );
				}
			};
			add_action( 'woocommerce_before_product_object_save', $fn );
			return function () use ( $fn ) {
				remove_action( 'woocommerce_before_product_object_save', $fn );
			};
		};
		foreach ( array( 120, 80, 100 ) as $n ) {
			$id   = t_product( 100 );
			$done = $sneak( $id );
			$out  = t_edit( $id, array( '' => array( '0' => $n ) ), array( '' => array( '0' => 100 ) ) );
			$done();
			wp_cache_flush();
			$want = $n - 1;
			$sum  = array_sum( array_column( array_slice( t_kardex( $id ), 1 ), 'delta' ) );
			// Sin cambio de la edición nadie reescribe la tabla de búsqueda (la venta de mentira es SQL a secas).
			$assert( "simple product 100 to $n with a sale in between: $want", ! is_wp_error( $out ) && $want === t_stock( $id ) && ( 100 === $n || $want === t_lookup( $id ) ) && $sum === $n - 100, t_stock( $id ) . " ledger $sum " . ( is_wp_error( $out ) ? $out->get_error_message() : '' ) );
		}
		$id = t_product( 3 );
		t_edit( $id, array( '' => array( '0' => 0 ) ), array( '' => array( '0' => 3 ) ) );
		$assert( 'down to zero leaves it out of stock', 0 === t_stock( $id ) && 'outofstock' === wc_get_product( $id )->get_stock_status(), (string) t_stock( $id ) );
		t_edit( $id, array( '' => array( '0' => 2 ) ), array( '' => array( '0' => 0 ) ) );
		$assert( 'and back in stock', 2 === t_stock( $id ) && 'instock' === wc_get_product( $id )->get_stock_status() );
		$id = t_product( 0, false );
		t_edit( $id, array( '' => array( '0' => 7 ) ), array( '' => array( '0' => 0 ) ) );
		$assert( 'a product without stock control stays without it', ! wc_get_product( $id )->managing_stock() && 0 === t_stock( $id ) );
		$id  = t_product( 100 );
		$out = t_edit( $id, array( '' => array( '0' => 120 ) ), array( '' => array( '0' => 99 ) ) );
		$assert( 'an outdated form is still refused', is_wp_error( $out ) && 'dox_pos_stock_cambio' === $out->get_error_code() && 100 === t_stock( $id ) );
		$id   = t_product( 100 );
		$done = $block( $id, 99 );
		$out  = t_edit( $id, array( '' => array( '0' => 120 ) ), array( '' => array( '0' => 100 ) ) );
		$done();
		$assert( 'if the difference cannot be written, the edit says so', is_wp_error( $out ) && 'dox_pos_ocupado' === $out->get_error_code() && 100 === t_stock( $id ) );

		list( $pid, $vids, $terms ) = t_variable( 100, 'own' );
		$model = dox_pos_product_model( wc_get_product( $pid ) );
		$col   = (string) ( $model['variations'][0]['color'] ?? '' );
		$fn = function () use ( $holder, $wpdb, $vids ) {
			static $hit = false;
			if ( ! $hit ) {
				$hit = true;
				$holder->query( "UPDATE {$wpdb->postmeta} SET meta_value = meta_value - 1 WHERE post_id = {$vids[0]} AND meta_key = '_stock'" );
			}
		};
		add_action( 'woocommerce_before_product_object_save', $fn ); // El guardado del padre, ya pasada la comprobación.
		$out = t_edit( $pid, array( $col => array( $terms[0] => 120, $terms[1] => 100 ) ), array( $col => array( $terms[0] => 100, $terms[1] => 100 ) ) );
		remove_action( 'woocommerce_before_product_object_save', $fn );
		wp_cache_flush();
		$assert( 'variation with its own stock, sale in between: 119, the other stays at 100', ! is_wp_error( $out ) && 119 === t_stock( $vids[0] ) && 100 === t_stock( $vids[1] ), t_stock( $vids[0] ) . '/' . t_stock( $vids[1] ) . ( is_wp_error( $out ) ? ' ' . $out->get_error_message() : '' ) );
		$assert( 'the parent still has no stock control', ! wc_get_product( $pid )->managing_stock() );

		list( $pid, $vids, $terms ) = t_variable( 10, 'parent' );
		$out = t_edit( $pid, array( $col => array( $terms[0] => 50 ) ), array( $col => array( $terms[0] => 10 ) ) );
		$assert( 'stock in the parent is left as it was', ! is_wp_error( $out ) && 10 === t_stock( $pid ) && 'parent' === wc_get_product( $vids[0] )->get_manage_stock(), (string) t_stock( $pid ) );

		echo "Other plugins\n";
		$assert( 'a query that is not an UPDATE is left alone', 'SELECT 1' === dox_pos_stock_query( 'SELECT 1', 1 ) && '' === dox_pos_stock_query( '', 1 ) );
		$holder->close();
	}
} finally {
	foreach ( $GLOBALS['t_entries'] ?? array() as $eid ) {
		$wpdb->delete( dox_pos_entries_table(), array( 'id' => $eid ) );
	}
	foreach ( array_unique( $GLOBALS['t_orders'] ) as $oid ) {
		$o = wc_get_order( $oid );
		if ( $o ) {
			$o->delete( true );
		}
	}
	// Al editar desde la caja, con el Pro y Polylang se crea la ficha en el otro idioma: también se borra, con sus tallas.
	foreach ( $GLOBALS['t_made'] as $mid ) {
		foreach ( 'product' === get_post_type( $mid ) ? dox_pos_lang_translation_ids( $mid ) : array() as $tid ) {
			$GLOBALS['t_made'] = array_merge( $GLOBALS['t_made'], get_children( array( 'post_parent' => $tid, 'post_type' => 'product_variation', 'fields' => 'ids' ) ), array( $tid ) );
		}
	}
	foreach ( array_unique( $GLOBALS['t_made'] ) as $mid ) {
		$wpdb->delete( dox_pos_stock_log_table(), array( 'product_id' => $mid ) );
		wp_delete_post( $mid, true );
		$wpdb->delete( $wpdb->prefix . 'wc_product_meta_lookup', array( 'product_id' => $mid ) );
	}
	// El atributo de prueba de los productos variables, con sus dos valores.
	$aid = wc_attribute_taxonomy_id_by_name( 'pa_locktalla' );
	if ( $aid ) {
		foreach ( get_terms( array( 'taxonomy' => 'pa_locktalla', 'hide_empty' => false, 'fields' => 'ids' ) ) as $tid ) {
			wp_delete_term( $tid, 'pa_locktalla' );
		}
		wc_delete_attribute( $aid );
	}
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'dox\\_lock\\_weight\\_%'" );
}
echo $fails ? "FAILED: $fails\n" : "ALL OK\n";
