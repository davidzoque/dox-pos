<?php
/**
 * El precio que includes/stock-sync.php repone cuando un producto se agota y la tienda oculta lo agotado, con un
 * precio distinto en cada talla: en orden, sin repetir y con la tabla de WooCommerce al día, también cuando es
 * WooCommerce quien lo rehace desde varias peticiones, sin nuestro candado. Fuera del zip. Por HTTP, con ventas y
 * cancelaciones de verdad: tools/test-precios-http.php.
 *
 *     wp eval-file tools/test-precios-por-talla.php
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

/* Otro proceso: revisa el producto (child) o lo sincroniza como WooCommerce, sin candado (child-wc), a la vez que los demás y despacio, para que se crucen. */
if ( isset( $args[0] ) && in_array( $args[0], array( 'child', 'child-wc' ), true ) ) {
	list( $who, $pid, $file ) = $args;
	wc_get_product( $pid )->get_price(); // Con lo de la base ya recordado, como en una petición de verdad.
	add_filter(
		'add_post_metadata',
		function ( $check, $id, $key ) {
			if ( '_price' === $key ) {
				usleep( 'child' === $who ? 100000 : wp_rand( 5000, 120000 ) );
			}
			return $check;
		},
		10,
		3
	);
	touch( $file . '-' . getmypid() );
	for ( $i = 0; $i < 3000 && ! file_exists( $file ); $i++ ) {
		usleep( 10000 );
		clearstatcache();
	}
	if ( 'child' === $who ) {
		dox_pos_stock_sync_many( array( (int) $pid ) );
	} else {
		usleep( wp_rand( 0, 200000 ) );
		WC_Product_Variable::sync( (int) $pid );
	}
	return;
}

$pass  = 0;
$fail  = 0;
$check = function ( $name, $got, $want ) use ( &$pass, &$fail ) {
	$ok = $got === $want;
	$ok ? $pass++ : $fail++;
	echo $ok ? "  [OK]   {$name}\n" : "  [FAIL] {$name} -> {$got}, se esperaba {$want}\n";
};
$made     = array();
$orders   = array();
$old_hide = get_option( 'woocommerce_hide_out_of_stock_items' );

