<?php
/**
 * Prueba de includes/restore.php: restaurar un pedido cancelado (estado, existencias, tallas reales, saldo a favor,
 * abonos, cierre de caja, informes, correos), las cancelaciones a la vez desde la caja y desde WooCommerce, y la unidad
 * que no pudo volver al inventario. Las carreras y los interbloqueos van en procesos aparte. Fuera del zip.
 *
 *     wp eval-file tools/test-restaurar-pedido.php
 *
 * SOLO en una tienda local de pruebas: crea productos, pedidos y usuarios y cambia ajustes; al terminar lo deja como
 * estaba. Correrla con los pedidos en su tabla (HPOS) y sin ella.
 *
 * @package DoxPos
 */

if ( ! defined( 'WP_CLI' ) || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	exit( "Solo en una tienda local.\n" );
}

global $wpdb;
wp_set_current_user( 1 );
dox_pos_force_locale( 'en_US' ); // Compara textos en inglés, también en una tienda en español.
$GLOBALS['r_mails'] = array();
add_filter(
	'pre_wp_mail',
	function ( $r, $a ) {
		$GLOBALS['r_mails'][] = $a['subject'];
		return true;
	},
	10,
	2
);

/** Lanza este mismo archivo en otro proceso. */
function r_start( $job ) {
	$err  = tempnam( get_temp_dir(), 'dox-r-' );
	$cmd  = array( PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'error_reporting=0', realpath( $_SERVER['argv'][0] ), '--path=' . ABSPATH, 'eval-file', __FILE__, 'child', base64_encode( wp_json_encode( $job ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	$proc = proc_open( $cmd, array( 1 => array( 'pipe', 'w' ), 2 => array( 'file', $err, 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
	return array( $proc, $pipes[1], $err );
}

/** Espera a que termine y devuelve lo que dijo. */
function r_end( $started ) {
	list( $proc, $pipe, $err ) = $started;
	$text = stream_get_contents( $pipe );
	proc_close( $proc );
	$res = preg_match( '/^RESULT:(.*)$/m', $text, $m ) ? json_decode( $m[1], true ) : array( 'ok' => false, 'error' => 'crash: ' . substr( $text . file_get_contents( $err ), 0, 400 ) );
	unlink( $err );
	if ( ! empty( $res['order'] ) ) {
		$GLOBALS['r_orders'][] = $res['order'];
	}
	return $res;
}

/** Varios a la vez: cada uno avisa que está listo y arrancan juntos. */
function r_race( $jobs ) {
	$go    = get_temp_dir() . 'dox-r-go-' . getmypid() . '-' . wp_rand();
	$procs = array_map( fn( $j ) => r_start( $j + array( 'go' => $go ) ), $jobs );
	for ( $i = 0; $i < 3000 && count( glob( $go . '-ready-*' ) ) < count( $jobs ); $i++ ) {
		usleep( 10000 );
	}
	touch( $go );
	$res = array_map( 'r_end', $procs );
	array_map( 'unlink', array_merge( array( $go ), glob( $go . '-ready-*' ) ) );
	return $res;
}

if ( isset( $args[0] ) && 'child' === $args[0] ) {
	$job = json_decode( base64_decode( $args[1] ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	$n   = 0;
	add_filter(
		'query',
		function ( $q ) use ( &$n, $job ) {
			global $wpdb;
			if ( empty( $job['watch'] ) || ! preg_match( "/^UPDATE {$wpdb->postmeta} SET meta_value = .* WHERE post_id = {$job['watch']} AND meta_key='_stock'/", $q ) ) {
				return $q;
			}
			return ++$n <= ( $job['reject'] ?? 0 ) ? "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'test'" : $q;
		}
	);
	if ( ! empty( $job['nolock'] ) ) { // Como era antes: sin el candado en los cambios que hace WooCommerce.
		remove_action( 'woocommerce_order_status_cancelled', 'dox_pos_order_hook_lock', 1 );
		remove_action( 'woocommerce_order_status_cancelled', 'dox_pos_order_hook_unlock', 25 );
	}
	if ( ! empty( $job['slow'] ) ) { // Entre que WooCommerce mira si ya devolvió y devuelve, para que las dos coincidan siempre.
		$slow = function ( $v ) {
			usleep( 700000 );
			return $v;
		};
		add_filter( 'woocommerce_can_restore_order_stock', $slow );
		add_filter( 'woocommerce_can_reduce_order_stock', $slow );
	}
	$order = 'sale' === $job['do'] ? null : wc_get_order( $job['id'] ); // WooCommerce ya lo tenía abierto antes de que otro lo cambiara.
	if ( $order ) {
		$order->get_items();
	}
	if ( ! empty( $job['go'] ) ) {
		touch( $job['go'] . '-ready-' . getmypid() );
		for ( $i = 0; $i < 3000 && ! file_exists( $job['go'] ); $i++ ) {
			usleep( 5000 );
			clearstatcache();
		}
	}
	usleep( (int) ( $job['wait'] ?? 0 ) );
	if ( 'sale' === $job['do'] ) {
		$out = dox_pos_create_order( array( 'ref' => wp_generate_uuid4(), 'lines' => array( array( 'id' => $job['id'], 'qty' => 1 ) ), 'payment' => 'efectivo' ), false );
	} elseif ( 'status' === $job['do'] ) {
		$out = $order->update_status( $job['to'], 'WooCommerce. ' );
	} else {
		$out = dox_pos_order_action( $job['id'], $job['do'] );
	}
	echo 'RESULT:' . wp_json_encode(
		array(
			'ok'      => ! is_wp_error( $out ),
			'error'   => is_wp_error( $out ) ? $out->get_error_code() . ': ' . $out->get_error_message() : '',
			'warning' => is_array( $out ) ? ( $out['warning'] ?? '' ) : '',
			'order'   => 'sale' === $job['do'] && ! is_wp_error( $out ) ? (int) $out['order']['id'] : 0,
			'tries'   => $n,
		)
	) . "\n";
	return;
}

$fails  = 0;
$assert = function ( $name, $cond, $detail = '' ) use ( &$fails ) {
	$fails += $cond ? 0 : 1;
	echo ( $cond ? '  [OK]   ' : '  [FAIL] ' ) . $name . ( $cond || '' === $detail ? '' : ' -> ' . ( is_string( $detail ) ? $detail : wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) ) ) . "\n";
};

$GLOBALS['r_orders'] = array();
$made                = array();
$users               = array();
$opts                = array();
foreach ( array( 'dox_pos_products', 'dox_pos_counter', 'dox_pos_hold_never', 'dox_pos_recent_backdated', DOX_POS_STOCK_FIX_OPTION ) as $o ) {
	$opts[ $o ] = get_option( $o );
}
$credit_from = (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . dox_pos_credit_table() );
$shift_from  = (int) $wpdb->get_var( "SELECT MAX(id) FROM {$wpdb->prefix}dox_pos_shifts" );
$new_tax     = ! wc_attribute_taxonomy_id_by_name( 'talla' );
$new_terms   = array();
echo 'WooCommerce ' . WC()->version . ', HPOS ' . ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'on' : 'off' ) . "\n";

try {
	if ( $new_tax ) {
		wc_create_attribute( array( 'name' => 'Talla', 'slug' => 'talla' ) );
	}
	if ( ! taxonomy_exists( 'pa_talla' ) ) {
		register_taxonomy( 'pa_talla', array( 'product', 'product_variation' ) );
	}
	$terms = array();
	foreach ( array( '6-12 meses', '12-18 meses', '18-24 meses' ) as $s ) {
		$t = get_term_by( 'name', $s, 'pa_talla' );
		if ( ! $t ) {
			$t           = get_term( wp_insert_term( $s, 'pa_talla' )['term_id'], 'pa_talla' );
			$new_terms[] = $t->term_id;
		}
		$terms[] = $t;
	}
	$simple = function ( $units ) use ( &$made ) {
		$p = new WC_Product_Simple();
		$p->set_name( 'Restaurar ' . wp_generate_password( 5, false ) );
		$p->set_regular_price( '100' );
		$p->set_status( 'publish' );
		$p->set_manage_stock( true );
		$p->set_stock_quantity( $units );
		$made[] = $p->save();
		return end( $made );
	};
	// own: cada talla las suyas. parent: del total del producto. pool: bolsa. Con $reals, tallas reales con esas prendas.
	$variable = function ( $mode, $units, $reals = array() ) use ( $terms, &$made ) {
		$a = new WC_Product_Attribute();
		$a->set_id( wc_attribute_taxonomy_id_by_name( 'pa_talla' ) );
		$a->set_name( 'pa_talla' );
		$a->set_options( wp_list_pluck( $terms, 'term_id' ) );
		$a->set_variation( true );
		$p = new WC_Product_Variable();
		$p->set_name( 'Restaurar tallas ' . wp_generate_password( 5, false ) );
		$p->set_status( 'publish' );
		$p->set_attributes( array( $a ) );
		if ( 'parent' === $mode ) {
			$p->set_manage_stock( true );
			$p->set_stock_quantity( $units );
		}
		$pid    = $p->save();
		$made[] = $pid;
		$ids    = array();
		foreach ( $terms as $i => $t ) {
			$v = new WC_Product_Variation();
			$v->set_parent_id( $pid );
			$v->set_attributes( array( 'pa_talla' => $t->slug ) );
			$v->set_regular_price( '50' );
			$v->set_status( 'publish' );
			if ( 'parent' !== $mode ) {
				$v->set_manage_stock( true );
				$v->set_stock_quantity( $units );
			}
			if ( 'pool' === $mode ) {
				$v->update_meta_data( DOX_POS_POOL_META, 'g' );
			}
			if ( isset( $reals[ $i ] ) ) {
				$v->update_meta_data( DOX_POS_REAL_SIZE_META, 'yes' );
				$v->update_meta_data( DOX_POS_REAL_QTY_META, $reals[ $i ] );
			}
			$ids[] = $v->save();
		}
		WC_Product_Variable::sync( $pid );
		dox_pos_stock_flush();
		return array( $pid, $ids );
	};
	$forget = function () {
		wp_cache_flush();
		dox_pos_pool_forget();
		dox_pos_real_forget();
	};
	$stock  = function ( $id ) use ( $forget ) {
		$forget();
		return (int) wc_get_product( $id )->get_stock_quantity();
	};
	$pieces = function ( $ids ) use ( $forget ) {
		$forget();
		return implode( ',', array_map( fn( $i ) => (string) get_post_meta( $i, DOX_POS_REAL_QTY_META, true ), $ids ) );
	};
	$order  = function ( $id ) use ( $forget ) {
		$forget();
		return wc_get_order( $id );
	};
	$sell   = function ( $lines, $extra = array(), $hold = false ) use ( $forget ) {
		$forget();
		$r = dox_pos_create_order( array_merge( array( 'ref' => wp_generate_uuid4(), 'lines' => array_map( fn( $l ) => array( 'id' => $l[0], 'qty' => $l[1], 'real' => $l[2] ?? 0 ), $lines ), 'payment' => 'efectivo' ), $hold ? array( 'customer' => array( 'phone' => '3000000000' ) ) : array(), $extra ), $hold ); // Un apartado exige teléfono.
		if ( is_wp_error( $r ) ) {
			throw new Exception( 'sale: ' . $r->get_error_message() );
		}
		$GLOBALS['r_orders'][] = (int) $r['order']['id'];
		return (int) $r['order']['id'];
	};
	$act    = function ( $id, $action, $extra = array() ) use ( $forget ) {
		$forget();
		$r = dox_pos_order_action( $id, $action, $extra );
		return is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : 'ok' . ( empty( $r['warning'] ) ? '' : ' ' . $r['warning'] );
	};
	$info   = function ( $id ) use ( $order ) {
		return dox_pos_restore_info( $order( $id ) );
	};
	$taken  = fn( $id ) => implode( ',', array_map( fn( $i ) => (string) $i->get_meta( '_reduced_stock' ), array_values( $order( $id )->get_items() ) ) );
	$phone  = fn() => '300' . wp_rand( 1000000, 9999999 );
	$web    = function ( $pid, $status, $qty = 1 ) {
		$o = wc_create_order( array( 'created_via' => 'checkout' ) );
		$o->add_product( wc_get_product( $pid ), $qty );
		$o->set_payment_method( 'bacs' );
		$o->calculate_totals();
		$o->save();
		if ( 'pending' !== $status ) {
			$o->update_status( $status );
		}
		$GLOBALS['r_orders'][] = $o->get_id();
		return $o->get_id();
	};
	// Lo que verían un píxel, la impresora o el aviso de venta nueva.
	$heard = array();
	foreach ( array( 'processing', 'on-hold', 'completed', 'enviado', 'pending' ) as $s ) {
		add_action( 'woocommerce_order_status_' . $s, function () use ( &$heard, $s ) { $heard[] = $s; } );
	}
	foreach ( array( 'woocommerce_order_status_changed', 'woocommerce_payment_complete', 'woocommerce_new_order' ) as $h ) {
		add_action( $h, function () use ( &$heard, $h ) { $heard[] = $h; } );
	}
	$quiet = function () use ( &$heard ) {
		$heard              = array();
		$GLOBALS['r_mails'] = array();
	};

	echo "1 and 2: it goes back to the status it had\n";
	foreach ( array( 'processing' => 1, 'enviado' => 1, 'completed' => 1, 'on-hold' => 1 ) as $st => $n ) {
		$p = $simple( 3 );
		$o = $sell( array( array( $p, 2 ) ), 'on-hold' === $st ? array( 'hold_hours' => 48 ) : array(), 'on-hold' === $st );
		if ( in_array( $st, array( 'enviado', 'completed' ), true ) ) {
			$act( $o, 'enviado' === $st ? 'shipped' : 'delivered', array( 'carrier' => 'X', 'tracking' => '1' ) );
		}
		$b     = $order( $o );
		$dates = array( (string) $b->get_date_paid(), (string) $b->get_date_completed(), (int) $b->get_meta( '_dox_pos_hold_until' ) );
		$sales = (int) wc_get_product( $p )->get_total_sales();
		$c     = $act( $o, 'cancel' );
		$mid   = $stock( $p );
		$i     = $info( $o );
		$quiet();
		$r = $act( $o, 'restore' );
		$a = $order( $o );
		$assert( "$st: restored to it, units out once, same dates", 'ok' === $c && 3 === $mid && 'ok' === $r && $a->has_status( $st ) && 1 === $stock( $p ) && '2' === $taken( $o ) && array( (string) $a->get_date_paid(), (string) $a->get_date_completed(), (int) $a->get_meta( '_dox_pos_hold_until' ) ) === $dates, array( $c, $mid, $r, $a->get_status(), $stock( $p ), $taken( $o ) ) );
		$assert( "$st: the question names that status", $i['ok'] && str_contains( $i['text'], dox_pos_order_status_look( $st, true )[1] ), $i );
		$assert( "$st: no emails and nothing that sounds like a new sale", ! $heard && ! $GLOBALS['r_mails'], array( $heard, $GLOBALS['r_mails'] ) );
		$assert( "$st: units sold counted once", $sales === (int) wc_get_product( $p )->get_total_sales(), wc_get_product( $p )->get_total_sales() );
		$assert( "$st: a second restore does nothing", str_starts_with( $act( $o, 'restore' ), 'dox_pos_estado' ) && 1 === $stock( $p ) );
		$assert( "$st: and it can be cancelled and restored again", 'ok' === $act( $o, 'cancel' ) && 3 === $stock( $p ) && 'ok' === $act( $o, 'restore' ) && 1 === $stock( $p ) && $order( $o )->has_status( $st ) );
	}
	$p = $simple( 3 );
	foreach ( array( 'pending' => 3, 'on-hold' => 2, 'processing' => 2, 'failed' => 3 ) as $st => $left ) {
		$o = $web( $p, $st );
		$act( $o, 'cancel' );
		$quiet();
		$r = $act( $o, 'restore' );
		$assert( "website order, $st: goes back, and takes units only if it had", 'ok' === $r && $order( $o )->has_status( $st ) && $left === $stock( $p ) && ! $heard && ! $GLOBALS['r_mails'], array( $r, $order( $o )->get_status(), $stock( $p ), $heard, $GLOBALS['r_mails'] ) );
		$order( $o )->update_status( 'cancelled' );
	}
	$assert( 'and everything is back after cancelling those in WooCommerce', 3 === $stock( $p ), $stock( $p ) );

	echo "2: orders cancelled before this version\n";
	$old = function ( $o, $notes ) use ( $order, $wpdb ) { // Como lo dejaba la 0.74: sin nada apuntado.
		$x = $order( $o );
		$x->delete_meta_data( DOX_POS_CANCELLED_META );
		$x->set_date_modified( time() - DAY_IN_SECONDS );
		$x->save();
		if ( ! $notes ) {
			foreach ( wc_get_order_notes( array( 'order_id' => $o ) ) as $n ) {
				wc_delete_order_note( $n->id );
			}
		}
		$t = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->posts} SET post_modified = %s, post_modified_gmt = %s WHERE ID = %d", $t, $t, $o ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_orders SET date_updated_gmt = %s WHERE id = %d", $t, $o ) );
	};
	$p = $simple( 5 );
	$o = $sell( array( array( $p, 1 ) ) );
	$act( $o, 'shipped' );
	$act( $o, 'cancel' );
	$old( $o, true );
	$i = $info( $o );
	$assert( 'its notes say it was shipped: back to shipped', $i['ok'] && ! str_contains( $i['text'], 'not saved' ) && 'ok' === $act( $o, 'restore' ) && $order( $o )->has_status( 'enviado' ) && 4 === $stock( $p ), array( $i, $order( $o )->get_status() ) );
	$o = $sell( array( array( $p, 1 ) ) );
	$act( $o, 'cancel' );
	$old( $o, false );
	$plan = dox_pos_restore_plan( $order( $o ) );
	$assert( 'no notes: the safest status, and the plan says it is a guess', $plan['guess'] && 'processing' === $plan['status'] && 'ok' === $act( $o, 'restore' ), $plan );
	$o = $sell( array( array( $p, 1 ) ), array( 'hold_hours' => 24 ), true );
	$act( $o, 'release' );
	$old( $o, false );
	$assert( 'no notes, a layaway: back on layaway', 'on-hold' === dox_pos_restore_plan( $order( $o ) )['status'] );
	$wpdb->query( "UPDATE {$wpdb->prefix}wc_orders SET date_updated_gmt = UTC_TIMESTAMP() WHERE id = $o" );
	$wpdb->query( "UPDATE {$wpdb->posts} SET post_modified = NOW(), post_modified_gmt = UTC_TIMESTAMP() WHERE ID = $o" );
	$assert( 'cancelled this very moment and nothing saved yet: wait', str_starts_with( $act( $o, 'restore' ), 'dox_pos_ocupado' ) );

	echo "2: the note is in another language\n";
	$uid     = wp_insert_user( array( 'user_login' => 'r_' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password(), 'role' => 'caja' ) );
	$users[] = $uid;
	$es      = array( '', '' ); // Cómo lo dice WooCommerce en español, de su archivo.
	foreach ( array( '.l10n.php', '.mo' ) as $ext ) {
		$file = WP_LANG_DIR . '/plugins/woocommerce-es_ES' . $ext;
		if ( '' === $es[0] && is_readable( $file ) ) {
			$mo = WP_Translation_File::create( $file );
			$es = array( $mo->translate( 'Order status changed from %1$s to %2$s.' ), $mo->translate( "Order status\4Cancelled" ), $mo->translate( "Order status\4Processing" ) );
		}
	}
	$assert( 'the store has WooCommerce in Spanish (needed below)', '' !== $es[0] );
	$notes = array(
		'English'                                => array( 'Order status changed from Shipped to Cancelled.', 'enviado' ),
		'Spanish'                                => array( sprintf( $es[0], 'Enviado', $es[1] ), 'enviado' ),
		'both mixed'                             => array( 'Order status changed from Enviado to Cancelled.', 'enviado' ),
		'Spanish, to ship'                       => array( 'Cancelado por Ana. ' . sprintf( $es[0], $es[2], $es[1] ), 'processing' ),
		'a language that is no longer installed' => array( 'Order status changed from Verzonden to Geannuleerd.', '' ),
	);
	foreach ( array( 'es_ES', 'en_US' ) as $locale ) {
		foreach ( $notes as $k => $n ) {
			$o = $sell( array( array( $simple( 5 ), 1 ) ) );
			$act( $o, 'cancel' );
			$old( $o, true ); // Queda la nota vieja de "Processing to Cancelled": la que vale es la última.
			$order( $o )->add_order_note( $n[0] );
			$old( $o, true );
			dox_pos_force_locale( $locale );
			$before = array( determine_locale(), get_locale(), __( 'Cancelled', 'woocommerce' ), __( 'Shipped', 'dox-pos' ), wp_date( 'F', 0 ), $GLOBALS['wp_locale']->month );
			$plan   = array( dox_pos_restore_plan( $order( $o ) ), dox_pos_restore_plan( $order( $o ) ) );
			$after  = array( determine_locale(), get_locale(), __( 'Cancelled', 'woocommerce' ), __( 'Shipped', 'dox-pos' ), wp_date( 'F', 0 ), $GLOBALS['wp_locale']->month );
			wp_set_current_user( $uid );
			$offer = dox_pos_can_restore( $order( $o ) );
			$r     = 'processing' === $n[1] ? '' : $act( $o, 'restore' );
			wp_set_current_user( 1 );
			$admin = $act( $o, 'restore' );
			dox_pos_force_locale( 'en_US' );
			$assert( "register in $locale, note in $k: " . ( $n[1] ? "back to {$n[1]}" : 'it is a guess' ), $plan[0] === $plan[1] && ( $n[1] ? ! $plan[0]['guess'] && $n[1] === $plan[0]['status'] : $plan[0]['guess'] ), $plan );
			$assert( "register in $locale, note in $k: the language stays as it was", $before === $after, array( array_slice( $before, 0, 5 ), array_slice( $after, 0, 5 ) ) );
			$assert( "register in $locale, note in $k: " . ( 'processing' === $n[1] ? 'the cashier can' : 'only who manages the store can' ), 'processing' === $n[1] ? $offer : ! $offer && str_starts_with( $r, 'dox_pos_permiso' ), array( $offer, $r ) );
			$assert( "register in $locale, note in $k: and the administrator does", 'ok' === $admin && $order( $o )->has_status( $n[1] ? $n[1] : 'processing' ), $admin );
		}
	}

	echo "2: WooCommerce read the order while it was being restored\n";
	foreach ( array( 'known', 'guess', 'refused' ) as $case ) {
		$p = $simple( 5 );
		$o = $sell( array( array( $p, 1 ) ) );
		$act( $o, 'cancel' );
		if ( 'known' !== $case ) {
			$old( $o, false );
		}
		$stale = null;
		$spy   = function ( $sql ) use ( &$stale, &$spy, $o, $case ) { // La reserva de unidades: el pedido está en su paso por pendiente.
			if ( str_contains( $sql, 'wc_reserved_stock' ) && preg_match( '/^\s*INSERT/i', $sql ) ) {
				$stale = $stale ? $stale : dox_pos_order_fresh( $o );
				if ( 'refused' === $case ) { // Las dos veces que se intenta (dox_pos_reserve_stock).
					throw new Exception( 'test' );
				}
				remove_filter( 'query', $spy );
			}
			return $sql;
		};
		add_filter( 'query', $spy );
		$log = ini_set( 'error_log', '/dev/null' );
		$r   = $act( $o, 'restore' );
		ini_set( 'error_log', $log );
		remove_filter( 'query', $spy );
		$assert( "$case: the case happens", $stale && $stale->has_status( 'pending' ) && ( 'refused' === $case ? 'ok' !== $r : 'ok' === $r ), array( $r, $stale ? $stale->get_status() : null ) );
		if ( ! $stale ) {
			continue;
		}
		$stale->update_status( 'cancelled' );
		$plan = dox_pos_restore_plan( $order( $o ) );
		$assert( "$case: it does not remember that step", 'processing' === $plan['status'] && ( 'refused' === $case ) === $plan['guess'] && 5 === $stock( $p ), array( $plan, $stock( $p ) ) );
		$r = $act( $o, 'restore' );
		$assert( "$case: and it goes back to where it was", 'ok' === $r && $order( $o )->has_status( 'processing' ) && 4 === $stock( $p ), array( $r, $order( $o )->get_status(), $stock( $p ) ) );
	}
	$order( $o )->update_status( 'pending' );
	$order( $o )->update_status( 'cancelled' );
	$plan = dox_pos_restore_plan( $order( $o ) );
	$assert( 'one that really was pending goes back to pending', 'pending' === $plan['status'] && 'ok' === $act( $o, 'restore' ) && $order( $o )->has_status( 'pending' ), $plan );

	echo "2: a layaway whose deadline passed\n";
	$p = $simple( 2 );
	$o = $sell( array( array( $p, 1 ) ), array( 'hold_hours' => 24 ), true );
	$x = $order( $o );
	$x->update_meta_data( '_dox_pos_hold_until', time() - 60 );
	$x->save();
	dox_pos_release_hold( $o );
	$assert( 'it expired', $order( $o )->has_status( 'cancelled' ) && 2 === $stock( $p ) );
	$r     = $act( $o, 'restore' );
	$until = (int) $order( $o )->get_meta( '_dox_pos_hold_until' );
	$want  = dox_pos_hold_default_hours() * HOUR_IN_SECONDS;
	$assert( 'it gets the deadline of the settings, counted from now, and it is scheduled', 'ok' === $r && abs( $until - time() - $want ) < 10 && abs( (int) as_next_scheduled_action( 'dox_pos_release_hold', array( 'order_id' => $o ), 'dox-pos' ) - $until ) < 10, array( $r, $until - time(), $want ) );
	dox_pos_release_hold( $o );
	$assert( 'the expiry still works on it', $order( $o )->has_status( 'cancelled' ) && 2 === $stock( $p ) );
	$o = $sell( array( array( $p, 1 ) ), array( 'hold_hours' => 0 ), true );
	$act( $o, 'release' );
	$assert( 'without a deadline it stays without one', 'ok' === $act( $o, 'restore' ) && 0 === (int) $order( $o )->get_meta( '_dox_pos_hold_until' ) && dox_pos_layaway_open( $order( $o ) ) );

	echo "3: units\n";
	$p = $simple( 2 );
	$q = $simple( 2 );
	$o = $sell( array( array( $p, 1 ), array( $q, 2 ) ) );
	$act( $o, 'cancel' );
	$sell( array( array( $q, 1 ) ) );
	$i = $info( $o );
	$r = $act( $o, 'restore' );
	$assert( 'one of two products is short: nothing is restored and it says which', str_starts_with( $r, 'dox_pos_sin_stock' ) && str_contains( $r, wc_get_product( $q )->get_name() ) && ! $i['ok'] && $order( $o )->has_status( 'cancelled' ) && 2 === $stock( $p ) && 1 === $stock( $q ) && ',' === $taken( $o ), array( $r, $i, $stock( $p ), $stock( $q ) ) );
	wp_delete_post( $q, true );
	$assert( 'a product that no longer exists: said too', str_contains( $act( $o, 'restore' ), 'no longer exists' ) && $order( $o )->has_status( 'cancelled' ) && 2 === $stock( $p ) );
	list( $pid, $ids ) = $variable( 'own', 3 );
	$o = $sell( array( array( $ids[0], 1 ) ) );
	$act( $o, 'cancel' );
	wp_delete_post( $ids[0], true );
	$assert( 'nor with a size that no longer exists', str_contains( $act( $o, 'restore' ), 'no longer exists' ) && $order( $o )->has_status( 'cancelled' ) );
	foreach ( array( 'own', 'parent', 'pool' ) as $mode ) {
		list( $pid, $ids ) = $variable( $mode, 3 );
		$see = fn( $k ) => 'parent' === $mode ? $stock( $pid ) : $stock( $ids[ $k ] );
		$o   = $sell( array( array( $ids[0], 1 ), array( $ids[1], 2 ) ) );
		$b   = array( $see( 0 ), $see( 1 ), $see( 2 ) );
		$act( $o, 'cancel' );
		$c = array( $see( 0 ), $see( 1 ), $see( 2 ) );
		$assert( "$mode: restored with its two sizes", array( 3, 3, 3 ) === $c && 'ok' === $act( $o, 'restore' ) && array( $see( 0 ), $see( 1 ), $see( 2 ) ) === $b, array( $b, $c ) );
		$act( $o, 'cancel' );
		$sell( array( array( $ids[1], 'own' === $mode ? 2 : 1 ) ) );
		$c = array( $see( 0 ), $see( 1 ), $see( 2 ) );
		$r = $act( $o, 'restore' );
		$assert( "$mode: not enough for both sizes together: nothing moves", str_starts_with( $r, 'dox_pos_sin_stock' ) && array( $see( 0 ), $see( 1 ), $see( 2 ) ) === $c && $order( $o )->has_status( 'cancelled' ), array( $r, $c ) );
	}
	foreach ( array( 'parent', 'pool' ) as $mode ) {
		list( $pid, $ids ) = $variable( $mode, 4, array( 0 => 2, 2 => 2 ) );
		$start = $pieces( $ids );
		$o     = $sell( array( array( $ids[0], 1, $ids[2] ) ) ); // Se vende la primera talla con la prenda de la última.
		$sold  = $pieces( $ids );
		$act( $o, 'cancel' );
		$back = $pieces( $ids );
		$r    = $act( $o, 'restore' );
		$assert( "$mode, actual sizes: the same piece goes out again", '2,,2' === $start && '2,,1' === $sold && $start === $back && 'ok' === $r && $sold === $pieces( $ids ), array( $start, $sold, $back, $r, $pieces( $ids ) ) );
		$act( $o, 'cancel' );
		$sell( array( array( $ids[2], 2, $ids[2] ) ) );
		$r = $act( $o, 'restore' );
		$assert( "$mode, actual sizes: if that piece is gone, another one", 'ok' === $r && '1,,0' === $pieces( $ids ), array( $r, $pieces( $ids ) ) );
	}

	echo "4: money\n";
	$bal = fn( $ph ) => (float) dox_pos_credit_balance( dox_pos_credit_key( $ph ) );
	$p   = $simple( 20 );
	$ph  = $phone();
	$who = array( 'customer' => array( 'name' => 'Ana Prueba', 'phone' => $ph ) );
	dox_pos_credit_adjust( $ph, 'Ana Prueba', 60, 'test' );
	$o = $sell( array( array( $p, 1 ) ), $who + array( 'credit' => 60 ) );
	$assert( 'paid 60 of 100 with credit', 0.0 === $bal( $ph ) && 40.0 === (float) $order( $o )->get_total(), $bal( $ph ) );
	$act( $o, 'cancel' );
	$assert( 'cancelling gives it back', 60.0 === $bal( $ph ), $bal( $ph ) );
	$assert( 'restoring uses it again, once', 'ok' === $act( $o, 'restore' ) && 0.0 === $bal( $ph ), $bal( $ph ) );
	$act( $o, 'cancel' );
	$assert( 'and cancelling again gives it back, once', 60.0 === $bal( $ph ), $bal( $ph ) );
	$s2 = $sell( array( array( $p, 1 ) ), $who + array( 'credit' => 10 ) );
	$u  = $stock( $p );
	$r  = $act( $o, 'restore' );
	$assert( 'part of it was spent: rejected, and nothing moves', str_starts_with( $r, 'dox_pos_saldo_usado' ) && 50.0 === $bal( $ph ) && $u === $stock( $p ) && $order( $o )->has_status( 'cancelled' ), array( $r, $bal( $ph ) ) );

	$ph  = $phone();
	$who = array( 'customer' => array( 'name' => 'Eva Prueba', 'phone' => $ph ) );
	$o   = $sell( array(), $who + array( 'deposit' => array( 'name' => 'Vestido', 'amount' => 30 ) ) );
	$act( $o, 'cancel' );
	$assert( 'a deposit to credit: cancelled, restored and cancelled', 0.0 === $bal( $ph ) && 'ok' === $act( $o, 'restore' ) && 30.0 === $bal( $ph ) && 'ok' === $act( $o, 'cancel' ) && 0.0 === $bal( $ph ), $bal( $ph ) );

	$ph  = $phone();
	$who = array( 'customer' => array( 'name' => 'Luz Prueba', 'phone' => $ph ) );
	$o   = $sell( array( array( $p, 1 ) ), $who + array( 'hold_hours' => 24, 'hold_deposit' => array( 'amount' => 25, 'payment' => 'efectivo' ) ), true );
	$kid = 0;
	foreach ( $order( $o )->get_fees() as $f ) {
		$kid = $kid ? $kid : (int) $f->get_meta( '_dox_pos_dep_order' );
	}
	$GLOBALS['r_orders'][] = $kid;
	$act( $o, 'release' );
	$assert( 'a layaway with a deposit: released, it becomes credit', 25.0 === $bal( $ph ) );
	$r  = $act( $o, 'restore' );
	$lw = dox_pos_layaway_brief( $order( $o ) );
	$assert( 'restored: the deposit is in the layaway again and not in the credit', 'ok' === $r && 0.0 === $bal( $ph ) && $lw['open'] && 25.0 === (float) $lw['deposited'] && 75.0 === (float) $lw['remaining'], array( $r, $bal( $ph ), $lw ) );
	$r = $act( $o, 'paid', array( 'payment' => 'efectivo' ) );
	$assert( 'and the rest can be charged', 'ok' === $r && $order( $o )->has_status( 'processing' ) && 0.0 === $bal( $ph ), $r );
	$act( $o, 'cancel' );
	$assert( 'paid, cancelled and restored: ready to ship, credit used once', 25.0 === $bal( $ph ) && 'ok' === $act( $o, 'restore' ) && $order( $o )->has_status( 'processing' ) && 0.0 === $bal( $ph ), $bal( $ph ) );
	$o = $sell( array( array( $p, 1 ) ), $who + array( 'hold_hours' => 24, 'hold_deposit' => array( 'amount' => 25, 'payment' => 'efectivo' ) ), true );
	foreach ( $order( $o )->get_fees() as $f ) {
		$GLOBALS['r_orders'][] = $kid = (int) $f->get_meta( '_dox_pos_dep_order' );
	}
	$c = $act( $o, 'release', array( 'refund' => true, 'refund_payment' => 'transferencia' ) ); // En efectivo pide la caja abierta.
	$r = $act( $o, 'restore' );
	$assert( 'its deposit was given back in money: rejected', str_starts_with( $r, 'dox_pos_reembolsado' ) && 0.0 === $bal( $ph ), array( $c, $r, $bal( $ph ) ) );
	$assert( 'the deposit itself is not restored on its own', false === dox_pos_can_restore( $order( $kid ) ) );
	$o = $sell( array( array( $p, 2 ) ) );
	wc_create_refund( array( 'order_id' => $o, 'amount' => 50 ) );
	$order( $o )->update_status( 'cancelled' );
	$r = $act( $o, 'restore' );
	$assert( 'a cancelled order with a refund: rejected', str_starts_with( $r, 'dox_pos_reembolsado' ) && $order( $o )->has_status( 'cancelled' ), $r );
	$o = $sell( array( array( $p, 1 ) ) );
	wc_create_refund( array( 'order_id' => $o, 'amount' => 100 ) );
	$order( $o )->update_status( 'refunded' );
	$assert( 'a refunded order: neither offered nor restored', ! dox_pos_can_restore( $order( $o ) ) && str_starts_with( $act( $o, 'restore' ), 'dox_pos_estado' ) );

	echo "4: reports and the till\n";
	$day   = wp_date( 'Y-m-d' );
	$sum   = function () use ( $day, $forget ) {
		$forget();
		dox_pos_history_forget_cache();
		$s = dox_pos_history_sales( $day, $day );
		$c = dox_pos_history_cash( $day, $day );
		return md5( wp_json_encode( array( $s['totals'] ?? $s, $c['totals'] ?? $c ) ) );
	};
	$ph    = $phone();
	dox_pos_credit_adjust( $ph, 'Sol Prueba', 30, 'test' );
	$o     = $sell( array( array( $p, 2 ) ), array( 'credit' => 30, 'customer' => array( 'name' => 'Sol Prueba', 'phone' => $ph ) ) );
	$have  = $sum();
	$act( $o, 'cancel' );
	$gone  = $sum();
	$act( $o, 'restore' );
	$assert( 'sales and daily cash say the same as before cancelling', $have !== $gone && $have === $sum() );
	update_option( 'dox_pos_counter', 'yes' );
	if ( ! dox_pos_counter_on() ) {
		update_option( 'dox_pos_counter', 1 );
	}
	if ( dox_pos_counter_open_shift() ) {
		dox_pos_counter_close( 0 );
	}
	dox_pos_counter_open( 10 );
	$sid  = (int) dox_pos_counter_open_shift()->id;
	$till = fn() => (float) dox_pos_counter_summary( dox_pos_counter_get_shift( $sid ) )['expected'];
	$cs   = function () use ( $sell, $p, $sid, $order ) {
		$o = $sell( array( array( $p, 1 ) ), array( 'counter' => true, 'tendered' => 100 ) );
		if ( $sid !== (int) $order( $o )->get_meta( '_dox_pos_shift' ) ) {
			throw new Exception( 'the sale has no shift' );
		}
		return $o;
	};
	$a = $cs();
	$b = $cs();
	$assert( 'open till: 10 and two sales of 100', 210.0 === $till(), $till() );
	$act( $a, 'cancel' );
	$mid = $till();
	$assert( 'open till: cancelled out, restored in', 110.0 === $mid && 'ok' === $act( $a, 'restore' ) && 210.0 === $till(), $till() );
	$act( $a, 'cancel' );
	sleep( 1 );
	dox_pos_counter_close( 110 );
	$assert( 'cancelled before closing: rejected, that closing no longer changes', str_starts_with( $act( $a, 'restore' ), 'dox_pos_caja_cerrada' ), $act( $a, 'restore' ) );
	sleep( 1 );
	$act( $b, 'cancel' );
	$assert( 'cancelled after closing (it is in that closing): restored', 'ok' === $act( $b, 'restore' ) );

	echo "1: who can\n";
	foreach ( array( 'caja' => 'cashier' ) as $role => $label ) {
		$uid     = wp_insert_user( array( 'user_login' => 'r_' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password(), 'role' => $role ) );
		$users[] = $uid;
	}
	$ready = $sell( array( array( $p, 1 ) ) );
	$done  = $sell( array( array( $p, 1 ) ) );
	$act( $done, 'delivered' );
	$w = $web( $p, 'processing' );
	foreach ( array( $ready, $done, $w ) as $o ) {
		$act( $o, 'cancel' );
	}
	wp_set_current_user( $uid );
	$assert( 'the cashier is offered what they can cancel today', dox_pos_can_restore( $order( $ready ) ) && ! dox_pos_can_restore( $order( $done ) ) && ! dox_pos_can_restore( $order( $w ) ) );
	$assert( 'and the server says the same', 'ok' === $act( $ready, 'restore' ) && str_starts_with( $act( $done, 'restore' ), 'dox_pos_permiso' ) && str_starts_with( $act( $w, 'restore' ), 'dox_pos_permiso' ) );
	$note = wc_get_order_notes( array( 'order_id' => $ready, 'limit' => 1, 'orderby' => 'id' ) )[0]->content;
	$assert( '6: the note says who', str_contains( $note, get_userdata( $uid )->display_name ), $note );
	wp_set_current_user( 1 );

	echo "7: the trash\n";
	$o = $sell( array( array( $p, 1 ) ) );
	$act( $o, 'cancel' );
	$u = $stock( $p );
	$order( $o )->delete( false );
	$assert( 'in the trash it is not restored', str_starts_with( $act( $o, 'restore' ), 'dox_pos_estado' ) && $u === $stock( $p ) && $order( $o )->has_status( 'trash' ) );

	echo "6: at the same time\n";
	for ( $i = 1; $i <= 3; $i++ ) {
		$p = $simple( 5 );
		$o = $sell( array( array( $p, 2 ) ) );
		$act( $o, 'cancel' );
		$r = r_race( array( array( 'do' => 'restore', 'id' => $o, 'slow' => 1 ), array( 'do' => 'restore', 'id' => $o, 'slow' => 1 ), array( 'do' => 'restore', 'id' => $o ) ) );
		$assert( "round $i: three restores: one gets in, the units go out once", 1 === count( array_filter( array_column( $r, 'ok' ) ) ) && 3 === $stock( $p ) && '2' === $taken( $o ), array( $r, $stock( $p ) ) );
		$r = r_race( array( array( 'do' => 'cancel', 'id' => $o, 'slow' => 1 ), array( 'do' => 'restore', 'id' => $o, 'slow' => 1 ), array( 'do' => 'status', 'to' => 'cancelled', 'id' => $o, 'slow' => 1 ) ) );
		$is = $order( $o )->has_status( 'cancelled' );
		$assert( "round $i: cancel, restore and cancel in WooCommerce: units and status agree", ( $is ? 5 : 3 ) === $stock( $p ) && ( $is ? '' : '2' ) === $taken( $o ), array( $r, $order( $o )->get_status(), $stock( $p ), $taken( $o ) ) );
		$p = $simple( 5 );
		$o = $sell( array( array( $p, 2 ) ) );
		$r = r_race( array( array( 'do' => 'cancel', 'id' => $o, 'slow' => 1 ), array( 'do' => 'status', 'to' => 'cancelled', 'id' => $o, 'wait' => 200000 ), array( 'do' => 'restore', 'id' => $o, 'wait' => 100000, 'slow' => 1 ) ) );
		$is = $order( $o )->has_status( 'cancelled' );
		$assert( "round $i: a late cancel from WooCommerce does not give back the units of a restored order", ( $is ? 5 : 3 ) === $stock( $p ) && ( $is ? '' : '2' ) === $taken( $o ), array( $r, $order( $o )->get_status(), $stock( $p ), $taken( $o ) ) );
		$p = $simple( 1 );
		$a = $sell( array( array( $p, 1 ) ) );
		$act( $a, 'cancel' );
		$b = $sell( array( array( $p, 1 ) ) );
		$act( $b, 'cancel' );
		$r = r_race( array( array( 'do' => 'restore', 'id' => $a, 'watch' => $p, 'reject' => 2 ), array( 'do' => 'restore', 'id' => $b, 'watch' => $p, 'reject' => 2 ), array( 'do' => 'sale', 'id' => $p, 'watch' => $p, 'reject' => 2 ) ) );
		$assert( "round $i: the last unit, two restores and a sale, with deadlocks: only one takes it", 1 === count( array_filter( array_column( $r, 'ok' ) ) ) && 0 === $stock( $p ), array( $r, $stock( $p ) ) );
		list( $pid, $ids ) = $variable( 'pool', 1 );
		$a = $sell( array( array( $ids[0], 1 ) ) );
		$act( $a, 'cancel' );
		$b = $sell( array( array( $ids[1], 1 ) ) );
		$act( $b, 'cancel' );
		$r = r_race( array( array( 'do' => 'restore', 'id' => $a ), array( 'do' => 'restore', 'id' => $b ), array( 'do' => 'sale', 'id' => $ids[2] ) ) );
		$assert( "round $i: the same with a shared unit and three sizes", 1 === count( array_filter( array_column( $r, 'ok' ) ) ) && 0 === $stock( $ids[0] ) && 0 === $stock( $ids[1] ), array( $r, $stock( $ids[0] ) ) );
	}

	echo "A: cancelled from two places at once\n";
	$two = function ( $jobs ) use ( $simple, $sell, $phone, $stock, $bal ) {
		$p  = $simple( 5 );
		$ph = $phone();
		dox_pos_credit_adjust( $ph, 'Mar Prueba', 40, 'test' );
		$o = $sell( array( array( $p, 2 ) ), array( 'credit' => 40, 'customer' => array( 'name' => 'Mar Prueba', 'phone' => $ph ) ) );
		$r = r_race( array_map( fn( $j ) => $j + array( 'id' => $o, 'slow' => 1 ), $jobs ) );
		return array( $stock( $p ), $bal( $ph ), $r );
	};
	$wc  = array( 'do' => 'status', 'to' => 'cancelled' );
	for ( $i = 1; $i <= 3; $i++ ) {
		$r = $two( array( array( 'do' => 'cancel' ), $wc ) );
		$assert( "round $i: the register and WooCommerce: units and credit come back once", 5 === $r[0] && 40.0 === $r[1], $r );
		$r = $two( array( $wc, $wc ) );
		$assert( "round $i: twice from WooCommerce: once too", 5 === $r[0] && 40.0 === $r[1], $r );
	}
	$r = $two( array( $wc + array( 'nolock' => 1 ), $wc + array( 'nolock' => 1 ) ) );
	$assert( 'control: without the lock the units did come back twice', 7 === $r[0], $r );

	echo "B: the unit that could not go back\n";
	foreach ( array( 'simple', 'pool' ) as $kind ) {
		if ( 'simple' === $kind ) {
			$p   = $simple( 3 );
			$o   = $sell( array( array( $p, 2 ) ) );
			$get = fn() => $stock( $p ) . '';
		} else {
			list( $pid, $ids ) = $variable( 'pool', 3, array( 0 => 1, 2 => 2 ) );
			$p   = $ids[2];
			$o   = $sell( array( array( $p, 2, $p ) ) );
			$get = fn() => $stock( $p ) . ' ' . $pieces( $ids );
		}
		$out = $get();
		$r   = r_end( r_start( array( 'do' => 'cancel', 'id' => $o, 'watch' => $p, 'reject' => 9 ) ) );
		$n   = implode( ' ', wp_list_pluck( wc_get_order_notes( array( 'order_id' => $o ) ), 'content' ) );
		$assert( "$kind: cancelled, the line still says 2 are out, with a note and a warning", $r['ok'] && 3 === $r['tries'] && '' !== $r['warning'] && '2' === $taken( $o ) && str_contains( $n, 'did NOT go back' ) && $out === $get(), array( $r, $taken( $o ), $out, $get() ) );
		$r = $act( $o, 'restore' );
		$assert( "$kind: restoring does not take them again", 'ok' === $r && $out === $get() && '2' === $taken( $o ), array( $r, $get(), $taken( $o ) ) );
		$r = $act( $o, 'cancel' );
		$assert( "$kind: and cancelling again puts them back", 'ok' === $r && '3' === substr( $get(), 0, 1 ) && ( 'simple' === $kind || '3 1,,2' === $get() ) && '' === $taken( $o ), array( $r, $get(), $taken( $o ) ) );
		$r = r_end( r_start( array( 'do' => 'restore', 'id' => $o, 'watch' => $p, 'reject' => 2 ) ) );
		$assert( "$kind: restoring with two deadlocks: the third attempt gets in", $r['ok'] && 3 === $r['tries'] && '' === $r['warning'] && $out === $get(), array( $r, $get() ) );
		$act( $o, 'cancel' );
		$r = r_end( r_start( array( 'do' => 'restore', 'id' => $o, 'watch' => $p, 'reject' => 9 ) ) );
		$assert( "$kind: if it never gets in, it says so, and cancelling adds nothing", $r['ok'] && '' !== $r['warning'] && '' === $taken( $o ) && 'ok' === $act( $o, 'cancel' ) && '3' === substr( $get(), 0, 1 ), array( $r, $get() ) );
	}
} catch ( Throwable $e ) {
	$assert( 'no errors', false, $e->getMessage() . ' ' . $e->getLine() . ' ' . $e->getFile() );
} finally {
	wp_set_current_user( 1 );
	foreach ( array_unique( array_filter( $GLOBALS['r_orders'] ) ) as $oid ) {
		as_unschedule_all_actions( 'dox_pos_release_hold', array( 'order_id' => $oid ), 'dox-pos' );
		$x = wc_get_order( $oid );
		if ( $x ) {
			$x->delete( true );
		}
	}
	foreach ( $made as $pid ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation'", $pid ) ) as $vid ) {
			wp_delete_post( $vid, true );
		}
		wp_delete_post( $pid, true );
		$wpdb->delete( dox_pos_stock_log_table(), array( 'product_id' => $pid ) );
	}
	foreach ( $users as $uid ) {
		wp_delete_user( $uid );
	}
	foreach ( $new_terms as $tid ) {
		wp_delete_term( $tid, 'pa_talla' );
	}
	if ( $new_tax ) {
		wc_delete_attribute( wc_attribute_taxonomy_id_by_name( 'pa_talla' ) );
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id > %d', dox_pos_credit_table(), $credit_from ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}dox_pos_shifts WHERE id > %d", $shift_from ) );
	foreach ( $opts as $k => $v ) {
		false === $v ? delete_option( $k ) : update_option( $k, $v );
	}
	as_unschedule_all_actions( DOX_POS_STOCK_FIX_HOOK );
	dox_pos_stock_dirty( 0, true );
}
echo $fails ? "FAILED: $fails\n" : "ALL OK\n";
