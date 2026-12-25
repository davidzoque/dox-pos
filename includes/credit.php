<?php
/**
 * El saldo a favor de la clienta: plata suya que la tienda guarda para que la use después. Sale de
 * dos sitios, un abono (un diseño por encargo que se va pagando por partes) o un cambio (devuelve
 * prendas y lo que valen, menos el cargo por cambio de la tienda, le queda para otra compra), y se
 * gasta pagando con él una venta, entero o en parte.
 *
 * La regla de cuentas: una venta cuenta cuando entra la plata. El abono es un pedido pagado con su
 * forma de pago y suma ese día; pagar con saldo es una línea negativa del pedido ("Saldo a favor"),
 * así que el total de esa venta ya es solo lo que entró de nuevo y no se cuenta dos veces; y el
 * cambio no resta nada (la plata entró y no salió): las prendas vuelven al inventario con un
 * reembolso de WooCommerce por 0 y lo que valen pasa al saldo.
 *
 * La clienta se reconoce por el teléfono, con el indicativo del país (3001234567 y +57 300 123 4567
 * son la misma). No se crean usuarios de WordPress.
 *
 * Cada peso queda en una tabla de movimientos que no se borra: el saldo es su suma. Un error se
 * corrige con un ajuste (solo quien administra la tienda).
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* =====================================================================
 * La tabla
 * ===================================================================== */

/**
 * La tabla de los movimientos del saldo. Como la de los turnos: se crea aparte con su propia versión,
 * para que aparezca también al subir el archivo sin pasar por la activación.
 *
 * kind: deposit (abono), return (cambio o devolución), use (pagó con saldo), restore (volvió el saldo
 * de un pedido anulado o devuelto), reversal (se anuló un abono), to_money (saldo de devolución pasado a dinero),
 * adjust (ajuste a mano).
 */
const DOX_POS_CREDIT_DB = '3';
add_action( 'init', 'dox_pos_credit_maybe_install', 21 );
function dox_pos_credit_maybe_install() {
	if ( get_option( 'dox_pos_credit_db' ) === DOX_POS_CREDIT_DB ) {
		return;
	}
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table   = $wpdb->prefix . 'dox_pos_credit';
	$charset = $wpdb->get_charset_collate();
	dbDelta(
		"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			phone varchar(32) NOT NULL,
			name varchar(190) NOT NULL DEFAULT '',
			currency varchar(10) NOT NULL DEFAULT '',
			amount decimal(19,4) NOT NULL DEFAULT 0,
			kind varchar(16) NOT NULL DEFAULT '',
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			note varchar(255) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_name varchar(190) NOT NULL DEFAULT '',
			created datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY phone (phone),
			KEY phone_currency (phone,currency,id),
			KEY order_id (order_id),
			KEY created (created)
		) {$charset};"
	);
	// La versión se apunta solo si la columna quedó (sin ella, las consultas siguen como antes).
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'currency' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'dox_pos_credit_db', DOX_POS_CREDIT_DB, true );
	}
}

/**
 * La parte de una consulta que separa el saldo por moneda. El saldo de siempre no lleva moneda (vacía);
 * un añadido (el Pro, con zonas de precios) apunta el de cada moneda aparte: un saldo en una moneda no
 * se gasta en otra. Sin la columna (aún sin actualizar la tabla) no se añade nada.
 *
 * @param string|null $currency La moneda, o null para la de la caja (dox_pos_credit_currency).
 * @return string Para poner tras un WHERE ... AND, ya preparada.
 */
function dox_pos_credit_scope( $currency = null ) {
	global $wpdb;
	if ( version_compare( (string) get_option( 'dox_pos_credit_db', '0' ), '2', '<' ) ) {
		return '';
	}
	$cur = null === $currency ? dox_pos_credit_currency() : strtoupper( (string) $currency );
	return $wpdb->prepare( ' AND currency = %s', $cur );
}

/**
 * Los decimales de un saldo: los de su moneda (vacía: la de la tienda, la del saldo de siempre).
 *
 * @param string $currency La moneda del saldo, como la apunta dox_pos_credit_currency().
 * @return int
 */
function dox_pos_credit_decimals( $currency ) {
	return dox_pos_decimals( '' !== (string) $currency ? (string) $currency : get_woocommerce_currency() );
}

function dox_pos_credit_table() {
	global $wpdb;
	return $wpdb->prefix . 'dox_pos_credit';
}

/* =====================================================================
 * La clienta: su teléfono
 * ===================================================================== */

/**
 * Un teléfono con el indicativo del país, solo cifras: 3001234567 pasa a 573001234567 en una tienda
 * de Colombia; +1 (305) 555-0100 queda 13055550100. Es la misma regla de los enlaces de WhatsApp.
 *
 * @param string $phone Como lo escribieron.
 * @return string
 */
function dox_pos_phone_international( $phone ) {
	$raw    = trim( (string) $phone );
	$digits = preg_replace( '/\D/', '', $raw );
	if ( 0 === strpos( $digits, '00' ) ) {
		return substr( $digits, 2 ); // 0057... es lo mismo que +57...
	}
	if ( 0 === strpos( $raw, '+' ) ) {
		return $digits;
	}
	$code = dox_pos_calling_code();
	if ( $code && '' !== $digits ) {
		// Ningún indicativo internacional empieza por 0: un 0 inicial suelto es prefijo nacional (ej. 07700 900123 en UK o 03055550100 en CO).
		if ( '0' === substr( $digits, 0, 1 ) ) {
			$base_cc  = function_exists( 'wc_get_base_location' ) ? strtoupper( (string) ( wc_get_base_location()['country'] ?? '' ) ) : '';
			$national = 'IT' === $base_cc ? $digits : ltrim( $digits, '0' );
			if ( '' !== $national && strlen( $national ) <= 11 ) {
				return $code . $national;
			}
		} elseif ( strlen( $digits ) <= 10 && 0 !== strpos( $digits, $code ) ) {
			$digits = $code . $digits;
		}
	}
	return $digits;
}

/**
 * La clave de la clienta en el saldo: su teléfono internacional, o vacío si no parece un teléfono.
 *
 * @param string $phone Como lo escribieron.
 * @return string
 */
function dox_pos_credit_key( $phone ) {
	$d = dox_pos_phone_international( $phone );
	return strlen( $d ) >= 7 && strlen( $d ) <= 20 ? $d : '';
}

/**
 * Un teléfono para enseñar: con el +.
 */
function dox_pos_credit_phone_label( $key ) {
	return '' === (string) $key ? '' : '+' . $key;
}

/* =====================================================================
 * El saldo y los movimientos
 * ===================================================================== */

/**
 * El saldo de una clienta, redondeado a los decimales de la tienda.
 *
 * @param string      $key      La clave (dox_pos_credit_key).
 * @param string|null $currency La moneda del saldo; null: la de la caja (de fábrica, un solo saldo por clienta).
 * @return float
 */
function dox_pos_credit_balance( $key, $currency = null ) {
	global $wpdb;
	if ( '' === (string) $key ) {
		return 0.0;
	}
	$sum = $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(amount) FROM %i WHERE phone = %s', dox_pos_credit_table(), $key ) . dox_pos_credit_scope( $currency ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
	return round( (float) $sum, dox_pos_credit_decimals( null === $currency ? dox_pos_credit_currency() : $currency ) );
}

/**
 * El nombre más reciente con que se apuntó una clienta.
 */
function dox_pos_credit_name( $key ) {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM %i WHERE phone = %s AND name <> '' ORDER BY id DESC LIMIT 1", dox_pos_credit_table(), $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Apunta un movimiento. Quien lo hace es el usuario de la sesión, o en el Mostrador quien atiende.
 *
 * @param string $key      La clienta.
 * @param string $name     Su nombre (puede ir vacío: se queda el último).
 * @param float  $amount   Con signo: positivo entra al saldo, negativo sale.
 * @param string $kind     deposit | return | use | restore | reversal | to_money | adjust.
 * @param int    $order_id El pedido, si lo hay.
 * @param string $note     El detalle.
 * @return int El id del movimiento (0 si no se pudo).
 */
function dox_pos_credit_insert( $key, $name, $amount, $kind, $order_id = 0, $note = '' ) {
	global $wpdb;
	$cur    = dox_pos_credit_currency( $order_id );
	$amount = round( (float) $amount, dox_pos_credit_decimals( $cur ) );
	if ( '' === (string) $key || 0.0 === $amount ) {
		return 0;
	}
	$user = function_exists( 'dox_pos_counter_actor' ) ? dox_pos_counter_actor() : wp_get_current_user();
	$row  = array(
		'phone'     => (string) $key,
		'name'      => mb_substr( sanitize_text_field( (string) $name ), 0, 190 ),
		'amount'    => $amount,
		'kind'      => (string) $kind,
		'order_id'  => (int) $order_id,
		'note'      => mb_substr( sanitize_text_field( (string) $note ), 0, 255 ),
		'user_id'   => $user ? (int) $user->ID : 0,
		'user_name' => $user ? mb_substr( (string) $user->display_name, 0, 190 ) : '',
		'created'   => current_time( 'mysql', true ),
	);
	$fmt  = array( '%s', '%s', '%f', '%s', '%d', '%s', '%d', '%s', '%s' );
	if ( '' !== $cur && version_compare( (string) get_option( 'dox_pos_credit_db', '0' ), '2', '>=' ) ) {
		$row['currency'] = $cur; // El saldo de una moneda que no es la de siempre.
		$fmt[]           = '%s';
	}
	$ok = $wpdb->insert( dox_pos_credit_table(), $row, $fmt ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $ok ) {
		do_action( 'dox_pos_credit_changed', (string) $key, $amount, (string) $kind, (int) $order_id );
	}
	return $ok ? (int) $wpdb->insert_id : 0;
}

/**
 * Contador de profundidad para hacer dox_pos_credit_lock() reentrante dentro de la misma petición PHP
 * (en MariaDB/MySQL un RELEASE_LOCK anidado soltaría el candado antes de tiempo).
 *
 * @return array<string,int>
 */
function &dox_pos_credit_lock_depth() {
	static $depth = array();
	return $depth;
}

/**
 * Un candado por clienta mientras se mira su saldo y se gasta: dos cajas a la vez con la misma
 * clienta verían las dos el saldo entero y lo gastarían dos veces.
 *
 * @param string $key La clienta.
 * @return bool Si se consiguió.
 */
function dox_pos_credit_lock( $key ) {
	global $wpdb;
	$key = (string) $key;
	if ( '' === $key ) {
		return true;
	}
	$depth = &dox_pos_credit_lock_depth();
	if ( ! empty( $depth[ $key ] ) ) {
		$depth[ $key ]++;
		return true;
	}
	$ok = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', 'dox_pos_credit_' . $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $ok ) {
		$depth[ $key ] = 1;
	}
	return $ok;
}

