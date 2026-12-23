<?php
/**
 * Que una venta no se quede sin descontar. Con muchas ventas a la vez del mismo producto, la base de datos puede
 * rechazar el UPDATE con el que WooCommerce cambia las existencias (interbloqueo, espera agotada o conflicto de
 * lectura) y WooCommerce no mira el resultado: la venta sale bien y la unidad no se descuenta. Aquí esa consulta
 * se ejecuta con hasta tres intentos y, si entra, a WooCommerce se le devuelve una que no hace nada.
 *
 * Y si no entra de ninguna manera, que lo demás diga la verdad: el estado del producto sale de las unidades que
 * quedaron, y la línea del pedido no figura como descontada (cancelarlo sumaría una unidad que nunca se restó).
 *
 * Solo se reintenta cuando no hay una transacción abierta: dentro de una, un interbloqueo la deshace entera y
 * repetir solo el UPDATE dejaría perdido lo anterior.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'woocommerce_update_product_stock_query', 'dox_pos_stock_query', PHP_INT_MAX, 3 ); // Al final: se ejecuta lo que hayan dejado los demás.

/**
 * @param string $sql        La consulta de WooCommerce, ya preparada.
 * @param int    $product_id El producto o la variación que lleva las existencias.
 * @param mixed  $new_stock  Las existencias que WooCommerce calcula que quedarán.
 * @return string La misma consulta, o 'DO 0' si aquí ya se ejecutó o no se debe ejecutar.
 */
function dox_pos_stock_query( $sql, $product_id, $new_stock = null ) {
	global $wpdb;
	$id = (int) $product_id;
	unset( $GLOBALS['dox_pos_stock_lost'][ $id ] );
	// Otro plugin la quitó o la cambió por otra cosa, o la base no es MySQL ni MariaDB (SQLite): no se toca.
	if ( ! is_string( $sql ) || ! preg_match( '/^\s*UPDATE\s/i', $sql ) || ! $wpdb->dbh instanceof mysqli ) {
		return $sql;
	}
	// Un producto puede controlar existencias sin tener número (_stock en NULL): NULL + 7 sigue siendo NULL y la base
	// no da error. Se suma o se resta desde 0, que es de donde parte WooCommerce al calcular lo que queda.
	$sql = preg_replace( '/\bSET\s+meta_value\s*=\s*meta_value\s*(?=[+-])/i', 'SET meta_value = COALESCE( meta_value, 0 ) ', $sql, 1 );
	// Lo de antes se leyó hace un momento y otro cambio pudo entrar en medio (dos pedidos que se cancelan a la vez): la
	// diferencia saldría de más en las tallas de la misma bolsa y en el kardex. Es justo lo que esta consulta suma o resta.
	if ( is_numeric( $new_stock ) && preg_match( '/\bSET\s+meta_value\s*=\s*COALESCE\( meta_value, 0 \)\s*([+-])\s*([\d.]+)\s+WHERE\b/i', $sql, $m ) ) {
		$before = (float) $new_stock - (float) ( $m[1] . $m[2] );
		foreach ( array( 'dox_pos_stock_before', 'dox_pos_pool_before' ) as $k ) {
			if ( isset( $GLOBALS[ $k ][ $id ] ) ) {
				$GLOBALS[ $k ][ $id ] = (int) $before;
			}
		}
	}
	return dox_pos_stock_run( $sql, $id ) ? 'DO 0' : $sql;
}

/**
 * Ejecuta un cambio de existencias con sus reintentos. Si la base lo rechaza hasta el final, queda apuntado como
 * perdido (dox_pos_stock_lost) y en el registro de WooCommerce.
 *
 * @param string $sql La consulta.
 * @param int    $id  El producto o la variación que lleva las existencias.
 * @return bool False si dio otro error, y le toca a WooCommerce ejecutarla como siempre.
 */
