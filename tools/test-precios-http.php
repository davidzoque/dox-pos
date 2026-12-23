<?php
/**
 * El precio por talla con ventas y cancelaciones a la vez, por HTTP contra la API de la caja: 6 ventas de golpe de un
 * producto con 3 unidades, sus 3 cancelaciones de golpe, y 6 ventas con 3 cancelaciones mezcladas. Después de cada
 * tanda mira que _price esté en orden, completo y sin repetir, y que la tabla de precios de WooCommerce coincida.
 * Repite con "ocultar agotados" encendido y apagado en los cinco tipos de producto. Fuera del zip.
 *
 *     PHP_CLI_SERVER_WORKERS=12 php -S localhost:PUERTO -t site router.php    (la tienda, con varios procesos)
 *     wp eval-file tools/test-precios-http.php [rondas=20] [tipo] [yes|no]
 *
 * Corre con los pedidos como los tenga la tienda (clásico o HPOS): hay que lanzarla en los dos modos.
 * SOLO en una tienda local de pruebas: crea productos y pedidos y cambia ajustes; al terminar lo deja como estaba.
 *
 * @package DoxPos
 */

if ( ! defined( 'WP_CLI' ) || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	exit( "Solo en una tienda local.\n" );
}

global $wpdb;
wp_set_current_user( 1 );
$rounds    = max( 1, (int) ( $args[0] ?? 20 ) );
$only_type = (string) ( $args[1] ?? '' );
$only_hide = (string) ( $args[2] ?? '' );
$types     = array(
	'own'         => 'unidades propias por talla',
	'parent'      => 'total del producto',
	'pool'        => 'grupo',
	'parent-real' => 'total del producto con talla real',
	'pool-real'   => 'grupo con talla real',
);

// Una sesión de verdad para la API: la cookie y su nonce.
$token                      = WP_Session_Tokens::get_instance( 1 )->create( time() + DAY_IN_SECONDS );
$cookie                     = wp_generate_auth_cookie( 1, time() + DAY_IN_SECONDS, 'logged_in', $token );
$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
$headers                    = array( 'Content-Type: application/json', 'X-WP-Nonce: ' . wp_create_nonce( 'wp_rest' ), 'Cookie: ' . LOGGED_IN_COOKIE . '=' . rawurlencode( $cookie ) );

/* Todas las peticiones a la vez. Cada una es [ruta, cuerpo]; devuelve [código, respuesta] en el mismo orden. */
$send = function ( $reqs ) use ( $headers ) {
	$multi = curl_multi_init();
	$list  = array();
	foreach ( $reqs as $r ) {
		$c = curl_init( rest_url( 'dox-pos/v1' . $r[0] ) );
		curl_setopt_array( $c, array( CURLOPT_POST => true, CURLOPT_POSTFIELDS => wp_json_encode( $r[1] ), CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90 ) );
		curl_multi_add_handle( $multi, $c );
		$list[] = $c;
	}
	do {
		curl_multi_exec( $multi, $running );
		curl_multi_select( $multi, 0.2 );
	} while ( $running );
	return array_map( fn( $c ) => array( (int) curl_getinfo( $c, CURLINFO_RESPONSE_CODE ), json_decode( (string) curl_multi_getcontent( $c ), true ) ), $list );
};

$made   = array();
$orders = array();
$make   = function ( $type ) use ( &$made ) {
	$names = array( 'Talla 2', 'Talla 4', 'Talla 6' );
	$a     = new WC_Product_Attribute();
	$a->set_name( 'Talla' );
	$a->set_options( $names );
	$a->set_variation( true );
	$p = new WC_Product_Variable();
	$p->set_name( 'Precios por HTTP ' . $type );
	$p->set_status( 'publish' );
	$p->set_attributes( array( $a ) );
	if ( 0 === strpos( $type, 'parent' ) ) {
		$p->set_manage_stock( true );
		$p->set_stock_quantity( 3 );
	}
	$pid    = $p->save();
	$made[] = $pid;
	$ids    = array();
	foreach ( $names as $i => $name ) {
		$v = new WC_Product_Variation();
		$v->set_parent_id( $pid );
		$v->set_attributes( array( 'talla' => $name ) );
		$v->set_regular_price( array( '100', '120', '90' )[ $i ] );
		if ( 0 !== strpos( $type, 'parent' ) ) {
			$v->set_manage_stock( true );
			$v->set_stock_quantity( 'own' === $type ? 1 : 3 );
		}
		if ( 0 === strpos( $type, 'pool' ) ) {
			$v->update_meta_data( DOX_POS_POOL_META, 'g' );
		}
		if ( strpos( $type, '-real' ) && $i < 2 ) {
			$v->update_meta_data( DOX_POS_REAL_SIZE_META, 'yes' );
			$v->update_meta_data( DOX_POS_REAL_QTY_META, $i ? '0' : '3' );
		}
		$ids[] = $v->save();
	}
	WC_Product_Variable::sync( $pid );
	WC_Post_Data::do_deferred_product_sync();
	dox_pos_stock_flush();
	return array( $pid, $ids );
};