function dox_pos_credit_unlock( $key ) {
	global $wpdb;
	$key = (string) $key;
	if ( '' === $key ) {
		return;
	}
	$depth = &dox_pos_credit_lock_depth();
	if ( empty( $depth[ $key ] ) ) {
		return;
	}
	$depth[ $key ]--;
	if ( $depth[ $key ] <= 0 ) {
		unset( $depth[ $key ] );
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'dox_pos_credit_' . $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

/**
 * El texto de un tipo de movimiento.
 *
 * @param string     $kind   Tipo de movimiento.
 * @param float|null $amount Monto (opcional: distingue una compensación positiva de 'to_money').
 * @return string
 */
function dox_pos_credit_kind_label( $kind, $amount = null ) {
	if ( 'to_money' === $kind && null !== $amount && (float) $amount > 0 ) {
		return __( 'Store credit restored', 'dox-pos' );
	}
	$labels = array(
		'deposit'  => __( 'Deposit', 'dox-pos' ),
		'return'   => __( 'Return or exchange', 'dox-pos' ),
		'use'      => __( 'Used in a sale', 'dox-pos' ),
		'restore'  => __( 'Given back (order cancelled or returned)', 'dox-pos' ),
		'reversal' => __( 'Deposit cancelled', 'dox-pos' ),
		'to_money' => __( 'Given back in money', 'dox-pos' ),
		'adjust'   => __( 'Adjustment', 'dox-pos' ),
	);
	return $labels[ $kind ] ?? $kind;
}

/**
 * Historial rápido de un cliente por teléfono: cuántos pedidos anteriores tiene y los datos
 * de envío/identificación más recientes (compatible con almacenamiento clásico y HPOS).
 *
 * @param string $phone Teléfono tal como lo escribieron.
 * @param string $key   Clave normalizada con indicativo (dox_pos_credit_key).
 * @return array|null { orders_count, last_date, name, email, state, state_label, city, address, postcode, tax_id }
 */
function dox_pos_customer_by_phone( $phone, $key = '' ) {
	global $wpdb;
	$raw    = trim( (string) $phone );
	$digits = preg_replace( '/\D+/', '', $raw );
	$key    = '' !== $key ? $key : dox_pos_credit_key( $raw );
	if ( strlen( $digits ) < 7 && '' === $key ) {
		return null;
	}
	$exact = array_values( array_unique( array_filter( array( $raw, $digits, $key, '' !== $key ? '+' . $key : '' ) ) ) );
	$tail4 = strlen( $digits ) >= 4 ? substr( $digits, -4 ) : ( strlen( $key ) >= 4 ? substr( $key, -4 ) : '' );
	// REGEXP anclado al final por los últimos 4 dígitos: cubre cualquier separación (3-4-3, 3-3-2-2, espacios, guiones)
	// y nunca coincide con indicativos de país en medio del número (+57 30..., +1 305...).
	$regex = '';
	if ( 4 === strlen( $tail4 ) && ctype_digit( $tail4 ) ) {
		$d     = str_split( $tail4 );
		$regex = $d[0] . '[^0-9]*' . $d[1] . '[^0-9]*' . $d[2] . '[^0-9]*' . $d[3] . '[^0-9]*$';
	}
	$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

	$conds = array();
	$args  = array();
	$col   = $hpos ? 'a.phone' : 'pm.meta_value';
	if ( $exact ) {
		$conds[] = "{$col} IN (" . implode( ',', array_fill( 0, count( $exact ), '%s' ) ) . ')';
		$args    = array_merge( $args, $exact );
	}
	if ( '' !== $regex ) {
		$conds[] = "{$col} REGEXP %s";
		$args[]  = $regex;
	}
	if ( ! $conds ) {
		return null;
	}
	$where_phone = '(' . implode( ' OR ', $conds ) . ')';
	$exclude     = array( 'trash', 'auto-draft', 'draft', 'checkout-draft', 'wc-checkout-draft', 'cancelled', 'wc-cancelled', 'failed', 'wc-failed', 'refunded', 'wc-refunded' );
	$ex_marks    = implode( ',', array_fill( 0, count( $exclude ), '%s' ) );

	if ( $hpos ) {
		$otbl = $wpdb->prefix . 'wc_orders';
		$atbl = $wpdb->prefix . 'wc_order_addresses';
		$mtbl = $wpdb->prefix . 'wc_orders_meta';
		$sql  = "SELECT DISTINCT o.id AS id, a.phone AS phone
			FROM {$otbl} o
			INNER JOIN {$atbl} a ON a.order_id = o.id AND a.address_type = 'billing'
			WHERE o.type = 'shop_order'
				AND o.status NOT IN ({$ex_marks})
				AND NOT EXISTS (SELECT 1 FROM {$mtbl} lm WHERE lm.order_id = o.id AND lm.meta_key = '_dox_pos_layaway_of')
				AND {$where_phone}
			ORDER BY o.id DESC
			LIMIT 500";
	} else {
		$sql = "SELECT DISTINCT p.ID AS id, pm.meta_value AS phone
			FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_billing_phone'
			WHERE p.post_type = 'shop_order'
				AND p.post_status NOT IN ({$ex_marks})
				AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} lm WHERE lm.post_id = p.ID AND lm.meta_key = '_dox_pos_layaway_of')
				AND {$where_phone}
			ORDER BY p.ID DESC
			LIMIT 500";
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
	$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $exclude, $args ) ), ARRAY_A );
	if ( ! $rows ) {
		return null;
	}

	// Coincidencia estricta por clave internacional normalizada (nunca sufijos parciales de 7 dígitos que mezclen clientes).
	$matched = array();
	$seen    = array();
	foreach ( $rows as $r ) {
		$oid = (int) $r['id'];
		if ( ! $oid || isset( $seen[ $oid ] ) ) {
			continue;
		}
		$rphone  = (string) ( $r['phone'] ?? '' );
		$rkey    = dox_pos_credit_key( $rphone );
		$rdigits = preg_replace( '/\D+/', '', $rphone );
		$ok      = ( '' !== $key && '' !== $rkey && $rkey === $key )
			|| ( '' === $key && strlen( $digits ) >= 7 && $rdigits === $digits );
		if ( $ok ) {
			$seen[ $oid ] = true;
			$matched[]    = $oid;
		}
	}
	if ( ! $matched ) {
		return null;
	}

	$count       = count( $matched );
	$store_ctry  = function_exists( 'dox_pos_country' ) ? dox_pos_country() : '';
	$states_map  = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( $store_ctry ) : array();
	$tid_on      = function_exists( 'dox_pos_tax_id_settings' ) && dox_pos_tax_id_settings()['enabled'];
	$name        = '';
	$email       = '';
	$state       = '';
	$city        = '';
	$address     = '';
	$postcode    = '';
	$tax_id      = '';
	$last_date   = '';

	foreach ( array_slice( $matched, 0, 5 ) as $idx => $oid ) {
		$o = wc_get_order( $oid );
		if ( ! $o ) {
			continue;
		}
		if ( 0 === $idx && $o->get_date_created() ) {
			/* translators: PHP short date format */
			$last_date = wp_date( _x( 'M j, Y', 'short date format', 'dox-pos' ), $o->get_date_created()->getTimestamp() );
		}
		if ( '' === $name ) {
			$n = trim( $o->get_formatted_billing_full_name() );
			if ( '' === $n ) {
				$n = trim( $o->get_formatted_shipping_full_name() );
			}
			$name = $n;
		}
		if ( '' === $email ) {
			$email = sanitize_email( (string) $o->get_billing_email() ); // El correo del pedido más reciente que lo tenga.
		}
		if ( $tid_on && '' === $tax_id && function_exists( 'dox_pos_order_tax_id' ) ) {
			$tax_id = dox_pos_order_tax_id( $o );
		}
		if ( '' === $address && '' === $city && '' === $state ) {
			$has_ship = '' !== trim( (string) $o->get_shipping_address_1() ) || '' !== trim( (string) $o->get_shipping_city() ) || '' !== trim( (string) $o->get_shipping_state() );
			$octry    = $has_ship ? (string) $o->get_shipping_country() : (string) $o->get_billing_country();
			// No precargar direcciones de otro país en el formulario local (evita colisiones de códigos de estado como SC/MA).
			if ( '' !== $store_ctry && '' !== $octry && $octry !== $store_ctry ) {
				continue;
			}
			$ost    = $has_ship ? (string) $o->get_shipping_state() : (string) $o->get_billing_state();
			$ocity  = $has_ship ? (string) $o->get_shipping_city() : (string) $o->get_billing_city();
			$oaddr1 = $has_ship ? (string) $o->get_shipping_address_1() : (string) $o->get_billing_address_1();
			$oaddr2 = $has_ship ? (string) $o->get_shipping_address_2() : (string) $o->get_billing_address_2();
			$opost  = $has_ship ? (string) $o->get_shipping_postcode() : (string) $o->get_billing_postcode();
			$oaddr  = trim( trim( $oaddr1 ) . ( '' !== trim( $oaddr2 ) ? ', ' . trim( $oaddr2 ) : '' ) );
			$ocity  = trim( $ocity );
			$opost  = trim( $opost );
			if ( '' !== $oaddr || '' !== $ocity || '' !== $ost ) {
				$state    = $ost;
				$city     = $ocity;
				$address  = $oaddr;
				$postcode = $opost;
			}
		}
		if ( '' !== $name && '' !== $email && ( '' !== $address || '' !== $city ) && ( ! $tid_on || '' !== $tax_id ) ) {
			break;
		}
	}

	return array(
		'orders_count' => $count,
		'last_date'    => $last_date,
		'name'         => $name,
		'email'        => $email,
		'state'        => $state,
		'state_label'  => '' !== $state && isset( $states_map[ $state ] ) ? html_entity_decode( (string) $states_map[ $state ], ENT_QUOTES, 'UTF-8' ) : $state,
		'city'         => $city,
		'address'      => $address,
		'postcode'     => $postcode,
		'tax_id'       => $tax_id,
	);
}

/**
 * Lo que la caja necesita al escribir un teléfono: saldo a favor, nombre, documento y datos
 * de cliente recurrente (conteo de pedidos anteriores y última dirección).
 * Quien solo tiene rol Mostrador (caja_mostrador) no recibe dirección ni historial de pedidos.
 *
 * @param string $phone Como lo escribieron.
 * @return array{key:string,phone:string,name:string,balance:float,tax_id:string,customer:?array}
 */
function dox_pos_credit_lookup( $phone ) {
	$key          = dox_pos_credit_key( $phone );
	$counter_only = function_exists( 'dox_pos_is_counter_only' ) && dox_pos_is_counter_only();
	$cust         = $counter_only ? null : dox_pos_customer_by_phone( $phone, $key );
	$name         = '' !== $key ? dox_pos_credit_name( $key ) : '';
	if ( '' === $name && $cust && '' !== $cust['name'] ) {
		$name = $cust['name'];
	}
	$tax_id = $cust ? (string) $cust['tax_id'] : '';
	if ( $counter_only && '' !== $key && function_exists( 'dox_pos_tax_id_settings' ) && dox_pos_tax_id_settings()['enabled'] ) {
		// En Mostrador solo precargamos el documento (nunca nombre desde pedidos, ni dirección, ni historial).
		$min_cust = dox_pos_customer_by_phone( $phone, $key );
		if ( $min_cust ) {
			$tax_id = (string) $min_cust['tax_id'];
		}
	}
	$out = array(
		'key'      => $key,
		'phone'    => dox_pos_credit_phone_label( $key ),
		'name'     => $name,
		'balance'  => dox_pos_credit_balance( $key ),
		'tax_id'   => $tax_id,
		'customer' => $cust,
	);
	// Un añadido puede sumar 'others': el saldo en otras monedas, [ { currency, balance, label } ], solo para informar.
	return (array) apply_filters( 'dox_pos_credit_lookup', $out, $key );
}

/**
 * Los movimientos de una clienta, del más reciente al más viejo, con el saldo que quedó después de cada uno.
 *
 * @param string $key La clienta.
 * @return array
 */
function dox_pos_credit_history( $key ) {
	global $wpdb;
	$rows = '' === (string) $key ? array() : $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE phone = %s', dox_pos_credit_table(), $key ) . dox_pos_credit_scope() . ' ORDER BY id ASC' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
	$out  = array();
	$run  = 0.0;
	$dec  = dox_pos_credit_decimals( dox_pos_credit_currency() );
	/* translators: PHP date format: https://wordpress.org/documentation/article/customize-date-and-time-format/ */
	$fmt = _x( 'F j, Y G:i', 'date and time format with year', 'dox-pos' );
	foreach ( (array) $rows as $r ) {
		$run  += (float) $r->amount;
		$order = (int) $r->order_id ? wc_get_order( (int) $r->order_id ) : null;
		$out[] = array(
			'id'      => (int) $r->id,
			'date'    => wp_date( $fmt, strtotime( $r->created . ' UTC' ) ),
			'kind'    => (string) $r->kind,
			'label'   => dox_pos_credit_kind_label( $r->kind, (float) $r->amount ),
			'amount'  => round( (float) $r->amount, $dec ),
			'balance' => round( $run, $dec ),
			'note'    => (string) $r->note,
			'order'   => $order ? (int) $order->get_id() : 0,
			'number'  => $order ? (string) $order->get_order_number() : '',
			'user'    => (string) $r->user_name,
		);
	}
	return array_reverse( $out );
}

/**
 * Las clientas con movimientos de saldo: las que tienen saldo primero, por cuánto, y luego las
 * demás por su último movimiento. Con $q, las que coinciden por nombre o teléfono. Y lo que la
 * tienda debe en total: la suma de los saldos a favor.
 *
 * @param string $q    Lo escrito.
 * @param int    $page Página (de 50).
 * @return array
 */