function dox_pos_stock_run( $sql, $id ) {
	global $wpdb;
	// Ya se perdió una consulta en la transacción de una entrada: lo demás no se escribe, porque se va a deshacer
	// y, si el interbloqueo ya la tumbó, quedaría suelto.
	dox_pos_stock_tx_check();
	if ( ! empty( $GLOBALS['dox_pos_stock_tx']['lost'] ) ) {
		$GLOBALS['dox_pos_stock_lost'][ $id ] = true;
		return true;
	}
	$start    = microtime( true );
	$waits    = 0; // Las veces que se agotó la espera (1205).
	$tries    = dox_pos_db_in_transaction() ? 1 : 3; // Se pregunta antes: después de un interbloqueo ya no hay transacción.
	$suppress = $wpdb->suppress_errors( true ); // Un intento que se repite no es un error de la tienda.
	try {
		for ( $try = 1; ; $try++ ) {
			if ( false !== $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				return true;
			}
			$errno = $wpdb->dbh instanceof mysqli ? mysqli_errno( $wpdb->dbh ) : 0; // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- wpdb no da el número del error.
			$error = (string) $wpdb->last_error;
			if ( ! in_array( $errno, array( 1020, 1205, 1213 ), true ) ) {
				dox_pos_stock_tx_check();
				if ( ! empty( $GLOBALS['dox_pos_stock_tx']['lost'] ) ) { // No llegó a ejecutarse: la transacción ya estaba deshecha.
					$GLOBALS['dox_pos_stock_lost'][ $id ] = true;
					return true;
				}
				return false; // Otro error: WooCommerce la ejecuta como siempre y queda en el registro.
			}
			// Un interbloqueo responde al instante; una espera agotada ya tardó lo suyo (50 s de fábrica): se repite una
			// sola vez, y nada se repite si esto ya va para largo, que la venta tiene a alguien esperando.
			$waits += 1205 === $errno ? 1 : 0;
			if ( $try >= $tries || $waits > 1 || microtime( true ) - $start >= 20 ) {
				break;
			}
			usleep( wp_rand( 20000, 60000 ) * $try ); // Un respiro distinto para cada venta, que no choquen otra vez.
		}
	} finally {
		$wpdb->suppress_errors( $suppress );
	}
	$GLOBALS['dox_pos_stock_lost'][ $id ] = true;
	if ( isset( $GLOBALS['dox_pos_stock_tx'] ) ) {
		$GLOBALS['dox_pos_stock_tx']['lost'] = true;
	}
	if ( function_exists( 'wc_get_logger' ) ) {
		$order = (int) ( $GLOBALS['dox_pos_stock_order']['ref_id'] ?? 0 );
		wc_get_logger()->error(
			sprintf(
				'Stock was NOT updated for product #%1$d%2$s after %3$d attempt(s). Database error %4$d: %5$s. Query: %6$s',
				$id,
				$order ? ' (order #' . $order . ')' : '',
				$try,
				$errno,
				$error,
				$sql
			),
			array( 'source' => 'dox-pos-stock' )
		);
	}
	return true; // Sin otro intento a escondidas de WooCommerce: lo que dice el registro es lo que quedó.
}

/**
 * ¿El último cambio de existencias de este producto no llegó a la base? El kardex y las bolsas no lo cuentan.
 *
 * @param int $product_id Producto o variación.
 * @return bool
 */
function dox_pos_stock_lost( $product_id ) {
	return ! empty( $GLOBALS['dox_pos_stock_lost'][ (int) $product_id ] );
}

add_action( 'woocommerce_product_before_set_stock', 'dox_pos_stock_lost_reset', 1 );
add_action( 'woocommerce_variation_before_set_stock', 'dox_pos_stock_lost_reset', 1 );
/**
 * Empieza otro cambio: lo que se perdió antes ya no cuenta. Guardar un producto con su número escrito no pasa por la
 * consulta de arriba y, sin esto, el kardex y la bolsa lo tomarían también por perdido.
 *
 * @param WC_Product $product Producto o variación.
 */
function dox_pos_stock_lost_reset( $product ) {
	if ( $product instanceof WC_Product ) {
		unset( $GLOBALS['dox_pos_stock_lost'][ (int) $product->get_id() ] );
	}
}