// Los precios que tocan según lo que hay en la base: los de las tallas a la vista; si no queda ninguna, los de todas.
$want  = function ( $pid, $hide ) use ( $wpdb ) {
	$sql = "SELECT DISTINCT m.meta_value + 0 FROM {$wpdb->posts} v INNER JOIN {$wpdb->postmeta} m ON m.post_id = v.ID AND m.meta_key = '_price' WHERE v.post_parent = %d AND v.post_status = 'publish'";
	$out = " AND v.ID NOT IN ( SELECT tr.object_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt USING ( term_taxonomy_id ) INNER JOIN {$wpdb->terms} t USING ( term_id ) WHERE tt.taxonomy = 'product_visibility' AND t.slug = 'outofstock' )";
	$all = $wpdb->get_col( $wpdb->prepare( $sql . ' ORDER BY 1', $pid ) );
	$see = 'yes' === $hide ? $wpdb->get_col( $wpdb->prepare( $sql . $out . ' ORDER BY 1', $pid ) ) : $all;
	$see = $see ? $see : $all;
	return implode( ',', $see ) . '|' . (float) reset( $see ) . '/' . (float) end( $see );
};
$state = function ( $pid ) use ( $wpdb ) {
	$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_price' ORDER BY meta_id", $pid ) );
	$look = $wpdb->get_row( $wpdb->prepare( "SELECT min_price, max_price FROM {$wpdb->wc_product_meta_lookup} WHERE product_id = %d", $pid ) );
	return implode( ',', $rows ) . '|' . (float) $look->min_price . '/' . (float) $look->max_price;
};

$wipe = function () use ( &$made, &$orders ) {
	wp_cache_flush();
	foreach ( $orders as $oid ) {
		$o = wc_get_order( $oid );
		if ( $o ) {
			$o->delete( true );
		}
	}
	foreach ( $made as $pid ) {
		foreach ( get_posts( array( 'post_parent' => $pid, 'post_type' => 'product_variation', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $vid ) {
			wp_delete_post( $vid, true );
		}
		wp_delete_post( $pid, true );
	}
	$made   = array();
	$orders = array();
	dox_pos_stock_dirty( 0, true );
};

$old_hide = get_option( 'woocommerce_hide_out_of_stock_items' );
$mode     = Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'clásico';
$bad      = 0;
$looks    = 0;
$odd      = 0; // Respuestas que no son ni venta hecha ni "ya no quedan".
try {
	foreach ( array( 'no', 'yes' ) as $hide ) {
		if ( '' !== $only_hide && $only_hide !== $hide ) {
			continue;
		}
		update_option( 'woocommerce_hide_out_of_stock_items', $hide );
		foreach ( $types as $type => $label ) {
			if ( '' !== $only_type && $only_type !== $type ) {
				continue;
			}
			$fails = array();
			$sold  = 0;
			for ( $n = 1; $n <= $rounds; $n++ ) {
				list( $pid, $ids ) = $make( $type );
				$live              = array(); // Pedidos sin cancelar.
				$buy               = fn( $k ) => array_map( fn( $i ) => array( '/orders', array( 'lines' => array( array( 'id' => $ids[ $i % 3 ], 'qty' => 1 ) ), 'payment' => 'efectivo', 'ref' => wp_generate_uuid4() ) ), range( 0, $k - 1 ) );
				$undo              = fn( $list ) => array_map( fn( $oid ) => array( "/orders/{$oid}/cancel", new stdClass() ), $list );
				$run               = function ( $reqs, $step ) use ( $send, $state, $want, $pid, $hide, $n, &$live, &$orders, &$fails, &$looks, &$sold, &$odd ) {
					foreach ( $send( $reqs ) as $i => $res ) {
						$oid = (int) ( $res[1]['order']['id'] ?? 0 );
						if ( '/orders' === $reqs[ $i ][0] && 200 === $res[0] && $oid ) {
							$live[]   = $oid;
							$orders[] = $oid;
							++$sold;
						} elseif ( 200 === $res[0] ) {
							$live = array_values( array_diff( $live, array( (int) explode( '/', $reqs[ $i ][0] )[2] ) ) );
						} elseif ( $res[0] >= 500 || 0 === $res[0] ) {
							++$odd;
						}
					}
					++$looks;
					for ( $i = 0; $i < 4; $i++ ) { // Lo que queda mal, queda: se le da tiempo a lo que siga en segundo plano.
						$got = $state( $pid );
						$exp = $want( $pid, $hide );
						if ( $got === $exp ) {
							return;
						}
						usleep( 400000 );
					}
					$fails[] = "ronda {$n}, {$step}: {$got}, se esperaba {$exp}";
				};
				$run( $buy( 6 ), '6 ventas' );
				$run( $undo( $live ), 'sus cancelaciones' );
				$run( $buy( 3 ), '3 ventas' );
				$run( array_merge( $buy( 6 ), $undo( $live ) ), '6 ventas y 3 cancelaciones' );
				$wipe();
			}
			$bad += count( $fails );
			echo $fails ? '  [FAIL] ' : '  [OK]   ', "{$mode}, ocultar agotados {$hide}, {$label}: {$rounds} rondas, {$sold} ventas, ", count( $fails ), " precios mal\n";
			foreach ( array_slice( $fails, 0, 6 ) as $f ) {
				echo "         {$f}\n";
			}
		}
	}
} finally {
	$wipe();
	update_option( 'woocommerce_hide_out_of_stock_items', $old_hide );
	WP_Session_Tokens::get_instance( 1 )->destroy( $token );
}

echo "\n{$looks} comprobaciones, {$bad} mal", $odd ? ", {$odd} respuestas con error del servidor" : '', "\n";