// $mode: parent (el total del producto), pool (una bolsa) u own (cada talla con las suyas).
$make = function ( $mode, $qty, $prices = array( '100', '120', '90' ) ) use ( &$made ) {
	$names = array( 'Talla 2', 'Talla 4', 'Talla 6' );
	$a     = new WC_Product_Attribute();
	$a->set_name( 'Talla' );
	$a->set_options( $names );
	$a->set_variation( true );
	$p = new WC_Product_Variable();
	$p->set_name( 'Precios por talla' );
	$p->set_status( 'publish' );
	$p->set_attributes( array( $a ) );
	if ( 'parent' === $mode ) {
		$p->set_manage_stock( true );
		$p->set_stock_quantity( $qty );
	}
	$pid    = $p->save();
	$made[] = $pid;
	$ids    = array();
	foreach ( $names as $i => $name ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $pid );
		$v->set_attributes( array( 'talla' => $name ) );
		$v->set_regular_price( $prices[ $i ] );
		if ( 'parent' !== $mode ) {
			$v->set_manage_stock( true );
			$v->set_stock_quantity( $qty );
		}
		if ( 'pool' === $mode ) {
			$v->update_meta_data( DOX_POS_POOL_META, 'g' );
		}
		$ids[] = $v->save();
	}
	WC_Product_Variable::sync( $pid );
	wp_cache_flush();
	dox_pos_pool_forget();
	return array( $pid, $ids );
};
// Lo que pasa al terminar una petición.
$flush = function () {
	WC_Post_Data::do_deferred_product_sync();
	dox_pos_stock_flush();
	dox_pos_stock_price_last_look();
	wp_cache_flush();
	dox_pos_pool_forget();
};
// "los _price en su orden | mínimo/máximo de la tabla", leídos de la base.
$state = function ( $pid ) use ( $wpdb ) {
	$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_price' ORDER BY meta_id", $pid ) );
	$look = $wpdb->get_row( $wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $pid ) );
	return implode( ',', $rows ) . '|' . (float) $look->min_price . '/' . (float) $look->max_price;
};
$zero  = fn( $pid ) => $wpdb->update( $wpdb->wc_product_meta_lookup, array( 'min_price' => 0, 'max_price' => 0 ), array( 'product_id' => $pid ) );
$good  = '90,100,120|90/120';
// Varios procesos con el mismo producto a la vez: los primeros $wc sincronizan como WooCommerce, los demás lo revisan.
$race = function ( $pid, $n = 5, $wc = 0 ) {
	$file  = get_temp_dir() . 'dox-precios-' . wp_generate_password( 8, false );
	$procs = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$cmd     = array( PHP_BINARY, '-d', 'memory_limit=1G', '-d', 'error_reporting=0', realpath( $_SERVER['argv'][0] ), '--path=' . ABSPATH, 'eval-file', __FILE__, $i < $wc ? 'child-wc' : 'child', (string) $pid, $file );
		$procs[] = proc_open( $cmd, array( 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
	}
	for ( $i = 0; $i < 3000 && count( glob( $file . '-*' ) ) < $n; $i++ ) {
		usleep( 10000 );
	}
	$ready = count( glob( $file . '-*' ) );
	touch( $file );
	$codes = array_map( 'proc_close', $procs );
	array_map( 'unlink', glob( $file . '*' ) );
	wp_cache_flush();
	return $ready === $n && ! array_filter( $codes );
};

try {
	update_option( 'woocommerce_hide_out_of_stock_items', 'yes' );

	echo "=== Se vende la última ===\n";
	foreach ( array( 'parent', 'pool', 'own' ) as $mode ) {
		list( $pid, $ids ) = $make( $mode, 1 );
		$flush();
		$check( "{$mode}: con existencias", $state( $pid ), $good );
		$out = dox_pos_create_order( array( 'lines' => array_map( fn( $id ) => array( 'id' => $id, 'qty' => 1 ), 'own' === $mode ? $ids : array( $ids[1] ) ), 'payment' => 'efectivo', 'ref' => wp_generate_uuid4() ), false );
		if ( ! is_wp_error( $out ) ) {
			$orders[] = (int) $out['order']['id'];
		}
		$flush();
		$check( "{$mode}: agotado, los precios en orden", wc_get_product( $pid )->get_stock_status() . ' ' . $state( $pid ), "outofstock {$good}" );
	}
	$check( 'dox_pos_stock_prices: de menor a mayor como números', implode( ',', dox_pos_stock_prices( $make( 'parent', 1, array( '100', '1000', '99.5' ) )[0] ) ), '99.5,100,1000' );

	echo "=== El precio está y la tabla quedó en 0 ===\n";
	foreach ( array( 'agotado' => 0, 'con existencias' => 2 ) as $name => $qty ) {
		list( $pid ) = $make( 'parent', $qty );
		$flush();
		dox_pos_stock_sync_many( array( $pid ) );
		$zero( $pid ); // Sin olvidar lo recordado: WooCommerce cree que la fila sigue bien.
		dox_pos_stock_sync_many( array( $pid ) );
		$check( "{$name}: la tabla se refresca", $state( $pid ), $good );
	}

	echo "=== Precio repetido ===\n";
	list( $pid ) = $make( 'parent', 0 );
	$flush();
	foreach ( array( '90', '100', '120' ) as $price ) {
		add_post_meta( $pid, '_price', $price );
	}
	dox_pos_stock_sync_many( array( $pid ) );
	$check( 'ya repetido: se limpia', $state( $pid ), $good );
	list( $pid ) = $make( 'parent', 0 );
	delete_post_meta( $pid, '_price' );
	$zero( $pid );
	$check( 'agotado y sin precio, cinco peticiones a la vez: terminan', $race( $pid ), true );
	$check( 'agotado y sin precio, cinco peticiones a la vez: una sola vez cada precio', $state( $pid ), $good );
	list( $pid, $ids ) = $make( 'parent', 2 );
	$flush();
	foreach ( $ids as $vid ) {
		wp_set_object_terms( $vid, 'outofstock', 'product_visibility' ); // Hay algo que corregir: las cinco rehacen el precio.
	}
	delete_post_meta( $pid, '_price' );
	$check( 'con existencias, cinco peticiones a la vez: terminan', $race( $pid ), true );
	$check( 'con existencias, cinco peticiones a la vez: una sola vez cada precio', $state( $pid ), $good );

	echo "=== Lo que deja el sync de WooCommerce cruzado con otro ===\n";
	$look = fn( $pid, $min, $max ) => $wpdb->update( $wpdb->wc_product_meta_lookup, array( 'min_price' => $min, 'max_price' => $max ), array( 'product_id' => $pid ) );
	$mess = function ( $pid, $rows ) use ( $wpdb ) {
		$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $pid, 'meta_key' => '_price' ) );
		foreach ( $rows as $price ) {
			$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $pid, 'meta_key' => '_price', 'meta_value' => $price ) );
		}
	};
	$ways = array(
		'al revisar el producto' => fn( $pid ) => dox_pos_stock_sync_many( array( $pid ) ),
		'al terminar el sync'    => fn( $pid ) => do_action( 'woocommerce_updated_product_price', $pid ),
		'en la última mirada'    => function ( $pid ) {
			dox_pos_stock_repriced( $pid );
			dox_pos_stock_price_last_look();
		},
	);
	foreach ( array( 'parent', 'pool', 'own' ) as $mode ) {
		list( $pid, $ids ) = $make( $mode, 2 );
		$flush();
		foreach ( $ways as $way => $fix ) {
			$mess( $pid, array( '100', '120', '90', '100', '120' ) );
			$look( $pid, 90, 120 );
			$fix( $pid );
			$check( "{$mode}: 100,120,90,100,120, {$way}", $state( $pid ), $good );
			$mess( $pid, array( '100', '120', '90' ) );
			$look( $pid, 100, 90 );
			$fix( $pid );
			$check( "{$mode}: sin repetir pero desordenado, {$way}", $state( $pid ), $good );
			$look( $pid, 90, 90 );
			$fix( $pid );
			$check( "{$mode}: precios bien y máximo de la tabla mal, {$way}", $state( $pid ), $good );
			$mess( $pid, array( '90', '100' ) );
			$look( $pid, 90, 100 );
			$fix( $pid );
			$check( "{$mode}: falta el de una talla a la vista, {$way}", $state( $pid ), $good );
		}
	}
	$meta = $wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_price' ORDER BY meta_id", $pid ) );
	$n    = $wpdb->num_queries;
	dox_pos_stock_fix_price( $pid );
	$n = $wpdb->num_queries - $n;
	$check( 'si está bien: dos consultas y no reescribe nada', $n . ' ' . implode( ',', $wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_price' ORDER BY meta_id", $pid ) ) ), '2 ' . implode( ',', $meta ) );
	$mess( $pid, array( '100', '90' ) );
	$fired = did_action( 'woocommerce_updated_product_price' );
	WC_Product_Variable::sync( $pid );
	$check( 'corregir no vuelve a lanzar el sync', did_action( 'woocommerce_updated_product_price' ) - $fired, 1 );
	$wpdb->update( $wpdb->wc_product_meta_lookup, array( 'stock_quantity' => 77, 'min_price' => 1 ), array( 'product_id' => $pid ) );
	dox_pos_stock_fix_price( $pid );
	$check( 'la tabla se corrige sin tocar sus existencias', (int) $wpdb->get_var( $wpdb->prepare( "SELECT stock_quantity FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $pid ) ) . ' ' . $state( $pid ), "77 {$good}" );
	wp_set_object_terms( $ids[1], 'outofstock', 'product_visibility' );
	dox_pos_stock_fix_price( $pid );
	$check( 'ocultar agotados: sin el precio de la talla oculta', $state( $pid ), '90,100|90/100' );
	foreach ( array( 'parent' => 2, 'pool' => 3, 'own' => 5 ) as $mode => $wc ) {
		list( $pid ) = $make( $mode, 2 );
		$flush();
		$bad = array();
		for ( $i = 0; $i < 6; $i++ ) {
			if ( ! $race( $pid, 5, $wc ) || $good !== $state( $pid ) ) {
				$bad[] = $state( $pid );
			}
		}
		$check( "{$mode}: cinco a la vez, {$wc} con el sync de WooCommerce sin candado, seis veces", implode( ' ', $bad ), '' );
	}
} finally {
	foreach ( $orders as $oid ) {
		$o = wc_get_order( $oid );
		if ( $o ) {
			$o->delete( true );
		}
	}
	foreach ( $made as $pid ) {
		$p = wc_get_product( $pid );
		if ( $p ) {
			foreach ( $p->get_children() as $vid ) {
				wp_delete_post( $vid, true );
			}
			$p->delete( true );
		}
	}
	update_option( 'woocommerce_hide_out_of_stock_items', $old_hide );
	dox_pos_stock_dirty( 0, true );
	dox_pos_stock_repriced( 0, true );
}

echo "\n{$pass} bien, {$fail} mal\n";