add_action( 'woocommerce_product_set_stock', 'dox_pos_stock_lost_status', 20 );
add_action( 'woocommerce_variation_set_stock', 'dox_pos_stock_lost_status', 20 );
/**
 * WooCommerce guarda el producto con las unidades que creyó dejar, y con ellas su estado: si el cambio no llegó a la
 * base, quedaría disponible con 0 o agotado con 1. En una entrada se espera a que se deshaga (includes/entries.php).
 *
 * @param WC_Product $product Producto o variación.
 */
function dox_pos_stock_lost_status( $product ) {
	if ( $product instanceof WC_Product && ! isset( $GLOBALS['dox_pos_stock_tx'] ) && dox_pos_stock_lost( $product->get_id() ) ) {
		dox_pos_stock_recheck_status( array( (int) $product->get_id() ) );
	}
}

/**
 * Pone el estado (disponible, agotado) que corresponde a las unidades que hay en la base.
 *
 * @param int[] $ids Productos y variaciones; el padre, después de sus tallas, que de ellas puede salir el suyo.
 */
function dox_pos_stock_recheck_status( $ids ) {
	foreach ( $ids as $id ) {
		clean_post_cache( $id );
		$p = wc_get_product( $id );
		if ( $p ) {
			$p->validate_props(); // Lo mismo que hace WooCommerce al guardar.
			if ( $p->get_changes() ) {
				$p->save();
			}
		}
	}
}

add_action( 'woocommerce_reduce_order_item_stock', 'dox_pos_stock_lost_item', 5, 3 ); // Antes de que salgan las prendas reales (includes/real-sizes.php).
/**
 * WooCommerce marca la línea del pedido como descontada aunque la base haya rechazado el cambio. Sin la marca,
 * cancelar no devuelve lo que nunca salió, y si después el pedido vuelve a descontar, esa línea descuenta una vez.
 * Mientras el pedido siga como descontado no se intenta de nuevo: la nota dice qué ajustar.
 *
 * @param WC_Order_Item_Product $item   Línea.
 * @param array                 $change {product, from, to}.
 * @param WC_Order              $order  Pedido.
 */
function dox_pos_stock_lost_item( $item, $change, $order ) {
	$product = $change['product'] ?? null;
	if ( ! $product instanceof WC_Product || ! dox_pos_stock_lost( $product->get_stock_managed_by_id() ) ) {
		return;
	}
	$qty = $item->get_meta( '_reduced_stock', true );
	$item->delete_meta_data( '_reduced_stock' );
	$item->save();
	/* translators: 1: product, 2: units */
	$order->add_order_note( sprintf( __( 'The stock of %1$s was NOT reduced (quantity: %2$s) because the database was busy. Adjust it by hand. Cancelling this order will not add it back.', 'dox-pos' ), dox_pos_item_name( $product ), $qty ) );
}

add_action( 'woocommerce_restore_order_item_stock', 'dox_pos_stock_lost_return', 5, 4 ); // Antes de que vuelvan las prendas reales (includes/real-sizes.php).
/**
 * Lo mismo al devolver: WooCommerce quita la marca de descontada aunque la base haya rechazado el cambio, y la unidad
 * se quedaría fuera sin que nadie lo sepa. Con la marca puesta, restaurar el pedido no la descuenta otra vez, y volver a
 * cancelarlo la devuelve.
 *
 * @param WC_Order_Item_Product $item      Línea.
 * @param int                   $new_stock Las existencias que WooCommerce creyó dejar.
 * @param int                   $old_stock Las de antes.
 * @param WC_Order              $order     Pedido.
 */