function dox_pos_credit_customers( $q = '', $page = 1 ) {
	global $wpdb;
	$table = dox_pos_credit_table();
	$per   = 50;
	$page  = max( 1, (int) $page );
	$where = '';
	$args  = array( $table );
	$q     = trim( (string) $q );
	if ( '' !== $q ) {
		$digits = preg_replace( '/\D/', '', $q );
		$like   = '%' . $wpdb->esc_like( $q ) . '%';
		if ( strlen( $digits ) >= 3 ) {
			$where  = ' WHERE ( phone LIKE %s OR phone IN ( SELECT phone FROM %i WHERE name LIKE %s ) )';
			$args[] = '%' . $wpdb->esc_like( $digits ) . '%';
		} else {
			$where  = ' WHERE phone IN ( SELECT phone FROM %i WHERE name LIKE %s )';
		}
		$args[] = $table;
		$args[] = $like;
	}
	$scope  = dox_pos_credit_scope(); // El saldo de la moneda de la caja (de fábrica, sin separar).
	if ( '' !== $scope ) {
		$where = ( '' === $where ? ' WHERE 1=1' : $where ) . str_replace( '%', '%%', $scope );
	}
	$args[] = $per + 1;
	$args[] = ( $page - 1 ) * $per;
	$sql    = 'SELECT phone, SUM(amount) AS balance, MAX(id) AS last_id, MAX(created) AS last_at, COUNT(*) AS n FROM %i' . $where . ' GROUP BY phone ORDER BY ( SUM(amount) > 0 ) DESC, SUM(amount) DESC, MAX(id) DESC LIMIT %d OFFSET %d';
	$rows   = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
	$more   = count( (array) $rows ) > $per;
	$rows   = array_slice( (array) $rows, 0, $per );
	$dec    = dox_pos_credit_decimals( dox_pos_credit_currency() );
	$out    = array();
	/* translators: PHP date format: https://wordpress.org/documentation/article/customize-date-and-time-format/ */
	$fmt = _x( 'F j, Y', 'date format with year', 'dox-pos' );
	foreach ( $rows as $r ) {
		$out[] = array(
			'key'     => (string) $r->phone,
			'phone'   => dox_pos_credit_phone_label( $r->phone ),
			'name'    => dox_pos_credit_name( $r->phone ),
			'balance' => round( (float) $r->balance, $dec ),
			'last'    => wp_date( $fmt, strtotime( $r->last_at . ' UTC' ) ),
			'n'       => (int) $r->n,
		);
	}
	$owed = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(b) AS total, COUNT(*) AS n FROM ( SELECT SUM(amount) AS b FROM %i WHERE 1=1', $table ) . dox_pos_credit_scope() . ' GROUP BY phone HAVING SUM(amount) > 0.00001 ) t' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
	return array(
		'items' => $out,
		'more'  => $more,
		'page'  => $page,
		'owed'  => round( (float) ( $owed->total ?? 0 ), $dec ), // Lo que la tienda debe en saldo a favor.
		'owed_n' => (int) ( $owed->n ?? 0 ),
	);
}

/**
 * Un ajuste a mano, con su motivo: corrige un error o carga un saldo que se llevaba por fuera (en
 * una hoja de cálculo). Solo quien administra la tienda.
 *
 * @param string $phone  La clienta.
 * @param string $name   Su nombre.
 * @param mixed  $amount Con signo.
 * @param string $note   El motivo (obligatorio).
 * @return array|WP_Error El saldo nuevo y los movimientos.
 */
function dox_pos_credit_adjust( $phone, $name, $amount, $note ) {
	if ( ! dox_pos_actor_can( 'manage_woocommerce' ) ) {
		return new WP_Error( 'dox_pos_permiso', __( 'Only administrators and shop managers can adjust a balance.', 'dox-pos' ) );
	}
	$key = dox_pos_credit_key( $phone );
	if ( '' === $key ) {
		return new WP_Error( 'dox_pos_telefono', __( 'Write the customer’s phone number.', 'dox-pos' ) );
	}
	$raw    = trim( (string) $amount );
	$neg    = false !== strpos( $raw, '-' ) || false !== strpos( $raw, '−' );
	$amount = dox_pos_parse_money( str_replace( array( '-', '−' ), '', $raw ) );
	$amount = null === $amount ? 0.0 : round( abs( $amount ), dox_pos_credit_decimals( dox_pos_credit_currency() ) ) * ( $neg ? -1 : 1 );
	if ( 0.0 === $amount ) {
		return new WP_Error( 'dox_pos_importe', __( 'Write the amount.', 'dox-pos' ) );
	}
	$note = sanitize_text_field( (string) $note );
	if ( '' === $note ) {
		return new WP_Error( 'dox_pos_motivo', __( 'Write why: it stays in the history.', 'dox-pos' ) );
	}
	if ( ! dox_pos_credit_lock( $key ) ) {
		return new WP_Error( 'dox_pos_ocupado', __( 'That balance is being used on another device. Try again in a moment.', 'dox-pos' ) );
	}
	try {
		$balance = dox_pos_credit_balance( $key );
		if ( $amount < 0 && $balance + $amount < -0.00001 ) {
			/* translators: %s: balance */
			return new WP_Error( 'dox_pos_saldo', sprintf( __( 'The balance is %s: it cannot go below zero.', 'dox-pos' ), dox_pos_money( $balance ) ) );
		}
		if ( ! dox_pos_credit_insert( $key, '' !== trim( (string) $name ) ? $name : dox_pos_credit_name( $key ), $amount, 'adjust', 0, $note ) ) {
			return new WP_Error( 'dox_pos_no_guardado', __( 'It could not be saved. Try again.', 'dox-pos' ) );
		}
	} finally {
		dox_pos_credit_unlock( $key );
	}
	return dox_pos_credit_customer( $key );
}

/**
 * Una clienta con su saldo y sus movimientos, para el detalle de la caja.
 */
function dox_pos_credit_customer( $key ) {
	return array(
		'key'       => (string) $key,
		'phone'     => dox_pos_credit_phone_label( $key ),
		'name'      => dox_pos_credit_name( $key ),
		'balance'   => dox_pos_credit_balance( $key ),
		'movements' => dox_pos_credit_history( $key ),
		'message'   => dox_pos_credit_message_url( $key ),
	);
}

/* =====================================================================
 * El pedido: lo que el saldo deja en él
 * ===================================================================== */

/**
 * Qué es un cargo del pedido: el descuento (negativo, como siempre), el pago con saldo (negativo,
 * con _dox_pos_fee = credit) o un abono (positivo, con _dox_pos_fee = deposit).
 *
 * @param WC_Order_Item_Fee $fee El cargo.
 * @return string discount | credit | deposit | other.
 */
function dox_pos_fee_type( $fee ) {
	$t = (string) $fee->get_meta( '_dox_pos_fee', true, 'edit' );
	if ( in_array( $t, array( 'credit', 'deposit' ), true ) ) {
		return $t;
	}
	return (float) $fee->get_total() < 0 ? 'discount' : 'other';
}

/**
 * El descuento del pedido: sus cargos negativos que no son pago con saldo.
 */
function dox_pos_order_discount( $order ) {
	$d    = 0.0;
	$incl = $order->get_prices_include_tax();
	foreach ( $order->get_fees() as $fee ) {
		if ( 'discount' === dox_pos_fee_type( $fee ) ) {
			$d += -( (float) $fee->get_total() + ( $incl ? (float) $fee->get_total_tax() : 0.0 ) );
		}
	}
	return $d;
}

/**
 * Lo que se pagó con saldo a favor o abonos de apartado en el pedido (todos los cargos negativos _dox_pos_fee = credit).
 */
function dox_pos_order_credit_used( $order ) {
	$d = 0.0;
	foreach ( $order->get_fees() as $fee ) {
		if ( 'credit' === dox_pos_fee_type( $fee ) ) {
			$d += - (float) $fee->get_total();
		}
	}
	return $d;
}

/**
 * Lo que se pagó con saldo a favor propio de la clienta, sin contar los abonos de un apartado (_dox_pos_dep_order).
 * Sirve para distinguir cuánto vino de saldo previo frente a abonos en dinero ligados a un apartado.
 *
 * @param WC_Order $order El pedido.
 * @return float
 */
function dox_pos_order_store_credit_used( $order ) {
	$d = 0.0;
	foreach ( $order->get_fees() as $fee ) {
		if ( 'credit' === dox_pos_fee_type( $fee ) && ! $fee->get_meta( '_dox_pos_dep_order' ) ) {
			$d += - (float) $fee->get_total();
		}
	}
	return $d;
}

/**
 * Total acreditado al saldo a favor por devoluciones de prendas de este pedido (sin consultar la tabla de saldo).
 *
 * @param WC_Order $order El pedido.
 * @return float
 */
function dox_pos_order_credit_returned_total( $order ) {
	$sum = 0.0;
	foreach ( $order->get_refunds() as $r ) {
		if ( (int) $r->get_meta( '_dox_pos_credit_moved' ) > 0 ) {
			continue; // Ya se pasó a devolución en dinero: no sigue contando como saldo a favor.
		}
		// Cuenta tanto devoluciones directas al saldo ('saldo') como la parte de saldo devuelta en un reembolso del Mostrador.
		$sum += max( 0.0, (float) $r->get_meta( '_dox_pos_credit' ) );
	}
	return $sum;
}

/**
 * Total de abonos hijos de un apartado que ya fueron anulados o reembolsados en WooCommerce:
 * ese dinero ya salió por el pedido hijo y no debe acreditarse de nuevo al saldo al cancelar el apartado padre.
 *
 * @param WC_Order $order El pedido padre (apartado).
 * @return float
 */
function dox_pos_order_layaway_deps_already_out( $order ) {
	$out = 0.0;
	foreach ( $order->get_fees() as $fee ) {
		$dep_id = (int) $fee->get_meta( '_dox_pos_dep_order', true, 'edit' );
		if ( $dep_id <= 0 ) {
			continue;
		}
		$fee_amt = abs( (float) $fee->get_total() );
		if ( $fee_amt <= 0 ) {
			continue;
		}
		$child = wc_get_order( $dep_id );
		if ( ! $child instanceof WC_Order ) {
			continue;
		}
		if ( $child->has_status( array( 'cancelled', 'failed', 'refunded' ) ) ) {
			$out += $fee_amt;
		} else {
			$out += min( $fee_amt, (float) $child->get_total_refunded() );
		}
	}
	return $out;
}

/**
 * Acreditaciones de devolución a saldo vivas en la tabla de saldo para un pedido, agrupadas por clienta y moneda.
 * Descuenta las que ya se pasaron a dinero (kind = 'to_money') para no revertirlas dos veces.
 *
 * @param int $order_id El pedido.
 * @return array<int,array{phone:string,currency:string,amount:float}>
 */
