<?php
/**
 * Que una venta no se quede sin descontar. Con muchas ventas a la vez del mismo producto, la base de datos puede
 * rechazar el UPDATE con el que WooCommerce cambia las existencias (interbloqueo, espera agotada o conflicto de
 * lectura) y WooCommerce no mira el resultado: la venta sale bien y la unidad no se descuenta. Aquí esa consulta
 * se ejecuta con hasta tres intentos y, si entra, a WooCommerce se le devuelve una que no hace nada.
 *
 * Solo se reintenta cuando no hay una transacción abierta: dentro de una, un interbloqueo la deshace entera y
 * repetir solo el UPDATE dejaría perdido lo anterior.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_filter( 'woocommerce_update_product_stock_query', 'dox_pos_stock_query', PHP_INT_MAX, 2 ); // Al final: se ejecuta lo que hayan dejado los demás.

/**
 * @param string $sql        La consulta de WooCommerce, ya preparada.
 * @param int    $product_id El producto o la variación que lleva las existencias.
 * @return string La misma consulta, o 'DO 0' si aquí ya se ejecutó o no se debe ejecutar.
 */
function dox_pos_stock_query( $sql, $product_id ) {
	global $wpdb;
	// Otro plugin la quitó o la cambió por otra cosa, o la base no es MySQL ni MariaDB (SQLite): no se toca.
	if ( ! is_string( $sql ) || ! preg_match( '/^\s*UPDATE\s/i', $sql ) || ! $wpdb->dbh instanceof mysqli ) {
		return $sql;
	}
	$id = (int) $product_id;
	unset( $GLOBALS['dox_pos_stock_lost'][ $id ] );
	// Ya se perdió una consulta en la transacción de una entrada: lo demás no se escribe, porque se va a deshacer
	// y, si el interbloqueo ya la tumbó, quedaría suelto.
	if ( ! empty( $GLOBALS['dox_pos_stock_tx']['lost'] ) ) {
		$GLOBALS['dox_pos_stock_lost'][ $id ] = true;
		return 'DO 0';
	}
	$tries    = dox_pos_db_in_transaction() ? 1 : 3; // Se pregunta antes: después de un interbloqueo ya no hay transacción.
	$suppress = $wpdb->suppress_errors( true ); // Un intento que se repite no es un error de la tienda.
	try {
		for ( $try = 1; $try <= $tries; $try++ ) {
			if ( false !== $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				return 'DO 0';
			}
			$errno = $wpdb->dbh instanceof mysqli ? mysqli_errno( $wpdb->dbh ) : 0; // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_errno -- wpdb no da el número del error.
			$error = (string) $wpdb->last_error;
			if ( ! in_array( $errno, array( 1020, 1205, 1213 ), true ) ) {
				return $sql; // Otro error: WooCommerce la ejecuta como siempre y queda en el registro.
			}
			if ( $try < $tries ) {
				usleep( wp_rand( 20000, 60000 ) * $try ); // Un respiro distinto para cada venta, que no choquen otra vez.
			}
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
				$tries,
				$errno,
				$error,
				$sql
			),
			array( 'source' => 'dox-pos-stock' )
		);
	}
	return 'DO 0'; // Sin un cuarto intento a escondidas: lo que dice el registro es lo que quedó.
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

/**
 * ¿Hay una transacción abierta, sea de quien sea? Un punto de guardado fuera de una transacción se olvida al
 * instante, así que soltarlo falla. Sirve igual en MySQL y MariaDB y no pide permisos.
 *
 * @return bool
 */
function dox_pos_db_in_transaction() {
	global $wpdb;
	$suppress = $wpdb->suppress_errors( true );
	$wpdb->query( 'SAVEPOINT dox_pos_probe' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$open = false !== $wpdb->query( 'RELEASE SAVEPOINT dox_pos_probe' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->suppress_errors( $suppress );
	return $open;
}