function dox_pos_stock_lost_return( $item, $new_stock, $old_stock, $order ) {
	$product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
	if ( ! $product || ! dox_pos_stock_lost( $product->get_stock_managed_by_id() ) ) {
		return;
	}
	$qty = $new_stock - $old_stock;
	$item->update_meta_data( '_reduced_stock', $qty );
	$item->save();
	$name = dox_pos_item_name( $product );
	if ( $order->has_status( 'cancelled' ) ) {
		/* translators: 1: product, 2: units */
		$note = sprintf( __( 'The stock of %1$s did NOT go back (quantity: %2$s) because the database was busy. To put it back, restore this order from the register and cancel it again. Do not adjust it by hand.', 'dox-pos' ), $name, $qty );
	} else {
		/* translators: 1: product, 2: units */
		$note = sprintf( __( 'The stock of %1$s did NOT go back (quantity: %2$s) because the database was busy. If the order goes ahead, leave it as it is: it will not be taken again.', 'dox-pos' ), $name, $qty );
	}
	$order->add_order_note( $note );
}

/**
 * Lo que se le dice a quien acaba de cancelar si alguna unidad no volvió.
 *
 * @param int $order_id Pedido.
 * @return string '' si volvió todo.
 */
function dox_pos_stock_return_warning( $order_id ) {
	$order = wc_get_order( (int) $order_id );
	foreach ( $order ? $order->get_items() : array() as $item ) {
		$p = (float) $item->get_meta( '_reduced_stock' ) > 0 ? $item->get_product() : null;
		if ( $p && $p->managing_stock() ) {
			/* translators: %s: product */
			return sprintf( __( 'Order cancelled, but the stock of %s did not go back because the database was busy. Restore the order and cancel it again.', 'dox-pos' ), dox_pos_item_name( $p ) );
		}
	}
	return '';
}

/**
 * ¿Sigue en pie la transacción de la entrada que se está guardando? La base puede deshacerla entera por un choque en
 * cualquier tabla que toque (con innodb_snapshot_isolation, de fábrica desde MariaDB 11.6, basta que otra petición haya
 * cambiado la misma fila de opciones: error 1020), y WordPress sigue como si nada.
 */
function dox_pos_stock_tx_check() {
	if ( ! empty( $GLOBALS['dox_pos_stock_tx']['own'] ) && ! $GLOBALS['dox_pos_stock_tx']['lost'] && ! dox_pos_db_in_transaction() ) {
		$GLOBALS['dox_pos_stock_tx']['lost'] = true;
	}
}

/**
 * Filtro query mientras se guarda una entrada (includes/entries.php): si su transacción se perdió, nada más se escribe,
 * porque quedaría suelto y no se podría deshacer.
 *
 * @param string $sql La consulta.
 * @return string La misma, o '' para que no se ejecute.
 */
function dox_pos_stock_tx_guard( $sql ) {
	if ( empty( $GLOBALS['dox_pos_stock_tx']['own'] ) || ! preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE|START\s+TRANSACTION|BEGIN|COMMIT)\b/i', (string) $sql, $m ) ) {
		return $sql;
	}
	dox_pos_stock_tx_check();
	if ( $GLOBALS['dox_pos_stock_tx']['lost'] ) {
		return '';
	}
	if ( ! in_array( strtoupper( $m[1] ), array( 'INSERT', 'UPDATE', 'DELETE', 'REPLACE' ), true ) ) {
		$GLOBALS['dox_pos_stock_tx']['own'] = false; // Otro plugin abre o cierra la suya y con eso confirma esta: ya no hay qué vigilar.
	}
	return $sql;
}

/**
 * ¿Hay una transacción abierta, sea de quien sea? Un punto de guardado fuera de una transacción se olvida al
 * instante, así que soltarlo falla. Sirve igual en MySQL y MariaDB y no pide permisos.
 *
 * @return bool
 */
function dox_pos_db_in_transaction() {
	global $wpdb;
	// Directo a la conexión: se pregunta también desde el filtro query, a mitad de otra consulta de $wpdb.
	// phpcs:disable WordPress.DB.RestrictedFunctions.mysql_mysqli_query
	return $wpdb->dbh instanceof mysqli && mysqli_query( $wpdb->dbh, 'SAVEPOINT dox_pos_probe' ) && mysqli_query( $wpdb->dbh, 'RELEASE SAVEPOINT dox_pos_probe' );
	// phpcs:enable
}