function dox_pos_order_returned_credit_rows( $order_id ) {
	global $wpdb;
	$order_id = (int) $order_id;
	if ( $order_id <= 0 ) {
		return array();
	}
	$has_cur = version_compare( (string) get_option( 'dox_pos_credit_db', '0' ), '2', '>=' );
	if ( $has_cur ) {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT phone, currency, SUM(amount) AS total FROM %i WHERE order_id = %d AND kind IN ('return', 'to_money') GROUP BY phone, currency HAVING SUM(amount) > 0.00001", dox_pos_credit_table(), $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	} else {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT phone, '' AS currency, SUM(amount) AS total FROM %i WHERE order_id = %d AND kind IN ('return', 'to_money') GROUP BY phone HAVING SUM(amount) > 0.00001", dox_pos_credit_table(), $order_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	$out = array();
	foreach ( (array) $rows as $r ) {
		$amt = round( (float) $r['total'], dox_pos_credit_decimals( (string) $r['currency'] ) );
		if ( $amt > 0 ) {
			$out[] = array( 'phone' => (string) $r['phone'], 'currency' => (string) $r['currency'], 'amount' => $amt );
		}
	}
	return $out;
}

/**
 * Lo que el pedido lleva en abonos al saldo.
 */
function dox_pos_order_deposit( $order ) {
	$d = 0.0;
	foreach ( $order->get_fees() as $fee ) {
		if ( 'deposit' === dox_pos_fee_type( $fee ) ) {
			$d += (float) $fee->get_total();
		}
	}
	return $d;
}

/**
 * Los abonos del pedido, para la lista y el ticket: [{name, total}].
 */
function dox_pos_order_deposit_lines( $order ) {
	$out     = array();
	$layaway = (int) $order->get_meta( '_dox_pos_layaway_of' ) > 0; // "Abono al apartado #72": su nombre ya dice que es un abono.
	foreach ( $order->get_fees() as $fee ) {
		if ( 'deposit' === dox_pos_fee_type( $fee ) ) {
			$out[] = array( 'name' => $fee->get_name(), 'total' => (float) $fee->get_total(), 'layaway' => $layaway );
		}
	}
	return $out;
}

/**
 * Lo que la tienda devolvió en dinero de un pedido (no cuenta lo que pasó al saldo, que va con 0).
 */
function dox_pos_order_money_refunded( $order ) {
	return (float) $order->get_total_refunded();
}

/**
 * El abono que se le pone a un pedido: un cargo positivo, sin impuesto (no es la venta de nada:
 * el impuesto se cobra cuando se entrega lo que se paga con él).
 *
 * @param WC_Order $order  El pedido.
 * @param string   $name   La descripción ("Abono diseño X").
 * @param float    $amount Cuánto.
 */
function dox_pos_add_deposit_fee( $order, $name, $amount ) {
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( '' !== $name ? $name : __( 'Deposit to store credit', 'dox-pos' ) );
	$fee->set_amount( $amount );
	$fee->set_total( $amount );
	$fee->set_tax_status( 'none' );
	$fee->add_meta_data( '_dox_pos_fee', 'deposit', true );
	$order->add_item( $fee );
}

/**
 * El pago con saldo: un cargo negativo, sin impuesto (el impuesto ya se calculó sobre el precio entero).
 */
function dox_pos_add_credit_fee( $order, $amount ) {
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( __( 'Store credit', 'dox-pos' ) );
	$fee->set_amount( -$amount );
	$fee->set_total( -$amount );
	$fee->set_tax_status( 'none' );
	$fee->add_meta_data( '_dox_pos_fee', 'credit', true );
	$order->add_item( $fee );
}

/**
 * Si algo vuelve a calcular el pedido (WooCommerce, al editarlo), el pago con saldo sigue sin tocar el
 * impuesto: WooCommerce le pondría su parte negativa a cualquier cargo negativo, como a un descuento.
 *
 * @param WC_Order_Item_Fee $fee El cargo.
 */
add_action( 'woocommerce_order_item_fee_after_calculate_taxes', 'dox_pos_credit_fee_no_tax' );
function dox_pos_credit_fee_no_tax( $fee ) {
	if ( 'credit' === (string) $fee->get_meta( '_dox_pos_fee', true, 'edit' ) ) {
		$fee->set_taxes( false );
	}
}

/**
 * Apunta en el saldo lo que un pedido recién creado abona y gasta. Se llama cuando el pedido ya
 * quedó (stock reservado, cobro hecho): si algo falla antes, no queda nada a medias.
 *
 * @param WC_Order $order El pedido.
 */
function dox_pos_credit_post_order( $order ) {
	if ( $order->get_meta( '_dox_pos_credit_posted' ) ) {
		return;
	}
	$key  = (string) $order->get_meta( '_dox_pos_credit_key' );
	$name = trim( $order->get_formatted_billing_full_name() );
	$num  = $order->get_order_number();
	$used = dox_pos_order_credit_used( $order );
	$dep  = dox_pos_order_deposit( $order );
	if ( '' === $key || ( $used <= 0 && $dep <= 0 ) ) {
		return;
	}
	if ( $dep > 0 ) {
		$names = implode( ', ', wp_list_pluck( dox_pos_order_deposit_lines( $order ), 'name' ) );
		/* translators: 1: what the deposit is for, 2: order number */
		dox_pos_credit_insert( $key, $name, $dep, 'deposit', $order->get_id(), sprintf( __( '%1$s (order #%2$s)', 'dox-pos' ), $names, $num ) );
	}
	if ( $used > 0 ) {
		/* translators: %s: order number */
		dox_pos_credit_insert( $key, $name, -$used, 'use', $order->get_id(), sprintf( __( 'Paid part of order #%s', 'dox-pos' ), $num ) );
	}
	$order->update_meta_data( '_dox_pos_credit_posted', 1 );
	$order->save_meta_data();
}

/**
 * Lo que vuelve al saldo de lo que se pagó con él en un pedido: lo que ya volvió se lleva en
 * _dox_pos_credit_restored, para no devolverlo dos veces.
 *
 * @param WC_Order $order  El pedido.
 * @param float    $amount Cuánto (como mucho, lo que se pagó con saldo y no ha vuelto).
 * @param string   $note   El detalle.
 * @return float Lo que volvió.
 */
function dox_pos_credit_give_back( $order, $amount, $note ) {
	// El pedido tal como está guardado: otro paso de la misma petición (WooCommerce al darlo por
	// reembolsado entero) pudo devolver ya una parte, y una copia vieja la devolvería otra vez.
	$fresh   = wc_get_order( $order->get_id() );
	$order   = $fresh instanceof WC_Order ? $fresh : $order;
	$key     = (string) $order->get_meta( '_dox_pos_credit_key' );
	$dec     = dox_pos_decimals( $order->get_currency() );
	$used    = max( 0.0, dox_pos_order_credit_used( $order ) - dox_pos_order_layaway_deps_already_out( $order ) );
	$covered = (float) $order->get_meta( '_dox_pos_credit_restored' ) + (float) $order->get_meta( '_dox_pos_credit_return_covered' );
	$left    = round( max( 0.0, $used - $covered ), $dec );
	$amount  = round( min( (float) $amount, $left ), $dec );
	if ( '' === $key || $amount <= 0 || ! $order->get_meta( '_dox_pos_credit_posted' ) ) {
		return 0.0;
	}
	// Si algún abono hijo tenía un reembolso parcial manual en WooCommerce, lo marcamos en el hijo para no descontarlo dos veces al anularlo luego.
	foreach ( $order->get_fees() as $fee ) {
		$dep_id = (int) $fee->get_meta( '_dox_pos_dep_order', true, 'edit' );
		if ( $dep_id <= 0 ) {
			continue;
		}
		$child = wc_get_order( $dep_id );
		if ( $child instanceof WC_Order && ! $child->has_status( array( 'cancelled', 'failed', 'refunded' ) ) ) {
			$part = min( abs( (float) $fee->get_total() ), (float) $child->get_total_refunded() );
			if ( $part > (float) $child->get_meta( '_dox_pos_dep_excluded' ) ) {
				$child->update_meta_data( '_dox_pos_dep_excluded', wc_format_decimal( $part, $dec ) );
				$child->save_meta_data();
			}
		}
	}
	dox_pos_credit_insert( $key, trim( $order->get_formatted_billing_full_name() ), $amount, 'restore', $order->get_id(), $note );
	$order->update_meta_data( '_dox_pos_credit_restored', wc_format_decimal( (float) $order->get_meta( '_dox_pos_credit_restored' ) + $amount, $dec ) );
	$order->save_meta_data();
	return $amount;
}

/**
 * Un pedido anulado o devuelto entero: el saldo que gastó vuelve, y el abono que dejó sale (una sola
 * vez cada cosa, aunque el pedido pase por los dos estados). Vale también si se anula en WooCommerce.
 */
add_action( 'woocommerce_order_status_cancelled', 'dox_pos_credit_on_cancel', 20 );
add_action( 'woocommerce_order_status_refunded', 'dox_pos_credit_on_cancel', 20 );
function dox_pos_credit_on_cancel( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	$key = (string) $order->get_meta( '_dox_pos_credit_key' );
	if ( '' === $key ) {
		$rets_check = dox_pos_order_returned_credit_rows( $order->get_id() );
		if ( $rets_check ) {
			$key = (string) $rets_check[0]['phone'];
		}
	}
	$locked = '' !== $key && dox_pos_credit_lock( $key );
	try {
		$fresh = dox_pos_order_fresh( $order_id ); // Con el candado puesto: otra cancelación a la vez pudo devolverlo ya.
		$order = $fresh ? $fresh : $order;
		if ( ! $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
			return; // Ya lo restauraron.
		}
		$num   = $order->get_order_number();
		$dec   = dox_pos_decimals( $order->get_currency() );
		$is_r  = $order->has_status( 'refunded' );
		/* translators: %s: order number */
		$note = $is_r ? sprintf( __( 'Order #%s was returned in full', 'dox-pos' ), $num ) : sprintf( __( 'Order #%s was cancelled', 'dox-pos' ), $num );

		// Caso especial: pedido hijo de abono a un apartado (_dox_pos_layaway_of) anulado o reembolsado desde WooCommerce Admin.
		$parent_id = (int) $order->get_meta( '_dox_pos_layaway_of' );
		if ( $parent_id > 0 ) {
			$dep = dox_pos_order_deposit( $order );
			if ( $dep > 0 && $order->get_meta( '_dox_pos_credit_posted' ) && ! $order->get_meta( '_dox_pos_deposit_reversed' ) ) {
				$parent = wc_get_order( $parent_id );
				$ckey   = (string) $order->get_meta( '_dox_pos_credit_key' );
				$cname  = trim( $order->get_formatted_billing_full_name() );
				if ( $parent instanceof WC_Order && $parent->has_status( DOX_POS_OPEN ) ) {
					// El apartado sigue abierto: quitamos su línea de abono, devolvemos el saldo pendiente al padre y dejamos neto 0 en saldo.
					$removed = 0.0;
					foreach ( $parent->get_fees() as $fid => $fee ) {
						if ( (int) $fee->get_meta( '_dox_pos_dep_order', true, 'edit' ) === $order->get_id() ) {
							$removed += abs( (float) $fee->get_total() );
							$parent->remove_item( $fid );
						}
					}
					if ( $removed > 0 ) {
						$pdec = dox_pos_decimals( $parent->get_currency() );
						$parent->set_total( round( (float) $parent->get_total() + $removed, $pdec ) );
						$parent->save();
						/* translators: 1: deposit order number, 2: amount */
						$parent->add_order_note( sprintf( __( 'Deposit #%1$s (%2$s) was cancelled or refunded; amount added back to the balance due.', 'dox-pos' ), $num, dox_pos_money( $removed, $parent->get_currency() ) ) );
					}
					dox_pos_credit_insert( $ckey, $cname, -$dep, 'reversal', $order->get_id(), $note );
					dox_pos_credit_insert( $ckey, $cname, $dep, 'restore', $parent->get_id(), $note );
				} elseif ( $parent instanceof WC_Order && $parent->has_status( DOX_POS_SOLD ) ) {
					// El apartado ya se pagó y consumió ese abono: no descontamos el saldo a favor de la clienta (ya no está ahí).
					/* translators: 1: deposit order number, 2: amount */
					$parent->add_order_note( sprintf( __( 'Layaway deposit #%1$s (%2$s) was cancelled or refunded in WooCommerce.', 'dox-pos' ), $num, dox_pos_money( $dep, $parent->get_currency() ) ) );
				} else {
					// El apartado padre ya fue cancelado/reembolsado: revertimos solo la parte del abono que NO salió ya por Mostrador ni fue excluida al restaurar el padre.
					$already_cash = max( (float) $order->get_meta( '_dox_pos_counter_dep_refunded' ), (float) $order->get_meta( '_dox_pos_dep_excluded' ) );
					$rev_amt      = round( max( 0.0, $dep - $already_cash ), $dec );
					if ( $rev_amt > 0 ) {
						dox_pos_credit_insert( $ckey, $cname, -$rev_amt, 'reversal', $order->get_id(), $note );
					}
				}
				$order->update_meta_data( '_dox_pos_deposit_reversed', 1 );
				$order->save_meta_data();
			}
			return;
		}

		// En cancelación total: primero revertimos devoluciones vivas al saldo y limpiamos su cobertura para restaurar el uso real completo (neto 0).
		if ( $order->has_status( 'cancelled' ) ) {
			if ( ! $order->get_meta( '_dox_pos_return_reversed' ) ) {
				$rets = dox_pos_order_returned_credit_rows( $order->get_id() );
				if ( $rets ) {
					$name = trim( $order->get_formatted_billing_full_name() );
					foreach ( $rets as $ret ) {
						dox_pos_credit_insert( $ret['phone'], $name ? $name : dox_pos_credit_name( $ret['phone'] ), -$ret['amount'], 'reversal', $order->get_id(), $note );
					}
					$order->update_meta_data( '_dox_pos_return_reversed', 1 );
					$order->delete_meta_data( '_dox_pos_credit_return_covered' );
					$order->save_meta_data();
				}
			}
			if ( $order->get_meta( '_dox_pos_credit_posted' ) ) {
				dox_pos_credit_give_back( $order, PHP_FLOAT_MAX, $note );
				$dep = dox_pos_order_deposit( $order );
				if ( $dep > 0 && ! $order->get_meta( '_dox_pos_deposit_reversed' ) ) {
					$ckey = (string) $order->get_meta( '_dox_pos_credit_key' );
					dox_pos_credit_insert( $ckey, trim( $order->get_formatted_billing_full_name() ), -$dep, 'reversal', $order->get_id(), $note );
					$order->update_meta_data( '_dox_pos_deposit_reversed', 1 );
					$order->save_meta_data();
				}
			}
			return;
		}

		// En reembolso total (desde WooCommerce Admin): evitamos doble devolución (dinero + saldo a favor) conciliando lo ya acreditado.
		$rets     = ! $order->get_meta( '_dox_pos_return_reversed' ) ? dox_pos_order_returned_credit_rows( $order->get_id() ) : array();
		$ret_sum  = round( array_sum( array_column( $rets, 'amount' ) ), $dec );
		$restored = (float) $order->get_meta( '_dox_pos_credit_restored' );
		$cap      = $order->get_meta( '_dox_pos_credit_posted' )
			? round( max( 0.0, dox_pos_order_credit_used( $order ) - dox_pos_order_layaway_deps_already_out( $order ) ), $dec )
			: 0.0;
		$already  = round( $ret_sum + $restored, $dec );

		if ( $ret_sum > 0 && $already > $cap + 0.00001 ) {
			// Lo devuelto a saldo supera el saldo usado (p. ej., venta pagada en efectivo devuelta a saldo y luego reembolsada en WC Admin).
			$excess = round( $already - $cap, $dec );
			$name   = trim( $order->get_formatted_billing_full_name() );
			foreach ( $rets as $ret ) {
				if ( $excess <= 0.00001 ) {
					break;
				}
				$take    = round( min( $excess, $ret['amount'] ), $dec );
				$excess  = round( $excess - $take, $dec );
				dox_pos_credit_insert( $ret['phone'], $name ? $name : dox_pos_credit_name( $ret['phone'] ), -$take, 'reversal', $order->get_id(), $note );
			}
			$order->update_meta_data( '_dox_pos_return_reversed', 1 );
			$order->save_meta_data();
		} elseif ( $order->get_meta( '_dox_pos_credit_posted' ) && $cap > $already + 0.00001 ) {
			dox_pos_credit_give_back( $order, round( $cap - $already, $dec ), $note );
		}

		if ( $order->get_meta( '_dox_pos_credit_posted' ) ) {
			$dep = dox_pos_order_deposit( $order );
			if ( $dep > 0 && ! $order->get_meta( '_dox_pos_deposit_reversed' ) ) {
				$ckey = (string) $order->get_meta( '_dox_pos_credit_key' );
				dox_pos_credit_insert( $ckey, trim( $order->get_formatted_billing_full_name() ), -$dep, 'reversal', $order->get_id(), $note );
				$order->update_meta_data( '_dox_pos_deposit_reversed', 1 );
				$order->save_meta_data();
			}
		}
	} finally {
		if ( $locked ) {
			dox_pos_credit_unlock( $key );
		}
	}
}

/**
 * Antes de anular desde la caja un pedido con abono o devolución al saldo: si un abono ya se gastó,
 * anularlo dejaría a la clienta debiendo; y si el pedido ya acreditó una devolución al saldo a favor,
 * cancelarlo ocultaría el cobro dejando el saldo vivo. En ambos casos se bloquea y se avisa.
 *
 * @param WC_Order $order El pedido.
 * @return true|WP_Error
 */
function dox_pos_credit_can_cancel( $order ) {
	if ( ! $order->get_meta( '_dox_pos_return_reversed' ) ) {
		$rets = dox_pos_order_returned_credit_rows( $order->get_id() );
		$tot  = array_sum( array_column( $rets, 'amount' ) );
		if ( $tot > 0 ) {
			/* translators: %s: amount returned to store credit */
			return new WP_Error( 'dox_pos_devuelto_saldo', sprintf( __( 'This order already returned %s to store credit, so it cannot be cancelled.', 'dox-pos' ), dox_pos_money( $tot, $order->get_currency() ) ) );
		}
	}
	$dep = dox_pos_order_deposit( $order );
	if ( $dep <= 0 || ! $order->get_meta( '_dox_pos_credit_posted' ) || $order->get_meta( '_dox_pos_deposit_reversed' ) ) {
		return true;
	}
	$balance = dox_pos_credit_balance( (string) $order->get_meta( '_dox_pos_credit_key' ), dox_pos_credit_currency( $order->get_id() ) );
	if ( $balance + 0.00001 < $dep ) {
		/* translators: 1: deposit, 2: balance */
		return new WP_Error( 'dox_pos_saldo_usado', sprintf( __( 'This deposit (%1$s) was already used: the customer’s balance is %2$s. Cancelling it would leave the customer owing the difference.', 'dox-pos' ), dox_pos_money( $dep, $order->get_currency() ), dox_pos_money( $balance, $order->get_currency() ) ) );
	}
	return true;
}

/* =====================================================================
 * El cambio o la devolución que queda como saldo
 * ===================================================================== */

/**
 * El cargo por cambio de la tienda (Ajustes > Ventas), en %. De fábrica, 0.
 */
function dox_pos_exchange_fee() {
	$s = dox_pos_sales();
	return isset( $s['exchange_fee'] ) ? max( 0.0, min( 100.0, (float) $s['exchange_fee'] ) ) : 0.0;
}

/**
 * Lo que vale una unidad devuelta: lo que pagó por ella, con su parte del descuento y del impuesto.
 * El pago con saldo no cuenta como descuento: es una forma de pago, y la prenda vale su precio.
 *
 * @param WC_Order              $order El pedido.
 * @param WC_Order_Item_Product $item  La línea.
 * @return float
 */
function dox_pos_unit_value( $order, $item ) {
	$items = 0.0;
	foreach ( $order->get_items() as $it ) {
		$items += (float) $it->get_total() + (float) $it->get_total_tax();
	}
	$fees = 0.0;
	foreach ( $order->get_fees() as $fee ) {
		if ( 'discount' === dox_pos_fee_type( $fee ) ) {
			$fees += (float) $fee->get_total() + (float) $fee->get_total_tax();
		}
	}
	$factor = $items > 0 ? ( $items + $fees ) / $items : 1;
	$qty    = max( 1, (int) $item->get_quantity() );
	return ( (float) $item->get_total() + (float) $item->get_total_tax() ) * $factor / $qty;
}

/**
 * Devuelve prendas de un pedido al saldo de la clienta: vuelven al inventario (si se pide), no sale
 * dinero y lo que valen, menos el cargo por cambio, queda como saldo. Es un reembolso de WooCommerce
 * por 0, que apunta las unidades devueltas sin restar de lo vendido.
 *
 * @param int   $order_id El pedido.
 * @param array $lines    [{id (de la línea), qty}].
 * @param array $args     restock (bool), fee (porcentaje), note, phone y name (si el pedido no tiene teléfono).
 * @return array|WP_Error
 */
function dox_pos_credit_return( $order_id, $lines, $args = array() ) {
	global $wpdb;
	$lock = 'dox_pos_order_' . (int) $order_id; // Mismo candado por pedido (orden global: pedido -> saldo -> bolsas).
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
		return new WP_Error( 'dox_pos_ocupado', __( 'This order is being updated on another device. Try again in a moment.', 'dox-pos' ) );
	}
	try {
		return dox_pos_credit_return_locked( $order_id, $lines, $args );
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

function dox_pos_credit_return_locked( $order_id, $lines, $args ) {
	$order = wc_get_order( (int) $order_id );
	if ( ! $order instanceof WC_Order ) {
		return new WP_Error( 'dox_pos_no_pedido', __( 'That order does not exist.', 'dox-pos' ) );
	}
	if ( ! in_array( $order->get_status(), array( 'processing', 'enviado', 'completed' ), true ) || ( 'cod' === $order->get_payment_method() && ! $order->has_status( 'completed' ) ) ) {
		return new WP_Error( 'dox_pos_no_devolver', __( 'This order was not paid: there is nothing to return.', 'dox-pos' ) );
	}
	$boss        = function_exists( 'dox_pos_counter_actor_can' ) && apply_filters( 'dox_pos_counter_pin_active', false )
		? dox_pos_counter_actor_can( 'manage_woocommerce' )
		: current_user_can( 'manage_woocommerce' );
	$order_key = (string) $order->get_meta( '_dox_pos_credit_key' );
	if ( '' === $order_key ) {
		$order_key = dox_pos_credit_key( $order->get_billing_phone() );
	}
	$arg_phone = dox_pos_credit_key( (string) ( $args['phone'] ?? '' ) );
	// Si el pedido ya trae clave de saldo o teléfono de la clienta, solo quien administra puede redirigir el saldo a otro número.
	if ( '' !== $order_key && ! $boss ) {
		$key = $order_key;
	} else {
		$key = '' !== $arg_phone ? $arg_phone : $order_key;
	}
	if ( '' === $key ) {
		return new WP_Error( 'dox_pos_telefono', __( 'The balance is kept by phone number, and this order has none. Write it.', 'dox-pos' ) );
	}
	$name = trim( (string) ( $args['name'] ?? '' ) );
	$name = '' !== $name ? $name : trim( $order->get_formatted_billing_full_name() );
	$want = array();
	foreach ( (array) $lines as $l ) {
		$item_id = (int) ( is_array( $l ) ? ( $l['id'] ?? 0 ) : 0 );
		$qty     = (int) ( is_array( $l ) ? ( $l['qty'] ?? 0 ) : 0 );
		if ( $item_id && $qty > 0 ) {
			$want[ $item_id ] = ( $want[ $item_id ] ?? 0 ) + $qty;
		}
	}
	$dec   = dox_pos_decimals( $order->get_currency() );
	$items = array();
	$value = 0.0;
	$what  = array();
	foreach ( $want as $item_id => $qty ) {
		$item = $order->get_item( $item_id );
		if ( ! $item instanceof WC_Order_Item_Product ) {
			continue;
		}
		$left = (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item_id ) );
		if ( $qty > $left ) {
			/* translators: 1: units, 2: product */
			return new WP_Error( 'dox_pos_de_mas', sprintf( __( 'Only %1$d of %2$s can still be returned.', 'dox-pos' ), $left, $item->get_name() ) );
		}
		$items[ $item_id ] = array( 'qty' => $qty, 'refund_total' => 0, 'refund_tax' => array() );
		$value            += dox_pos_unit_value( $order, $item ) * $qty;
		$what[]            = $item->get_name() . ( $qty > 1 ? ' ×' . $qty : '' );
	}
	if ( ! $items ) {
		return new WP_Error( 'dox_pos_sin_lineas', __( 'Choose what is being returned.', 'dox-pos' ) );
	}
	$value  = round( $value, $dec );
	// Solo quien administra puede cambiar el porcentaje de cargo por cambio; los cajeros usan el configurado en la tienda.
	$pct    = $boss && isset( $args['fee'] ) && '' !== (string) $args['fee'] ? max( 0.0, min( 100.0, (float) $args['fee'] ) ) : dox_pos_exchange_fee();
	$fee    = round( $value * $pct / 100, $dec );
	$credit = round( $value - $fee, $dec );
	$note   = sanitize_text_field( (string) ( $args['note'] ?? '' ) );

	// El candado del saldo se toma antes de wc_create_refund() para no dejar stock repuesto si el saldo está ocupado.
	if ( ! dox_pos_credit_lock( $key ) ) {
		return new WP_Error( 'dox_pos_ocupado', __( 'That balance is being used on another device. Try again in a moment.', 'dox-pos' ) );
	}
	try {
		// WooCommerce manda "Pedido reembolsado" a la clienta en cada reembolso, y con todo devuelto pasa el
		// pedido a "Reembolsado" (que lo anularía en los informes). Aquí no salió dinero: ni lo uno ni lo otro.
		$quiet = function () {
			return false;
		};
		add_filter( 'woocommerce_email_enabled_customer_refunded_order', $quiet );
		add_filter( 'woocommerce_email_enabled_customer_partially_refunded_order', $quiet );
		add_filter( 'woocommerce_order_fully_refunded_status', $quiet );
		$ctx = dox_pos_stock_context( 'refund', $order->get_id() );
		try {
			$refund = wc_create_refund(
				array(
					'order_id'       => $order->get_id(),
					'amount'         => 0,
					/* translators: %s: reason */
					'reason'         => '' !== $note ? sprintf( __( 'To store credit: %s', 'dox-pos' ), $note ) : __( 'To store credit', 'dox-pos' ),
					'line_items'     => $items,
					'restock_items'  => ! isset( $args['restock'] ) || ! empty( $args['restock'] ),
					'refund_payment' => false,
				)
			);
		} finally {
			dox_pos_stock_context_end( $ctx );
			remove_filter( 'woocommerce_email_enabled_customer_refunded_order', $quiet );
			remove_filter( 'woocommerce_email_enabled_customer_partially_refunded_order', $quiet );
			remove_filter( 'woocommerce_order_fully_refunded_status', $quiet );
		}
		if ( is_wp_error( $refund ) ) {
			return $refund;
		}
		$user = function_exists( 'dox_pos_counter_actor' ) ? dox_pos_counter_actor() : wp_get_current_user();
		$refund->update_meta_data( '_dox_pos_refund_method', 'saldo' );
		$refund->update_meta_data( '_dox_pos_credit', wc_format_decimal( $credit, $dec ) );
		$refund->update_meta_data( '_dox_pos_credit_fee', wc_format_decimal( $fee, $dec ) );
		$refund->update_meta_data( '_dox_pos_credit_key', $key );
		$refund->update_meta_data( '_dox_pos_seller_name', $user->display_name );
		$refund->save();
		$detail = implode( ', ', $what );
		if ( $fee > 0 ) {
			/* translators: 1: what came back, 2: percent, 3: amount kept by the shop */
			$detail = sprintf( __( '%1$s. Exchange fee %2$s%%: %3$s', 'dox-pos' ), $detail, wc_format_localized_decimal( $pct ), dox_pos_money( $fee, $order->get_currency() ) );
		}
		/* translators: 1: order number, 2: detail */
		$movement = sprintf( __( 'Order #%1$s: %2$s', 'dox-pos' ), $order->get_order_number(), $detail ) . ( '' !== $note ? '. ' . $note : '' );
		$saved    = $credit <= 0 || dox_pos_credit_insert( $key, $name, $credit, 'return', $order->get_id(), $movement ) || dox_pos_credit_insert( $key, $name, $credit, 'return', $order->get_id(), $movement );
		if ( ! $saved ) {
			// Las unidades ya volvieron: no se deshace, pero el saldo no se puede dar por cargado.
			$refund->update_meta_data( '_dox_pos_credit', '0' );
			$refund->save_meta_data();
			/* translators: 1: amount, 2: phone */
			$lost = sprintf( __( 'The return was saved, but the store credit was not. Add %1$s to %2$s by hand in Store credit.', 'dox-pos' ), dox_pos_money( $credit, $order->get_currency() ), dox_pos_credit_phone_label( $key ) );
			$order->add_order_note( $lost );
			return new WP_Error( 'dox_pos_saldo_sin_cargar', $lost );
		}
		// Si el pedido se había pagado parcialmente o por completo con saldo, marcamos su parte proporcional para evitar doble abono sin perjudicar devoluciones posteriores.
		$fresh_o     = wc_get_order( $order->get_id() );
		$order       = $fresh_o instanceof WC_Order ? $fresh_o : $order;
		if ( '' === (string) $order->get_meta( '_dox_pos_credit_key' ) ) {
			$order->update_meta_data( '_dox_pos_credit_key', $key );
			$order->save_meta_data();
		}
		$used_credit = dox_pos_order_credit_used( $order );
		$covered     = 0.0;
		if ( $used_credit > 0 && $credit > 0 ) {
			$restored = (float) $order->get_meta( '_dox_pos_credit_restored' );
			$cov_prev = (float) $order->get_meta( '_dox_pos_credit_return_covered' );
			$paid     = (float) $order->get_total() + $used_credit - dox_pos_order_deposit( $order );
			$prop     = $paid > 0 ? round( min( $credit, $credit * $used_credit / $paid ), $dec ) : 0.0;
			$covered  = round( min( $prop, max( 0.0, $used_credit - $restored - $cov_prev ) ), $dec );
			if ( $covered > 0 ) {
				$order->update_meta_data( '_dox_pos_credit_return_covered', wc_format_decimal( $cov_prev + $covered, $dec ) );
				$order->save_meta_data();
			}
		}
		// Guardamos en el propio reembolso cuánto cubrió de _dox_pos_credit_return_covered para revertirlo con exactitud si pasa a dinero.
		$refund->update_meta_data( '_dox_pos_credit_return_covered', wc_format_decimal( $covered, $dec ) );
		$refund->save_meta_data();
		// Si se devolvieron todas las unidades de un pedido que estaba pendiente por enviar, se cierra (completed)
		// sin enviar correo de entregado: no queda nada por despachar ni botón Cancelar activo en Por enviar.
		if ( $order->has_status( 'processing' ) && 0 === dox_pos_order_units( $order ) ) {
			add_filter( 'woocommerce_email_enabled_customer_completed_order', $quiet );
			try {
				$order->update_status( 'completed', __( 'All items were returned to store credit.', 'dox-pos' ) );
			} finally {
				remove_filter( 'woocommerce_email_enabled_customer_completed_order', $quiet );
			}
		}
		$order_cur = dox_pos_credit_currency( $order->get_id() );
		$balance   = dox_pos_credit_balance( $key, $order_cur );
	} finally {
		dox_pos_credit_unlock( $key );
	}
	/* translators: 1: amount, 2: user, 3: detail */
	$order->add_order_note( sprintf( __( 'Returned to store credit: %1$s by %2$s. %3$s', 'dox-pos' ), dox_pos_money( $credit, $order->get_currency() ), $user->display_name, $detail . ' · ' . dox_pos_credit_phone_label( $key ) ) ); // A qué número fue: en una venta sin cliente lo escribe quien atiende.
	if ( function_exists( 'dox_pos_bump_dash_ver' ) ) {
		dox_pos_bump_dash_ver();
	}
	return array(
		'value'   => $value,
		'fee'     => $fee,
		'credit'  => $credit,
		'balance' => $balance,
		'name'    => $name,
		'phone'   => dox_pos_credit_phone_label( $key ),
		'message' => dox_pos_credit_message_url( $key, $order_cur ),
		'refund'  => (int) $refund->get_id(),
	);
}

/**
 * Convierte una devolución previa al saldo a favor en una devolución en dinero (o ajuste sin salida de dinero):
 * baja el saldo de la clienta, crea el reembolso en WooCommerce sin tocar inventario ni cambiar el pedido a
 * Reembolsado, y marca la devolución original como movida para no contarla dos veces.
 *
 * @param int    $order_id  El pedido.
 * @param int    $refund_id El reembolso original que acreditó saldo a favor.
 * @param string $method    efectivo | original | none.
 * @return array|WP_Error
 */
function dox_pos_credit_to_money( $order_id, $refund_id, $method ) {
	global $wpdb;
	$order_id  = (int) $order_id;
	$refund_id = (int) $refund_id;
	$method    = (string) $method;
	if ( ! in_array( $method, array( 'efectivo', 'original', 'none' ), true ) ) {
		return new WP_Error( 'dox_pos_metodo', __( 'Choose how the money went out.', 'dox-pos' ) );
	}
	if ( $order_id <= 0 || $refund_id <= 0 ) {
		return new WP_Error( 'dox_pos_no_devolucion', __( 'That return does not exist.', 'dox-pos' ) );
	}
	$lock = 'dox_pos_order_' . $order_id; // Mismo candado por pedido (orden global: pedido -> saldo -> bolsas).
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
		return new WP_Error( 'dox_pos_ocupado', __( 'This order is being updated on another device. Try again in a moment.', 'dox-pos' ) );
	}
	try {
		return dox_pos_credit_to_money_locked( $order_id, $refund_id, $method );
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

/**
 * Resuelve la clave de saldo (teléfono normalizado) donde se acreditó una devolución al saldo a favor.
 * Primero usa el meta guardado en el propio reembolso; en devoluciones anteriores que no lo tenían,
 * consulta las filas 'return' de este pedido en la tabla de saldo y solo la acepta si hay una sola
 * clave distinta (para nunca descontar el saldo de otra clienta).
 *
 * @param WC_Order        $order  El pedido.
 * @param WC_Order_Refund $refund El reembolso original al saldo.
 * @return string|WP_Error Clave normalizada o error si no existe o es ambigua.
 */
function dox_pos_refund_credit_key( $order, $refund ) {
	global $wpdb;
	$rkey = (string) $refund->get_meta( '_dox_pos_credit_key' );
	if ( '' !== $rkey ) {
		return $rkey;
	}
	$phones = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT phone FROM %i WHERE order_id = %d AND kind = 'return' AND phone <> ''",
			dox_pos_credit_table(),
			(int) $order->get_id()
		)
	); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$phones = array_values( array_unique( array_filter( array_map( 'strval', (array) $phones ) ) ) );
	if ( 1 === count( $phones ) ) {
		return $phones[0];
	}
	if ( count( $phones ) > 1 ) {
		return new WP_Error( 'dox_pos_saldo_ambiguo', __( 'This order has store credit returns on more than one phone number, so it is not clear which balance to deduct from.', 'dox-pos' ) );
	}
	return new WP_Error( 'dox_pos_sin_saldo', __( 'Could not find which customer received this store credit.', 'dox-pos' ) );
}

