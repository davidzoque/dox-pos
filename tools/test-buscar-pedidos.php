<?php
/**
 * Prueba de la búsqueda de Pedidos: el nombre y el apellido juntos encuentran las ventas hechas en la caja, las nuevas
 * y las que ya estaban guardadas con el índice de direcciones de WooCommerce en blanco. Fuera del zip.
 *
 *     wp eval-file tools/test-buscar-pedidos.php
 *
 * SOLO en una tienda local de pruebas: crea un producto y pedidos y al terminar los borra. Correrla con los pedidos en
 * su tabla (HPOS) y sin ella.
 *
 * @package DoxPos
 */

if ( ! defined( 'WP_CLI' ) || ! in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'localhost', '127.0.0.1' ), true ) ) {
	exit( "Solo en una tienda local.\n" );
}

global $wpdb;
wp_set_current_user( 1 );
$hpos   = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
$fails  = 0;
$orders = array();
$assert = function ( $name, $cond, $detail = '' ) use ( &$fails ) {
	$fails += $cond ? 0 : 1;
	echo ( $cond ? '  [OK]   ' : '  [FAIL] ' ) . $name . ( $cond ? '' : ' -> ' . wp_json_encode( $detail, JSON_UNESCAPED_UNICODE ) ) . "\n";
};
echo 'WooCommerce ' . WC()->version . ', HPOS ' . ( $hpos ? 'on' : 'off' ) . "\n";

$p = new WC_Product_Simple();
$p->set_name( 'Buscar pedidos' );
$p->set_regular_price( '10' );
$p->set_status( 'publish' );
$p->save();
$sell  = function ( $name ) use ( $p, &$orders ) {
	$r = dox_pos_create_order(
		array(
			'ref'      => wp_generate_uuid4(),
			'lines'    => array( array( 'id' => $p->get_id(), 'qty' => 1 ) ),
			'payment'  => 'efectivo',
			'customer' => array( 'name' => $name, 'phone' => '300' . wp_rand( 1000000, 9999999 ), 'address' => 'Calle Quimera 77' ),
		),
		false
	);
	if ( is_wp_error( $r ) ) {
		throw new Exception( $r->get_error_message() );
	}
	$orders[] = (int) $r['order']['id'];
	return end( $orders );
};
$index = fn( $id ) => (string) ( $hpos
	? $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->prefix}wc_orders_meta WHERE order_id = %d AND meta_key = '_billing_address_index'", $id ) )
	: get_post_meta( $id, '_billing_address_index', true ) );
$found = fn( $q, $id ) => in_array( $id, dox_pos_search_order_ids( $q ), true ) && in_array( $id, wp_list_pluck( dox_pos_list_orders( 80, $q ), 'id' ), true );

try {
	$new = $sell( 'Zulema Pradoqui Iriarte' );
	$assert( 'a new sale has its name in the index of WooCommerce', str_contains( $index( $new ), 'Zulema Pradoqui Iriarte' ), $index( $new ) );
	$o = wc_get_order( $new );
	$assert( 'and its address, for billing and shipping', array( 'Zulema', 'Pradoqui Iriarte', 'Calle Quimera 77', 'Zulema', 'Calle Quimera 77' ) === array( $o->get_billing_first_name(), $o->get_billing_last_name(), $o->get_billing_address_1(), $o->get_shipping_first_name(), $o->get_shipping_address_1() ), $o->get_address() );

	$old = $sell( 'Zulema Pradoqui Iriarte' ); // Como quedaba antes de la 0.75.0.
	if ( $hpos ) {
		$wpdb->update( $wpdb->prefix . 'wc_orders_meta', array( 'meta_value' => '         ' ), array( 'order_id' => $old, 'meta_key' => '_billing_address_index' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		$wpdb->update( $wpdb->prefix . 'wc_orders_meta', array( 'meta_value' => '         ' ), array( 'order_id' => $old, 'meta_key' => '_shipping_address_index' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
	} else {
		update_post_meta( $old, '_billing_address_index', '         ' );
		update_post_meta( $old, '_shipping_address_index', '         ' );
	}
	wp_cache_flush();
	$other = $sell( 'Zulema Quintanar' );
	foreach ( array( 'Zulema Pradoqui', 'zulema pradoqui', '  Zulema   Pradoqui ', 'lema prado', 'Zulema Pradoqui Iriarte' ) as $q ) {
		$assert( "\"$q\" finds both, and not another Zulema", $found( $q, $new ) && $found( $q, $old ) && ! $found( $q, $other ), array( $new, $old, $other, dox_pos_search_order_ids( $q ) ) );
	}
	foreach ( array( 'Zulema' => true, 'Pradoqui' => false ) as $q => $all ) {
		$assert( "\"$q\" on its own too", $found( $q, $new ) && $found( $q, $old ) && $all === $found( $q, $other ), dox_pos_search_order_ids( $q ) );
	}
	$assert( 'a % is not a wildcard', ! $found( 'Zulema %', $new ) );
	$assert( 'nor does a name that is not there find anything', array() === dox_pos_search_order_ids( 'Zulema Xilofonista' ) );
} catch ( Throwable $e ) {
	$assert( 'no errors', false, $e->getMessage() );
} finally {
	foreach ( $orders as $id ) {
		$o = wc_get_order( $id );
		if ( $o ) {
			$o->delete( true );
		}
	}
	$p->delete( true );
}
echo $fails ? "FAILED: $fails\n" : "ALL OK\n";