function dox_pos_credit_to_money_locked( $order_id, $refund_id, $method ) {
	$boss = function_exists( 'dox_pos_counter_actor_can' ) && apply_filters( 'dox_pos_counter_pin_active', false )
		? dox_pos_counter_actor_can( 'manage_woocommerce' )
		: current_user_can( 'manage_woocommerce' );
	if ( ! $boss ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Only administrators and shop managers can do this.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$order = wc_get_order( $order_id );
	if ( ! $order instanceof WC_Order ) {
		return new WP_Error( 'dox_pos_no_pedido', __( 'That order does not exist.', 'dox-pos' ) );
	}
	if ( ! in_array( $order->get_status(), array( 'processing', 'enviado', 'completed' ), true ) || ( 'cod' === $order->get_payment_method() && ! $order->has_status( 'completed' ) ) ) {
		return new WP_Error( 'dox_pos_no_devolver', __( 'This order is not paid or was already cancelled: its store credit cannot be given back in money.', 'dox-pos' ) );
	}
	$refund = wc_get_order( $refund_id );
	if ( ! $refund instanceof WC_Order_Refund || (int) $refund->get_parent_id() !== $order->get_id() ) {
		return new WP_Error( 'dox_pos_no_devolucion', __( 'That return does not belong to this order.', 'dox-pos' ) );
	}
	if ( 'saldo' !== (string) $refund->get_meta( '_dox_pos_refund_method' ) ) {
		return new WP_Error( 'dox_pos_no_saldo', __( 'That return did not go to store credit.', 'dox-pos' ) );
	}
	if ( (int) $refund->get_meta( '_dox_pos_credit_moved' ) > 0 ) {
		return new WP_Error( 'dox_pos_ya_pasado', __( 'That store credit was already given back in money.', 'dox-pos' ) );
	}
	if ( $order->get_meta( '_dox_pos_return_reversed' ) || $refund->get_meta( '_dox_pos_return_reversed' ) ) {
		return new WP_Error( 'dox_pos_ya_revertido', __( 'This order’s store credit return was already reversed.', 'dox-pos' ) );
	}
	// La clave sale del propio reembolso (o de la única fila 'return' de este pedido en devoluciones anteriores).
	$key = dox_pos_refund_credit_key( $order, $refund );
	if ( is_wp_error( $key ) ) {
		return $key;
	}
	if ( ! dox_pos_credit_lock( $key ) ) {
		return new WP_Error( 'dox_pos_ocupado', __( 'That balance is being used on another device. Try again in a moment.', 'dox-pos' ) );
	}
	try {
		// Releemos pedido y reembolso frescos dentro de los dos candados para evitar carreras (p. ej. anulación simultánea).
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'dox_pos_no_pedido', __( 'That order does not exist.', 'dox-pos' ) );
		}
		if ( ! in_array( $order->get_status(), array( 'processing', 'enviado', 'completed' ), true ) || ( 'cod' === $order->get_payment_method() && ! $order->has_status( 'completed' ) ) ) {
			return new WP_Error( 'dox_pos_no_devolver', __( 'This order is not paid or was already cancelled: its store credit cannot be given back in money.', 'dox-pos' ) );
		}
		if ( ! $refund instanceof WC_Order_Refund || (int) $refund->get_parent_id() !== $order->get_id() ) {
			return new WP_Error( 'dox_pos_no_devolucion', __( 'That return does not belong to this order.', 'dox-pos' ) );
		}
		if ( 'saldo' !== (string) $refund->get_meta( '_dox_pos_refund_method' ) ) {
			return new WP_Error( 'dox_pos_no_saldo', __( 'That return did not go to store credit.', 'dox-pos' ) );
		}
		if ( (int) $refund->get_meta( '_dox_pos_credit_moved' ) > 0 ) {
			return new WP_Error( 'dox_pos_ya_pasado', __( 'That store credit was already given back in money.', 'dox-pos' ) );
		}
		if ( $order->get_meta( '_dox_pos_return_reversed' ) || $refund->get_meta( '_dox_pos_return_reversed' ) ) {
			return new WP_Error( 'dox_pos_ya_revertido', __( 'This order’s store credit return was already reversed.', 'dox-pos' ) );
		}
		// Si el Mostrador está activo, toda devolución con salida de dinero (efectivo u original) exige turno abierto para cuadrar el cierre Z.
		$shift = null;
		if ( in_array( $method, array( 'efectivo', 'original' ), true ) && function_exists( 'dox_pos_counter_on' ) && dox_pos_counter_on() ) {
			$shift = function_exists( 'dox_pos_counter_open_shift' ) ? dox_pos_counter_open_shift() : null;
			if ( ! $shift ) {
				return new WP_Error(
					'dox_pos_caja_cerrada',
					'efectivo' === $method ? __( 'Open the till to give cash back.', 'dox-pos' ) : __( 'Open the till before processing a return.', 'dox-pos' )
				);
			}
		}
		// No se puede sacar efectivo del cajón para un pedido cobrado en otra moneda: descuadraría la gaveta.
		$order_cur_up = strtoupper( (string) $order->get_currency() );
		if ( 'efectivo' === $method ) {
			$till_cur = $shift && function_exists( 'dox_pos_shift_currency' ) ? dox_pos_shift_currency( $shift ) : strtoupper( (string) dox_pos_currency() );
			if ( '' !== $order_cur_up && $order_cur_up !== $till_cur ) {
				return new WP_Error(
					'dox_pos_moneda_caja',
					sprintf(
						/* translators: 1: order currency, 2: till currency */
						__( 'This order was paid in %1$s and the till is in %2$s: give it back by the same payment method instead of cash from the drawer.', 'dox-pos' ),
						$order_cur_up,
						$till_cur
					)
				);
			}
		}
		$dec    = dox_pos_decimals( $order->get_currency() );
		$credit = round( (float) $refund->get_meta( '_dox_pos_credit' ), $dec );
		if ( $credit <= 0 ) {
			return new WP_Error( 'dox_pos_sin_monto', __( 'That return did not add store credit.', 'dox-pos' ) );
		}
		// En apartados pagados parcial o totalmente con abonos hijos, el saldo reembolsable sale del padre más sus pedidos de abono activos.
		$parent_rem   = max( 0.0, round( (float) $order->get_remaining_refund_amount(), $dec ) );
		$layaway_deps = function_exists( 'dox_pos_order_layaway_deposits' ) ? dox_pos_order_layaway_deposits( $order ) : 0.0;
		$dep_orders   = array();
		$deps_rem     = 0.0;
		if ( $layaway_deps > 0 && function_exists( 'dox_pos_layaway_refundable_deposits' ) ) {
			foreach ( dox_pos_layaway_refundable_deposits( $order ) as $ld ) {
				if ( '' !== $order_cur_up && '' !== $ld['currency'] && $ld['currency'] !== $order_cur_up ) {
					continue;
				}
				$dep_orders[] = array( 'order' => $ld['order'], 'rem' => $ld['amount'] );
				$deps_rem     = round( $deps_rem + $ld['amount'], $dec );
			}
		}
		$total_rem = round( $parent_rem + $deps_rem, $dec );
		if ( $credit > $total_rem + 0.00001 ) {
			/* translators: 1: amount of the credit return, 2: remaining refundable amount on the order */
			return new WP_Error( 'dox_pos_supera_pedido', sprintf( __( 'This return is for %1$s, but only %2$s can still be refunded on this order.', 'dox-pos' ), dox_pos_money( $credit, $order->get_currency() ), dox_pos_money( max( 0.0, $total_rem ), $order->get_currency() ) ) );
		}
		$on_parent = round( min( $credit, $parent_rem ), $dec );
		$from_deps = round( max( 0.0, $credit - $on_parent ), $dec );
		$order_cur = dox_pos_credit_currency( $order->get_id() );
		$balance   = dox_pos_credit_balance( $key, $order_cur );
		if ( $balance + 0.00001 < $credit ) {
			/* translators: 1: amount of the credit return, 2: customer's current balance */
			return new WP_Error( 'dox_pos_saldo_usado', sprintf( __( 'Part of this store credit (%1$s) was already used: the customer’s balance is %2$s, so it cannot be given back in money.', 'dox-pos' ), dox_pos_money( $credit, $order->get_currency() ), dox_pos_money( $balance, $order->get_currency() ) ) );
		}

		$user = function_exists( 'dox_pos_counter_actor' ) ? dox_pos_counter_actor() : wp_get_current_user();
		// Priorizamos el nombre de la dueña de esa clave de saldo para no pisarlo si el saldo se envió a otro teléfono.
		$name = dox_pos_credit_name( $key );
		if ( '' === $name ) {
			$name = trim( $order->get_formatted_billing_full_name() );
		}
		$num = $order->get_order_number();
		/* translators: %s: order number */
		$credit_note = sprintf( __( 'Order #%s: given back in money instead of store credit', 'dox-pos' ), $num );
		$row_id      = dox_pos_credit_insert( $key, $name, -$credit, 'to_money', $order->get_id(), $credit_note );
		if ( ! $row_id ) {
			return new WP_Error( 'dox_pos_saldo_error', __( 'Could not update the store credit. Try again.', 'dox-pos' ) );
		}

		// Compensación en caso de fallo tras descontar el saldo: usa 'to_money' con monto positivo para que
		// dox_pos_order_returned_credit_rows siga neteando 'return' + 'to_money', y deja rastro si también falla.
		$rollback = function () use ( $key, $name, $credit, $order, $num ) {
			/* translators: %s: order number */
			$comp_note = sprintf( __( 'Order #%s: restored store credit after failed refund to money', 'dox-pos' ), $num );
			$comp_id   = dox_pos_credit_insert( $key, $name, $credit, 'to_money', $order->get_id(), $comp_note );
			if ( ! $comp_id ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fallo crítico de compensación financiera: debe quedar en el log del servidor.
				error_log( sprintf( '[Dox POS] Failed to restore %s store credit to %s after failed credit-to-money on order #%s (ID %d).', $credit, $key, $num, $order->get_id() ) );
				/* translators: 1: amount, 2: phone number */
				$order->add_order_note( sprintf( __( 'Warning: the refund to money failed and the automatic restoration of %1$s to store credit (%2$s) also failed. Adjust the customer’s balance manually.', 'dox-pos' ), dox_pos_money( $credit, $order->get_currency() ), dox_pos_credit_phone_label( $key ) ) );
			}
		};

		$new_refund          = null;
		$deps_refunded       = 0.0;
		$created_dep_refunds = array();
		$quiet               = function () {
			return false;
		};
		try {
			add_filter( 'woocommerce_email_enabled_customer_refunded_order', $quiet );
			add_filter( 'woocommerce_email_enabled_customer_partially_refunded_order', $quiet );
			add_filter( 'woocommerce_order_fully_refunded_status', $quiet );
			try {
				if ( $from_deps > 0 && $dep_orders ) {
					$need_dep = $from_deps;
					foreach ( $dep_orders as $do ) {
						if ( $need_dep <= 0.00001 ) {
							break;
						}
						// Releemos el abono hijo fresco justo antes de reembolsar para evitar carreras con WooCommerce Admin.
						$dep_id = (int) $do['order']->get_id();
						$dep_f  = wc_get_order( $dep_id );
						if ( ! $dep_f instanceof WC_Order || $dep_f->has_status( array( 'cancelled', 'refunded', 'failed' ) ) || $dep_f->get_meta( '_dox_pos_deposit_reversed' ) ) {
							continue;
						}
						$fresh_rem = max( 0.0, round( (float) $dep_f->get_total() - (float) $dep_f->get_total_refunded(), $dec ) );
						$take      = round( min( $need_dep, $fresh_rem ), $dec );
						if ( $take <= 0 ) {
							continue;
						}
						$dref = wc_create_refund(
							array(
								'order_id'       => $dep_id,
								'amount'         => $take,
								/* translators: %s: layaway order number */
								'reason'         => sprintf( __( 'Store credit from layaway #%s given back in money', 'dox-pos' ), $num ),
								'refund_payment' => false,
							)
						);
						if ( is_wp_error( $dref ) || ! $dref instanceof WC_Order_Refund ) {
							throw new Exception( is_wp_error( $dref ) ? $dref->get_error_message() : __( 'Could not create the money refund. Try again.', 'dox-pos' ) );
						}
						$dref->update_meta_data( '_dox_pos_refund_method', $method );
						$dref->update_meta_data( '_dox_pos_seller_name', $user ? (string) $user->display_name : '' );
						$dref->update_meta_data( '_dox_pos_refund_for_order', $order->get_id() );
						$dref->update_meta_data( '_dox_pos_from_credit', (int) $refund->get_id() );
						if ( $shift ) {
							$dref->update_meta_data( '_dox_pos_shift', (int) $shift->id );
						}
						$dref->save();
						$child_o               = wc_get_order( $dep_id );
						$prev_raw              = $child_o instanceof WC_Order ? (string) $child_o->get_meta( '_dox_pos_counter_dep_refunded' ) : '';
						$had_reversed          = $child_o instanceof WC_Order && (bool) $child_o->get_meta( '_dox_pos_deposit_reversed' );
						$created_dep_refunds[] = array(
							'refund'       => $dref,
							'child_id'     => $dep_id,
							'prev_raw'     => $prev_raw,
							'had_reversed' => $had_reversed,
						);
						if ( $child_o instanceof WC_Order ) {
							$c_new = round( (float) $prev_raw + $take, $dec );
							$child_o->update_meta_data( '_dox_pos_counter_dep_refunded', wc_format_decimal( $c_new, $dec ) );
							if ( $c_new + 0.00001 >= (float) $child_o->get_total() ) {
								$child_o->update_meta_data( '_dox_pos_deposit_reversed', 1 );
							}
							$child_o->save_meta_data();
						}
						$deps_refunded = round( $deps_refunded + $take, $dec );
						$need_dep      = round( $need_dep - $take, $dec );
					}
					if ( $deps_refunded + 0.00001 < $from_deps ) {
						throw new Exception( __( 'Could not create the money refund. Try again.', 'dox-pos' ) );
					}
				}
				$new_refund = wc_create_refund(
					array(
						'order_id'       => $order->get_id(),
						'amount'         => $on_parent,
						'reason'         => __( 'Store credit given back in money', 'dox-pos' ),
						'line_items'     => array(),
						'restock_items'  => false,
						'refund_payment' => false,
					)
				);
			} finally {
				remove_filter( 'woocommerce_email_enabled_customer_refunded_order', $quiet );
				remove_filter( 'woocommerce_email_enabled_customer_partially_refunded_order', $quiet );
				remove_filter( 'woocommerce_order_fully_refunded_status', $quiet );
			}
			if ( is_wp_error( $new_refund ) || ! $new_refund instanceof WC_Order_Refund ) {
				throw new Exception( is_wp_error( $new_refund ) ? $new_refund->get_error_message() : __( 'Could not create the money refund. Try again.', 'dox-pos' ) );
			}
			$new_refund->update_meta_data( '_dox_pos_refund_method', $method );
			$new_refund->update_meta_data( '_dox_pos_seller_name', $user ? (string) $user->display_name : '' );
			$new_refund->update_meta_data( '_dox_pos_from_credit', (int) $refund->get_id() );
			if ( $deps_refunded > 0 ) {
				$new_refund->update_meta_data( '_dox_pos_deps_refunded', wc_format_decimal( $deps_refunded, $dec ) );
			}
			if ( $shift ) {
				$new_refund->update_meta_data( '_dox_pos_shift', (int) $shift->id );
			}
			$new_refund->save();

			$refund->update_meta_data( '_dox_pos_credit_moved', (int) $new_refund->get_id() );
			if ( ! $refund->save() ) {
				throw new Exception( esc_html__( 'Could not link the original return.', 'dox-pos' ) );
			}
		} catch ( Throwable $e ) {
			// Si algo falló tras descontar el saldo, deshacemos el reembolso nuevo, los de los abonos hijos y devolvemos el saldo.
			if ( $new_refund instanceof WC_Order_Refund && $new_refund->get_id() > 0 ) {
				$new_refund->delete( true );
				if ( function_exists( 'wc_delete_shop_order_transients' ) ) {
					wc_delete_shop_order_transients( $order->get_id() );
				}
				if ( function_exists( 'clean_post_cache' ) ) {
					clean_post_cache( $order->get_id() );
				}
			}
			foreach ( $created_dep_refunds as $dr ) {
				if ( $dr['refund'] instanceof WC_Order_Refund && $dr['refund']->get_id() > 0 ) {
					$dr['refund']->delete( true );
				}
				$child_o = wc_get_order( $dr['child_id'] );
				if ( $child_o instanceof WC_Order ) {
					if ( '' === $dr['prev_raw'] ) {
						$child_o->delete_meta_data( '_dox_pos_counter_dep_refunded' );
					} else {
						$child_o->update_meta_data( '_dox_pos_counter_dep_refunded', $dr['prev_raw'] );
					}
					if ( ! $dr['had_reversed'] ) {
						$child_o->delete_meta_data( '_dox_pos_deposit_reversed' );
					}
					$child_o->save_meta_data();
				}
				if ( function_exists( 'wc_delete_shop_order_transients' ) ) {
					wc_delete_shop_order_transients( $dr['child_id'] );
				}
				if ( function_exists( 'clean_post_cache' ) ) {
					clean_post_cache( $dr['child_id'] );
				}
			}
			$rollback();
			return new WP_Error( 'dox_pos_reembolso_error', $e->getMessage() ? $e->getMessage() : __( 'Could not create the money refund. Try again.', 'dox-pos' ) );
		}

		// Rebajamos _dox_pos_credit_return_covered en la parte que cubrió esta devolución al saldo,
		// para que una anulación o reembolso total posterior restaure el saldo correcto vía dox_pos_credit_give_back.
		$fresh_order = wc_get_order( $order->get_id() );
		$order       = $fresh_order instanceof WC_Order ? $fresh_order : $order;
		$cov_prev    = (float) $order->get_meta( '_dox_pos_credit_return_covered' );
		if ( $cov_prev > 0 ) {
			$raw_cov = (string) $refund->get_meta( '_dox_pos_credit_return_covered' );
			if ( '' !== $raw_cov ) {
				$refund_covered = round( max( 0.0, (float) $raw_cov ), $dec );
			} else {
				$used_credit    = dox_pos_order_credit_used( $order );
				$paid           = (float) $order->get_total() + $used_credit - dox_pos_order_deposit( $order );
				$refund_covered = ( $used_credit > 0 && $paid > 0 ) ? round( min( $credit, $credit * $used_credit / $paid ), $dec ) : 0.0;
			}
			if ( $refund_covered > 0 ) {
				$new_cov = round( max( 0.0, $cov_prev - $refund_covered ), $dec );
				if ( $new_cov > 0 ) {
					$order->update_meta_data( '_dox_pos_credit_return_covered', wc_format_decimal( $new_cov, $dec ) );
				} else {
					$order->delete_meta_data( '_dox_pos_credit_return_covered' );
				}
				$order->save_meta_data();
			}
		}

		// Invalidamos el resumen cacheado del Panel para que los días pasados reflejen la nueva venta neta.
		if ( function_exists( 'dox_pos_bump_dash_ver' ) ) {
			dox_pos_bump_dash_ver();
		} else {
			update_option( 'dox_pos_dash_ver', (int) get_option( 'dox_pos_dash_ver', 0 ) + 1, false );
		}
		$new_balance = dox_pos_credit_balance( $key, $order_cur );
	} finally {
		dox_pos_credit_unlock( $key );
	}

	$how_map = array(
		'efectivo' => __( 'cash from the drawer', 'dox-pos' ),
		'original' => __( 'same payment method', 'dox-pos' ),
		'none'     => __( 'no money went out (never charged)', 'dox-pos' ),
	);
	/* translators: 1: amount, 2: user, 3: how the money went out */
	$order->add_order_note( sprintf( __( 'Store credit given back in money: %1$s by %2$s (%3$s).', 'dox-pos' ), dox_pos_money( $credit, $order->get_currency() ), $user ? (string) $user->display_name : '', $how_map[ $method ] ) );

	return array(
		'refund'      => (int) $new_refund->get_id(),
		'from_credit' => (int) $refund->get_id(),
		'amount'      => $credit,
		'method'      => $method,
		'balance'     => $new_balance,
		'name'        => $name,
		'phone'       => dox_pos_credit_phone_label( $key ),
	);
}

/* =====================================================================
 * El mensaje a la clienta
 * ===================================================================== */

/**
 * El enlace de WhatsApp (o de mensaje de texto) con el saldo de la clienta escrito.
 *
 * @param string $key La clienta.
 * @return string
 */
function dox_pos_credit_message_url( $key, $currency = null ) {
	$balance = dox_pos_credit_balance( $key, $currency );
	$name    = dox_pos_credit_name( $key );
	$first   = trim( (string) strtok( $name, ' ' ) );
	/* translators: 1: customer first name, 2: shop, 3: balance */
	$text = sprintf( __( 'Hi %1$s, this is %2$s. Your store credit is %3$s: you can use it on your next purchase.', 'dox-pos' ), $first, dox_pos_brand_name(), dox_pos_money( $balance, is_string( $currency ) && '' !== $currency ? $currency : '' ) );
	$text = trim( preg_replace( '/[ \t]+([,.!?])/', '$1', $text ) );
	return dox_pos_message_url( $key, $text );
}

/* =====================================================================
 * La API
 * ===================================================================== */

add_action( 'rest_api_init', 'dox_pos_credit_routes' );
function dox_pos_credit_routes() {
	$ns   = 'dox-pos/v1';
	$perm = 'dox_pos_rest_permission';
	register_rest_route( $ns, '/credit', array( 'methods' => WP_REST_Server::READABLE, 'callback' => 'dox_pos_rest_credit_lookup', 'permission_callback' => $perm ) ); // El saldo de un teléfono, al vender.
	register_rest_route( $ns, '/credit/customers', array( 'methods' => WP_REST_Server::READABLE, 'callback' => 'dox_pos_rest_credit_customers', 'permission_callback' => 'dox_pos_rest_history_permission' ) );
	register_rest_route( $ns, '/credit/customer', array( 'methods' => WP_REST_Server::READABLE, 'callback' => 'dox_pos_rest_credit_customer', 'permission_callback' => 'dox_pos_rest_history_permission' ) );
	register_rest_route( $ns, '/credit/adjust', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => 'dox_pos_rest_credit_adjust', 'permission_callback' => 'dox_pos_rest_history_permission' ) );
	register_rest_route( $ns, '/orders/(?P<id>\d+)/credit', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => 'dox_pos_rest_credit_return', 'permission_callback' => $perm ) );
	register_rest_route( $ns, '/orders/(?P<id>\d+)/credit-to-money', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => 'dox_pos_rest_credit_to_money', 'permission_callback' => 'dox_pos_rest_credit_manage_permission' ) );
}

/**
 * Permiso de administración de tienda para acciones de saldo reservadas a administradores y gerentes (no cajeros).
 *
 * @param WP_REST_Request|null $request La petición.
 * @return true|WP_Error
 */
function dox_pos_rest_credit_manage_permission( $request = null ) {
	$ok = dox_pos_rest_permission( $request );
	if ( true !== $ok ) {
		return $ok;
	}
	if ( ! dox_pos_actor_can( 'manage_woocommerce' ) ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Only administrators and shop managers can do this.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	return true;
}

function dox_pos_rest_credit_lookup( WP_REST_Request $request ) {
	return rest_ensure_response( dox_pos_credit_lookup( (string) $request->get_param( 'phone' ) ) );
}

function dox_pos_rest_credit_customers( WP_REST_Request $request ) {
	return rest_ensure_response( dox_pos_credit_customers( (string) $request->get_param( 'q' ), (int) $request->get_param( 'page' ) ) );
}

function dox_pos_rest_credit_customer( WP_REST_Request $request ) {
	$key = dox_pos_credit_key( (string) $request->get_param( 'phone' ) );
	if ( '' === $key ) {
		return dox_pos_rest_out( new WP_Error( 'dox_pos_telefono', __( 'Write the customer’s phone number.', 'dox-pos' ) ) );
	}
	return rest_ensure_response( dox_pos_credit_customer( $key ) );
}

function dox_pos_rest_credit_adjust( WP_REST_Request $request ) {
	$b = (array) $request->get_json_params();
	return dox_pos_rest_out(
		dox_pos_once(
			'credit_adjust',
			$b['ref'] ?? '',
			fn() => dox_pos_credit_adjust( (string) ( $b['phone'] ?? '' ), (string) ( $b['name'] ?? '' ), $b['amount'] ?? '', (string) ( $b['note'] ?? '' ) )
		)
	);
}

/**
 * Devolver al saldo desde el detalle del pedido: quien administra la tienda (crea saldo, que es
 * dinero de la tienda). En el Mostrador va por su propia devolución, con sus permisos.
 */
function dox_pos_rest_credit_return( WP_REST_Request $request ) {
	if ( ! dox_pos_actor_can( 'manage_woocommerce' ) ) {
		return dox_pos_rest_out( new WP_Error( 'dox_pos_permiso', __( 'Only administrators and shop managers can return an order to store credit.', 'dox-pos' ) ) );
	}
	$order = dox_pos_get_own_order( (int) $request['id'] );
	if ( is_wp_error( $order ) ) {
		return dox_pos_rest_out( $order );
	}
	$b = (array) $request->get_json_params();
	$r = dox_pos_once( 'credit_return_' . $order->get_id(), $b['ref'] ?? '', fn() => dox_pos_credit_return( $order->get_id(), (array) ( $b['lines'] ?? array() ), $b ) );
	if ( is_wp_error( $r ) ) {
		return dox_pos_rest_out( $r );
	}
	$r['order'] = dox_pos_format_order( wc_get_order( $order->get_id() ) );
	return rest_ensure_response( $r );
}

/**
 * Pasar a dinero una devolución que había quedado en saldo a favor: solo administradores y gerentes.
 *
 * @param WP_REST_Request $request La petición.
 * @return WP_REST_Response|WP_Error
 */
function dox_pos_rest_credit_to_money( WP_REST_Request $request ) {
	$order = dox_pos_get_own_order( (int) $request['id'] );
	if ( is_wp_error( $order ) ) {
		return dox_pos_rest_out( $order );
	}
	$b = (array) $request->get_json_params();
	$r = dox_pos_once( 'credit_to_money_' . $order->get_id(), $b['ref'] ?? '', fn() => dox_pos_counter_in_shift( fn() => dox_pos_credit_to_money( $order->get_id(), (int) ( $b['refund'] ?? 0 ), sanitize_key( (string) ( $b['method'] ?? '' ) ) ) ) );
	if ( is_wp_error( $r ) ) {
		return dox_pos_rest_out( $r );
	}
	$r['order'] = dox_pos_format_order( wc_get_order( $order->get_id() ) );
	return rest_ensure_response( $r );
}
