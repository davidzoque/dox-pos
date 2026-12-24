<?php
/**
 * Restaurar un pedido cancelado: vuelve al estado que tenía, sale otra vez del inventario lo que había vuelto y se
 * vuelve a cobrar el saldo a favor que se le había devuelto. O se restaura entero o no se toca nada, y si no se puede,
 * se dice por qué.
 *
 * No es una venta nueva: el estado se guarda sin los avisos de WooCommerce de "cambió de estado", que son los que
 * mandan los correos y los que escuchan los píxeles, la impresora y los avisos de venta nueva. Lo que sí hace falta de
 * esos avisos (existencias, unidades vendidas, cupones, cachés) se pide aquí uno por uno.
 *
 * También vive aquí el candado por pedido (siempre en este orden: pedido, saldo, bolsas), que cuida además los cambios
 * de estado que se hacen desde WooCommerce.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const DOX_POS_CANCELLED_META = '_dox_pos_cancelled'; // En el pedido: de qué estado se canceló, cuándo y si había descontado {status, at, reduced, guess}.
const DOX_POS_RESTORED_META  = '_dox_pos_restored'; // En el pedido: a qué estado lo devolvió la última restauración {status, reduced, guess}, mientras nadie lo cambie.
const DOX_POS_RESTORE_REFS   = '_dox_pos_restore_refs'; // En el pedido: los envíos de la app que ya lo restauraron (las últimas 20). No se borra: un reintento puede llegar tarde.

/* =====================================================================
 * El candado por pedido
 * ===================================================================== */

/**
 * Cuántas veces tiene tomado esta petición el candado de cada pedido (reentrante, como el del saldo).
 *
 * @return array<int,int>
 */
function &dox_pos_order_lock_depth() {
	static $depth = array();
	return $depth;
}

/**
 * Toma el candado de un pedido (espera hasta 10 s).
 *
 * @param int $order_id Pedido.
 * @return bool
 */
function dox_pos_order_lock( $order_id ) {
	global $wpdb;
	$id    = (int) $order_id;
	$depth = &dox_pos_order_lock_depth();
	if ( ! empty( $depth[ $id ] ) ) {
		$depth[ $id ]++;
		return true;
	}
	if ( ! (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', 'dox_pos_order_' . $id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false;
	}
	$depth[ $id ] = 1;
	return true;
}

/**
 * Suelta el candado de un pedido.
 *
 * @param int $order_id Pedido.
 */
function dox_pos_order_unlock( $order_id ) {
	global $wpdb;
	$id    = (int) $order_id;
	$depth = &dox_pos_order_lock_depth();
	if ( empty( $depth[ $id ] ) ) {
		return;
	}
	$depth[ $id ]--;
	if ( $depth[ $id ] <= 0 ) {
		unset( $depth[ $id ] );
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'dox_pos_order_' . $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

/**
 * El pedido como está ahora en la base, sin lo que esta petición (o la caché) recordaba de él ni de sus líneas. Es lo
 * que hay que leer después de esperar un candado: mientras tanto otro pudo cambiarlo.
 *
 * @param int $order_id Pedido.
 * @return WC_Order|null
 */
function dox_pos_order_fresh( $order_id ) {
	$id = (int) $order_id;
	clean_post_cache( $id );
	foreach ( (array) wp_cache_get( 'order-items-' . $id, 'orders' ) as $row ) {
		if ( is_object( $row ) && ! empty( $row->order_item_id ) ) {
			wp_cache_delete( 'item-' . $row->order_item_id, 'order-items' );
		}
	}
	wp_cache_delete( 'order-items-' . $id, 'orders' );
	try {
		if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
		}
		if ( class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore' ) ) {
			$store = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class );
			if ( method_exists( $store, 'clear_cached_data' ) ) {
				$store->clear_cached_data( array( $id ) );
			}
		}
	} catch ( Throwable $e ) {
		unset( $e ); // Sin esas cachés no hay nada que limpiar.
	}
	$order = wc_get_order( $id );
	if ( ! $order instanceof WC_Order ) {
		return null;
	}
	$order->read_meta_data( true );
	foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) {
		$item->read_meta_data( true );
	}
	return $order;
}

/* =====================================================================
 * Los cambios de estado que no pasan por la caja (WooCommerce, su API, otro plugin)
 * ===================================================================== */

// WooCommerce mira si el pedido ya descontó, mueve las existencias y después lo apunta: dos cancelaciones a la vez del
// mismo pedido leen lo mismo y devuelven las unidades dos veces. Con el candado, la segunda espera y vuelve a leer. Al
// cancelar cubre también el saldo a favor (prioridad 20, includes/credit.php).
foreach ( array( 'cancelled', 'pending', 'failed', 'processing', 'on-hold', 'completed' ) as $dox_pos_st ) {
	add_action( 'woocommerce_order_status_' . $dox_pos_st, 'dox_pos_order_hook_lock', 'cancelled' === $dox_pos_st ? 1 : 8 );
	add_action( 'woocommerce_order_status_' . $dox_pos_st, 'dox_pos_order_hook_unlock', 'cancelled' === $dox_pos_st ? 25 : 12 );
}
add_action( 'woocommerce_payment_complete', 'dox_pos_order_hook_lock', 8 );
add_action( 'woocommerce_payment_complete', 'dox_pos_order_hook_unlock', 12 );
unset( $dox_pos_st );

/**
 * @param int $order_id Pedido que cambia de estado.
 */
function dox_pos_order_hook_lock( $order_id ) {
	global $wpdb;
	$id    = (int) $order_id;
	$depth = &dox_pos_order_lock_depth();
	$mine  = ! empty( $depth[ $id ] ); // Lo está cambiando la caja, que ya lo leyó con el candado puesto.
	// Sin candado se sigue como siempre: el cambio de estado ya está guardado y frenarlo aquí dejaría las unidades sin mover.
	$suppress = $wpdb->suppress_errors( true );
	$got      = dox_pos_order_lock( $id );
	$wpdb->suppress_errors( $suppress );
	$GLOBALS['dox_pos_order_hook_locks'][ $id ][] = $got;
	if ( $mine ) {
		return;
	}
	// Mientras se esperaba, la caja pudo restaurar (o cancelar) el pedido: este cambio ya no es el que vale, y mover las
	// existencias por él dejaría un pedido vivo sin descontar, o uno cancelado descontado.
	$order = dox_pos_order_fresh( $id );
	$hook  = current_action();
	$undo  = in_array( $hook, array( 'woocommerce_order_status_cancelled', 'woocommerce_order_status_pending', 'woocommerce_order_status_failed' ), true );
	if ( $order && $order->has_status( $undo ? array( 'processing', 'on-hold', 'completed', 'enviado' ) : array( 'cancelled', 'refunded', 'trash' ) ) ) {
		$fn = $undo ? 'wc_maybe_increase_stock_levels' : 'wc_maybe_reduce_stock_levels';
		if ( remove_action( $hook, $fn ) ) {
			$GLOBALS['dox_pos_order_hook_skipped'][ $id ][] = array( $hook, $fn );
		}
	}
}

/**
 * @param int $order_id Pedido que cambia de estado.
 */
function dox_pos_order_hook_unlock( $order_id ) {
	$id = (int) $order_id;
	foreach ( $GLOBALS['dox_pos_order_hook_skipped'][ $id ] ?? array() as $skipped ) { // Solo para este pedido: puede haber más en la misma petición.
		add_action( $skipped[0], $skipped[1] );
	}
	unset( $GLOBALS['dox_pos_order_hook_skipped'][ $id ] );
	if ( ! empty( $GLOBALS['dox_pos_order_hook_locks'][ $id ] ) && array_pop( $GLOBALS['dox_pos_order_hook_locks'][ $id ] ) ) {
		dox_pos_order_unlock( $id );
	}
}

add_action( 'woocommerce_order_status_cancelled', 'dox_pos_cancel_remember', 2, 3 ); // Antes de que vuelvan las existencias.
/**
 * Apunta de qué estado se cancela el pedido, para poder restaurarlo tal cual.
 *
 * Al restaurar, el pedido pasa un instante por "pendiente": si WooCommerce lo leyó justo ahí y lo cancela después, dirá
 * que venía de pendiente. Vale el estado al que lo devolvió la restauración.
 *
 * @param int           $order_id   Pedido.
 * @param WC_Order|null $order      El pedido.
 * @param array         $transition {from, to, note, manual}.
 */
function dox_pos_cancel_remember( $order_id, $order = null, $transition = array() ) {
	$from  = is_array( $transition ) ? (string) ( $transition['from'] ?? '' ) : '';
	$order = wc_get_order( (int) $order_id );
	// Si ya está apuntado es la segunda de dos cancelaciones a la vez: vale lo de la primera, que vio las unidades fuera.
	if ( ! $order instanceof WC_Order || ! $order->has_status( 'cancelled' ) || ! dox_pos_restore_status_ok( $from ) || $order->get_meta( DOX_POS_CANCELLED_META ) ) {
		return;
	}
	$last = $order->get_meta( DOX_POS_RESTORED_META );
	$last = 'pending' === $from && is_array( $last ) && dox_pos_restore_status_ok( $last['status'] ?? '' ) ? $last : null;
	$order->update_meta_data(
		DOX_POS_CANCELLED_META,
		array(
			'status'  => $last ? (string) $last['status'] : $from,
			'at'      => time(),
			'reduced' => $order->get_data_store()->get_stock_reduced( $order->get_id() ) || ( $last && ! empty( $last['reduced'] ) ), // Si la restauración no se completó, ya habían vuelto.
			'guess'   => $last && ! empty( $last['guess'] ),
		)
	);
	$order->save_meta_data();
}

add_action( 'woocommerce_order_status_changed', 'dox_pos_cancel_forget', 5, 3 );
/**
 * Alguien cambió el estado de verdad: el que dejó la última restauración ya no vale. Y si lo sacó de cancelado a mano,
 * tampoco lo que se apuntó al cancelarlo.
 *
 * @param int    $order_id Pedido.
 * @param string $from     Estado anterior.
 * @param string $to       Estado nuevo.
 */
function dox_pos_cancel_forget( $order_id, $from, $to ) {
	$order = wc_get_order( (int) $order_id );
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	$old = array( DOX_POS_RESTORED_META );
	if ( 'cancelled' === $from && ! in_array( $to, array( 'cancelled', 'trash' ), true ) ) {
		$old[] = DOX_POS_CANCELLED_META;
	}
	$old = array_filter( $old, fn( $key ) => (bool) $order->get_meta( $key ) );
	if ( $old ) {
		array_map( array( $order, 'delete_meta_data' ), $old );
		$order->save_meta_data();
	}
}

/* =====================================================================
 * A qué estado vuelve
 * ===================================================================== */

/**
 * ¿Es un estado al que se puede volver? Los de la tienda, menos los que no son un pedido vivo.
 *
 * @param string $status Estado, sin "wc-".
 * @return bool
 */
function dox_pos_restore_status_ok( $status ) {
	return '' !== (string) $status && ! in_array( $status, array( 'cancelled', 'refunded', 'trash', 'checkout-draft' ), true ) && array_key_exists( 'wc-' . $status, wc_get_order_statuses() );
}

/**
 * Cómo dice WooCommerce que un pedido cambió de estado y cómo se llama cada estado, en todos los idiomas instalados. Se
 * lee de los archivos de idioma, sin cambiar el de la petición: la caja lo lleva fijado (dox_pos_force_locale) y
 * switch_to_locale() no lo mueve.
 *
 * @return array {phrases: string[], names: array<string,string>} Las frases, con %1$s y %2$s; y nombre => estado, sin
 *               los que en dos idiomas significan estados distintos.
 */
function dox_pos_order_status_words() {
	static $words = null;
	if ( null !== $words ) {
		return $words;
	}
	$phrase = 'Order status changed from %1$s to %2$s.';
	$core   = array(
		'Pending payment' => 'pending',
		'Processing'      => 'processing',
		'On hold'         => 'on-hold',
		'Completed'       => 'completed',
		'Cancelled'       => 'cancelled',
		'Refunded'        => 'refunded',
		'Failed'          => 'failed',
	);
	$names  = array( 'Shipped' => array( 'enviado' ) ) + array_map( fn( $st ) => array( $st ), $core );
	foreach ( wc_get_order_statuses() as $key => $name ) { // El idioma de ahora, con los estados y los nombres propios de la tienda.
		$names[ $name ][] = substr( $key, 3 );
	}
	$phrases = array( $phrase, __( 'Order status changed from %1$s to %2$s.', 'woocommerce' ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch, WordPress.WP.I18n.MissingTranslatorsComment -- El texto es de WooCommerce.

	$texts = array( 'woocommerce' => array( $phrase => '' ), 'dox-pos' => array( "order status\4Shipped" => 'enviado' ) );
	foreach ( $core as $name => $st ) {
		$texts['woocommerce'][ "Order status\4" . $name ] = $st;
	}
	$dirs   = array( WP_LANG_DIR . '/plugins/', WP_LANG_DIR . '/woocommerce/', WP_LANG_DIR . '/loco/plugins/', WC_ABSPATH . 'i18n/languages/', DOX_POS_PATH . 'languages/' );
	$dirs[] = defined( 'DOX_POS_PRO_PATH' ) ? DOX_POS_PRO_PATH . 'languages/dox-pos/' : '';
	foreach ( array_filter( $dirs ) as $dir ) {
		foreach ( $texts as $domain => $wanted ) {
			$files = array();
			foreach ( array( '.mo', '.l10n.php' ) as $ext ) { // Si están los dos, el .l10n.php, como WordPress.
				foreach ( (array) glob( $dir . $domain . '-*' . $ext ) as $file ) {
					$files[ substr( $file, 0, -strlen( $ext ) ) ] = $file;
				}
			}
			foreach ( $files as $file ) {
				$mo = WP_Translation_File::create( $file );
				foreach ( $mo && ! $mo->error() ? $wanted : array() as $text => $st ) {
					$said = $mo->translate( $text );
					if ( ! is_string( $said ) || '' === $said ) {
						continue;
					}
					if ( '' === $st ) {
						$phrases[] = $said;
					} else {
						$names[ $said ][] = $st;
					}
				}
			}
		}
	}
	$words = array( 'phrases' => array_values( array_unique( $phrases ) ), 'names' => array() );
	foreach ( $names as $name => $sts ) {
		if ( 1 === count( array_unique( $sts ) ) ) {
			$words['names'][ html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) ] = $sts[0];
		}
	}
	return $words;
}

/**
 * De qué estado se canceló un pedido de antes de la 0.75.0, por la nota que deja WooCommerce en cada cambio ("El
 * estado del pedido cambió de Procesando a Cancelado"), en el idioma de quien lo canceló. La frase y los nombres
 * pueden venir en idiomas distintos: con la caja en español y sin el paquete de WooCommerce, dice "from Enviado to Cancelled".
 *
 * @param WC_Order $order Pedido.
 * @return array|null {status, at}
 */
function dox_pos_restore_from_notes( $order ) {
	$words = dox_pos_order_status_words();
	foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id(), 'type' => 'internal', 'orderby' => 'id', 'order' => 'DESC' ) ) as $n ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $n->content ), ENT_QUOTES, 'UTF-8' );
		foreach ( $words['phrases'] as $phrase ) {
			$regex = strtr( preg_quote( html_entity_decode( $phrase, ENT_QUOTES, 'UTF-8' ), '/' ), array( preg_quote( '%1$s', '/' ) => '(?<from>.+?)', preg_quote( '%2$s', '/' ) => '(?<to>.+?)' ) );
			if ( false === strpos( $regex, '<from>' ) || false === strpos( $regex, '<to>' ) || ! preg_match( '/' . $regex . '\s*$/u', $text, $m ) ) {
				continue;
			}
			// El último cambio de estado es el que vale: si no se entiende, no se usa uno más viejo.
			$st = $words['names'][ $m['from'] ] ?? '';
			return dox_pos_restore_status_ok( $st ) && 'cancelled' === ( $words['names'][ $m['to'] ] ?? '' ) ? array( 'status' => $st, 'at' => $n->date_created ? $n->date_created->getTimestamp() : 0 ) : null;
		}
	}
	return null;
}

/**
 * A qué estado vuelve un pedido cancelado. Los de antes de la 0.75.0 no lo tienen apuntado: se mira en sus notas y, si
 * tampoco está, se toma el más prudente que cuadre con lo que se sabe de él y se avisa (guess).
 *
 * @param WC_Order $order Pedido.
 * @return array {status, at (0 si no se sabe), reduced, guess, known: si estaba apuntado}
 */
function dox_pos_restore_plan( $order ) {
	$m = $order->get_meta( DOX_POS_CANCELLED_META );
	if ( is_array( $m ) && dox_pos_restore_status_ok( $m['status'] ?? '' ) ) {
		return array( 'status' => (string) $m['status'], 'at' => (int) ( $m['at'] ?? 0 ), 'reduced' => ! empty( $m['reduced'] ), 'guess' => ! empty( $m['guess'] ), 'known' => true );
	}
	$note = dox_pos_restore_from_notes( $order );
	if ( $note ) {
		$status = $note['status'];
	} elseif ( dox_pos_is_layaway( $order ) && '' !== (string) $order->get_meta( '_dox_pos_hold_until' ) ) {
		$status = 'on-hold'; // Un apartado sin terminar de pagar: al pagarse se le quita el plazo.
	} elseif ( $order->get_date_completed() ) {
		$status = 'completed';
	} elseif ( $order->get_date_paid() ) {
		$status = 'processing';
	} else {
		$status = 'on-hold'; // Sin rastro de pago: guarda las unidades y no cuenta como vendido.
	}
	return array(
		'status'  => $status,
		'at'      => $note ? (int) $note['at'] : 0,
		'reduced' => in_array( $status, array( 'processing', 'on-hold', 'completed', 'enviado' ), true ),
		'guess'   => ! $note,
		'known'   => false,
	);
}

/**
 * ¿Puede esta persona cancelar un pedido que está en ese estado? La misma regla para cancelarlo y para restaurarlo.
 * El rol Caja, lo abierto de la caja; lo enviado o entregado y los pedidos web ya pagados, solo quien administra.
 *
 * @param WC_Order $order  Pedido.
 * @param string   $status El estado que tiene, o al que volvería.
 * @return bool
 */
function dox_pos_can_cancel_from( $order, $status ) {
	if ( dox_pos_actor_can( 'manage_woocommerce' ) ) {
		return true;
	}
	if ( ! in_array( $status, array( 'pending', 'on-hold', 'failed', 'processing' ), true ) ) {
		return false;
	}
	return DOX_POS_VIA === $order->get_created_via() || 'processing' !== $status || 'cod' === $order->get_payment_method();
}

/**
 * ¿Puede esta persona restaurarlo? Si el estado al que vuelve es una suposición, solo quien administra: pudo estar
 * enviado, y volvería a salir en la lista de por enviar.
 *
 * @param WC_Order $order Pedido.
 * @param array    $plan  Lo que devuelve dox_pos_restore_plan().
 * @return bool
 */
function dox_pos_can_restore_to( $order, $plan ) {
	return dox_pos_actor_can( 'manage_woocommerce' ) || ( ! $plan['guess'] && dox_pos_can_cancel_from( $order, $plan['status'] ) );
}

/**
 * ¿Se le ofrece Restaurar? (El botón de la lista y del detalle; lo demás se comprueba al abrirlo y al hacerlo.)
 *
 * @param WC_Order $order Pedido.
 * @return bool
 */
function dox_pos_can_restore( $order ) {
	if ( ! $order->has_status( 'cancelled' ) || $order->get_meta( '_dox_pos_layaway_of' ) ) {
		return false;
	}
	// A quien administra le vale cualquier estado: no hace falta buscarlo en las notas de cada pedido de la lista.
	return dox_pos_actor_can( 'manage_woocommerce' ) || dox_pos_can_restore_to( $order, dox_pos_restore_plan( $order ) );
}

/* =====================================================================
 * Lo que hay que comprobar
 * ===================================================================== */

/**
 * Las líneas con producto que tienen que volver a salir del inventario. Una que sigue como descontada
 * (_reduced_stock) no entra: sus unidades no llegaron a volver al cancelar.
 *
 * @param WC_Order $order Pedido.
 * @return array [ [product: WC_Product|null, qty, item] ]
 */
function dox_pos_restore_lines( $order ) {
	$lines = array();
	foreach ( $order->get_items() as $item ) {
		// Del producto o la talla que ya no existe, WooCommerce lee un 0 (y de la talla borrada devuelve el padre): se mira lo guardado.
		$pid = (int) wc_get_order_item_meta( $item->get_id(), '_product_id' );
		$vid = (int) wc_get_order_item_meta( $item->get_id(), '_variation_id' );
		if ( ! $item instanceof WC_Order_Item_Product || ! $pid || (float) $item->get_meta( '_reduced_stock' ) > 0 ) {
			continue;
		}
		$p       = $item->get_product_id() === $pid && $item->get_variation_id() === $vid ? $item->get_product() : null;
		$lines[] = array( 'product' => $p ? $p : null, 'qty' => (int) $item->get_quantity(), 'item' => $item );
	}
	return $lines;
}

/**
 * ¿Falta algo para restaurarlo? Mira todas las líneas y dice todo lo que falta de una vez.
 *
 * @param array $lines Lo que devuelve dox_pos_restore_lines().
 * @return WP_Error|null
 */
function dox_pos_restore_stock_problem( $lines ) {
	$msgs = array();
	$by   = array(); // El mismo producto en dos líneas se suma.
	foreach ( $lines as $l ) {
		if ( ! $l['product'] ) {
			/* translators: %s: product */
			$msgs[] = sprintf( __( '%s no longer exists in the store.', 'dox-pos' ), $l['item']->get_name() );
			continue;
		}
		$id        = (int) $l['product']->get_id();
		$by[ $id ] = array( 'product' => $l['product'], 'qty' => ( $by[ $id ]['qty'] ?? 0 ) + $l['qty'] );
	}
	foreach ( $by as $l ) {
		$err = dox_pos_stock_problem( $l['product'], $l['qty'] );
		if ( $err ) {
			$msgs[] = $err->get_error_message();
		}
	}
	if ( ! $msgs ) {
		$err = dox_pos_shared_stock_problem( array_values( $by ) );
		if ( $err ) {
			$msgs[] = $err->get_error_message();
		}
	}
	/* translators: %s: what is missing, one sentence per product */
	return $msgs ? new WP_Error( 'dox_pos_sin_stock', sprintf( __( 'The order was not restored. %s', 'dox-pos' ), implode( ' ', array_unique( $msgs ) ) ) ) : null;
}

/**
 * El saldo a favor que hay que mover al restaurar: lo que se le devolvió al cancelar (vuelve a gastarse) y lo que se
 * le quitó de un abono (vuelve a tenerlo).
 *
 * @param WC_Order $order Pedido.
 * @return array {use: float, deposit: float}
 */
function dox_pos_restore_credit( $order ) {
	return array(
		'use'     => (float) $order->get_meta( '_dox_pos_credit_restored' ),
		'deposit' => $order->get_meta( '_dox_pos_deposit_reversed' ) ? dox_pos_order_deposit( $order ) : 0.0,
	);
}

/**
 * ¿El dinero ya siguió otro camino? Entonces no se restaura: se duplicaría o se perdería.
 *
 * @param WC_Order $order Pedido.
 * @param array    $plan  Lo que devuelve dox_pos_restore_plan().
 * @return WP_Error|null
 */
function dox_pos_restore_money_problem( $order, $plan ) {
	if ( (float) $order->get_total_refunded() > 0 || $order->get_refunds() || $order->get_meta( '_dox_pos_return_reversed' ) ) {
		return new WP_Error( 'dox_pos_reembolsado', __( 'This order has a refund, so it cannot be restored. Record a new sale instead.', 'dox-pos' ) );
	}
	if ( dox_pos_order_layaway_deposits_refunded( $order ) > 0 || dox_pos_order_layaway_deps_already_out( $order ) > 0 ) {
		return new WP_Error( 'dox_pos_reembolsado', __( 'The deposits of this layaway were already given back in money, so it cannot be restored. Record a new layaway instead.', 'dox-pos' ) );
	}
	$credit = dox_pos_restore_credit( $order );
	if ( $credit['use'] > 0 ) {
		$cur     = $order->get_currency();
		$balance = dox_pos_credit_balance( (string) $order->get_meta( '_dox_pos_credit_key' ), dox_pos_credit_currency( $order->get_id() ) );
		if ( $balance + $credit['deposit'] + 0.00001 < $credit['use'] ) {
			/* translators: 1: credit given back when the order was cancelled, 2: balance */
			return new WP_Error( 'dox_pos_saldo_usado', sprintf( __( 'When this order was cancelled, %1$s went back to the customer’s store credit and part of it was already spent: %2$s is left. It cannot be restored.', 'dox-pos' ), dox_pos_money( $credit['use'], $cur ), dox_pos_money( $balance, $cur ) ) );
		}
	}
	// Una venta del Mostrador cancelada antes del cierre no está en las cuentas de ese cierre, que ya no cambian. La
	// cancelada después sí está: al restaurarla vuelve a cuadrar.
	$shift = (int) $order->get_meta( '_dox_pos_shift' );
	$shift = $shift ? dox_pos_counter_get_shift( $shift ) : null;
	if ( $shift && 'open' !== $shift->status && $plan['at'] <= (int) strtotime( $shift->closed_at . ' UTC' ) ) {
		return new WP_Error( 'dox_pos_caja_cerrada', __( 'This sale was cancelled before the till was closed, so its money is not in that closing. Record it again as a new sale.', 'dox-pos' ) );
	}
	return null;
}

/**
 * Las horas del plazo nuevo si el apartado ya se venció: el de los ajustes, contado desde ahora. Con el plazo viejo se
 * volvería a cancelar en el acto. Null si no hace falta: no vence, o todavía le queda tiempo y conserva el suyo.
 *
 * @param WC_Order $order Pedido.
 * @param array    $plan  Lo que devuelve dox_pos_restore_plan().
 * @return int|null
 */
function dox_pos_restore_new_deadline( $order, $plan ) {
	$until = (int) $order->get_meta( '_dox_pos_hold_until' );
	return $until > 0 && $until <= time() && dox_pos_is_layaway( $order ) && in_array( $plan['status'], DOX_POS_OPEN, true ) ? dox_pos_hold_default_hours() : null;
}

/**
 * Lo que se le dice a la persona antes de restaurar: a qué estado vuelve y qué se mueve, o por qué no se puede.
 *
 * @param WC_Order $order Pedido.
 * @return array|null {ok: bool, text: string}. Null si no se le ofrece.
 */
function dox_pos_restore_info( $order ) {
	if ( ! dox_pos_can_restore( $order ) ) {
		return null;
	}
	$plan  = dox_pos_restore_plan( $order );
	$lines = dox_pos_restore_lines( $order );
	$err   = dox_pos_restore_money_problem( $order, $plan );
	$err   = $err ? $err : dox_pos_restore_stock_problem( $lines );
	if ( $err ) {
		return array( 'ok' => false, 'text' => $err->get_error_message() );
	}
	$caja = 'caja' === dox_pos_order_origin( $order );
	/* translators: 1: order number, 2: order status */
	$text = array( sprintf( __( 'Restore order #%1$s? It goes back to “%2$s”.', 'dox-pos' ), $order->get_order_number(), dox_pos_order_status_look( $plan['status'], $caja )[1] ) );
	if ( $plan['guess'] ) {
		$text[] = __( 'Its previous status was not saved, so this is the safest one: check it afterwards.', 'dox-pos' );
	}
	if ( $lines && $plan['reduced'] ) {
		$text[] = __( 'Its units go out of the stock again.', 'dox-pos' );
	}
	$credit = dox_pos_restore_credit( $order );
	if ( $credit['use'] > 0 ) {
		/* translators: %s: amount */
		$text[] = sprintf( __( '%s of the customer’s store credit is used again.', 'dox-pos' ), dox_pos_money( $credit['use'], $order->get_currency() ) );
	}
	if ( $credit['deposit'] > 0 ) {
		/* translators: %s: amount */
		$text[] = sprintf( __( '%s goes back to the customer’s store credit.', 'dox-pos' ), dox_pos_money( $credit['deposit'], $order->get_currency() ) );
	}
	if ( in_array( $plan['status'], DOX_POS_SOLD, true ) && (float) $order->get_total() > 0 && ( 'cod' !== $order->get_payment_method() || 'completed' === $plan['status'] ) ) {
		/* translators: %s: amount */
		$text[] = sprintf( __( 'It counts as paid again (%s): if you gave the money back, do not restore it.', 'dox-pos' ), dox_pos_money( (float) $order->get_total(), $order->get_currency() ) );
	}
	$hours = dox_pos_restore_new_deadline( $order, $plan );
	if ( null !== $hours ) {
		$text[] = __( 'Its deadline had passed, so it gets a new one.', 'dox-pos' ) . ' ' . dox_pos_deadline_phrase( $hours );
	}
	return array( 'ok' => true, 'text' => implode( ' ', $text ) );
}

/* =====================================================================
 * Restaurar
 * ===================================================================== */

/**
 * Cambia el estado de un pedido sin los avisos de WooCommerce (ni correos, ni píxeles, ni avisos de venta nueva) y sin
 * tocar las fechas de pago y de entrega que ya tenía.
 *
 * @param WC_Order $order  Pedido.
 * @param string   $status Estado, sin "wc-".
 */
function dox_pos_order_set_status_quietly( $order, $status ) {
	$paid = $order->get_date_paid( 'edit' );
	$done = $order->get_date_completed( 'edit' );
	$order->set_status( $status );
	$order->set_date_paid( $paid );
	if ( $done || 'completed' !== $status ) {
		$order->set_date_completed( $done );
	}
	// Lo que haría que WooCommerce avise al guardar. No hay otra forma de quitarlo desde fuera.
	Closure::bind(
		function () {
			$this->status_transition = false;
		},
		$order,
		WC_Order::class
	)();
	$order->save();
}

/**
 * Restaura un pedido cancelado. Se llama con el candado del pedido y el de su saldo puestos (dox_pos_order_action) y
 * con el pedido recién leído.
 *
 * @param WC_Order $order Pedido.
 * @param string   $ref   Referencia del envío (la app). Si ese envío ya lo restauró, no se hace nada: aunque después
 *                        se haya enviado o cancelado otra vez.
 * @return string|WP_Error Un aviso para la persona ('' si todo salió bien).
 */
function dox_pos_restore_order( $order, $ref = '' ) {
	global $wpdb;
	if ( '' !== $ref && in_array( $ref, (array) $order->get_meta( DOX_POS_RESTORE_REFS ), true ) ) {
		return '';
	}
	// Con el turno abierto, que no se cierre la caja a la mitad: el cierre lo contaría a medias.
	$shift = (int) $order->get_meta( '_dox_pos_shift' );
	$shift = $shift ? dox_pos_counter_get_shift( $shift ) : null;
	$lock  = $shift && 'open' === $shift->status ? 'dox_pos_shift_' . $shift->register : '';
	if ( '' !== $lock && ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return new WP_Error( 'dox_pos_ocupado', __( 'The till is being updated on another device. Try again in a moment.', 'dox-pos' ) );
	}
	try {
		return dox_pos_restore_order_locked( $order, $ref );
	} finally {
		if ( '' !== $lock ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}

/**
 * El trabajo de dox_pos_restore_order(), ya con todos los candados.
 *
 * @param WC_Order $order Pedido.
 * @param string   $ref   Referencia del envío.
 * @return string|WP_Error
 */
function dox_pos_restore_order_locked( $order, $ref = '' ) {
	$id = $order->get_id();
	if ( ! $order->has_status( 'cancelled' ) ) {
		return new WP_Error( 'dox_pos_estado', __( 'Only a cancelled order can be restored.', 'dox-pos' ) );
	}
	$of = (int) $order->get_meta( '_dox_pos_layaway_of' );
	if ( $of ) {
		/* translators: %d: layaway order number */
		return new WP_Error( 'dox_pos_estado', sprintf( __( 'This is a deposit on layaway #%d. Record a new deposit on the layaway instead.', 'dox-pos' ), $of ) );
	}
	$plan  = dox_pos_restore_plan( $order );
	$store = $order->get_data_store();
	$out   = (bool) $store->get_stock_reduced( $id );
	// Cancelado hace un momento desde otro sitio y sin apuntar todavía, o con las unidades aún por volver: se está cancelando ahora mismo.
	$changed = $order->get_date_modified() ? $order->get_date_modified()->getTimestamp() : 0;
	if ( ( ! $plan['known'] || $out ) && $changed > time() - MINUTE_IN_SECONDS ) {
		return new WP_Error( 'dox_pos_ocupado', __( 'This order is being updated on another device. Try again in a moment.', 'dox-pos' ) );
	}
	if ( ! dox_pos_can_restore_to( $order, $plan ) ) {
		return new WP_Error( 'dox_pos_permiso', __( 'Only administrators and shop managers can restore this order.', 'dox-pos' ) );
	}
	$lines = dox_pos_restore_lines( $order );
	$err   = dox_pos_restore_money_problem( $order, $plan );
	$err   = $err ? $err : dox_pos_restore_stock_problem( $lines );
	if ( $err ) {
		return $err;
	}

	// Las unidades se reservan como en una venta: con el pedido pendiente, que es cuando su reserva cuenta para los demás.
	$hide = function ( $items, $o ) use ( $id ) { // Lo que nunca volvió al inventario no se reserva otra vez.
		return $o->get_id() !== $id ? $items : array_filter( $items, fn( $i ) => ! $i instanceof WC_Order_Item_Product || (float) $i->get_meta( '_reduced_stock' ) <= 0 );
	};
	$err = null;
	$order->update_meta_data( DOX_POS_RESTORED_META, array( 'status' => $plan['status'], 'reduced' => $plan['reduced'], 'guess' => $plan['guess'] ) ); // Por si WooCommerce lo lee ahora mismo (dox_pos_cancel_remember).
	dox_pos_order_set_status_quietly( $order, 'pending' );
	add_filter( 'woocommerce_order_get_items', $hide, 10, 2 );
	try {
		$ok  = $lines ? dox_pos_reserve_stock( $order, $lines ) : true;
		$err = is_wp_error( $ok ) ? $ok : dox_pos_restore_charge_credit( $order );
	} catch ( Throwable $e ) {
		error_log( sprintf( '[Dox POS] Failed to restore order #%d: %s', $id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		$err = new WP_Error( 'dox_pos_no_restaurado', __( 'The order could not be restored. Try again.', 'dox-pos' ) );
	} finally {
		remove_filter( 'woocommerce_order_get_items', $hide );
	}
	if ( $err ) {
		wc_release_stock_for_order( $order );
		dox_pos_order_set_status_quietly( $order, 'cancelled' );
		return $err;
	}

	$lost = false;
	if ( $plan['reduced'] ) {
		if ( $out ) { // Una cancelación que se cortó a medias: solo salen las líneas que sí habían vuelto.
			$store->set_stock_reduced( $id, false );
		}
		$caja   = DOX_POS_VIA === $order->get_created_via();
		$reason = $caja ? ( 'on-hold' === $plan['status'] ? 'hold' : 'sale' ) : ( in_array( dox_pos_order_origin( $order ), array( 'web', 'otro' ), true ) ? 'web' : 'sale' );
		$ctx    = dox_pos_stock_context( $reason, $id, __( 'Order restored', 'dox-pos' ) );
		$mails  = array( 'low_stock', 'no_stock', 'backorder' ); // Los correos de "quedan pocas" y "agotado".
		foreach ( $mails as $m ) {
			add_filter( 'woocommerce_should_send_' . $m . '_notification', '__return_false', 99 );
		}
		$watch = function ( $item, $change ) use ( &$lost ) {
			$lost = $lost || dox_pos_stock_lost( $change['product']->get_stock_managed_by_id() );
		};
		add_action( 'woocommerce_reduce_order_item_stock', $watch, 4, 2 );
		try {
			wc_maybe_reduce_stock_levels( $id );
		} finally {
			dox_pos_stock_turn_end(); // Por si algo cortó el descuento.
			remove_action( 'woocommerce_reduce_order_item_stock', $watch, 4 );
			foreach ( $mails as $m ) {
				remove_filter( 'woocommerce_should_send_' . $m . '_notification', '__return_false', 99 );
			}
			dox_pos_stock_context_end( $ctx );
		}
	}

	$order = dox_pos_order_fresh( $id );
	$order->delete_meta_data( DOX_POS_CANCELLED_META );
	$order->update_meta_data( DOX_POS_RESTORED_META, array( 'status' => $plan['status'], 'reduced' => $plan['reduced'], 'guess' => false ) ); // Ya es su estado de verdad.
	if ( '' !== $ref ) { // Con el estado, en el mismo guardado: o quedan los dos o ninguno.
		$order->update_meta_data( DOX_POS_RESTORE_REFS, array_slice( array_merge( array_filter( (array) $order->get_meta( DOX_POS_RESTORE_REFS ) ), array( $ref ) ), -20 ) );
	}
	dox_pos_order_set_status_quietly( $order, $plan['status'] );
	if ( 'pending' !== $plan['status'] ) {
		wc_release_stock_for_order( $order ); // Sin pagar, la reserva se queda: es la que da WooCommerce mientras paga.
	}

	/* translators: 1: who restored it, 2: order status */
	$note  = array( sprintf( __( 'Order restored from the register by %1$s. Status: %2$s.', 'dox-pos' ), dox_pos_actor()->display_name, dox_pos_order_status_look( $plan['status'], 'caja' === dox_pos_order_origin( $order ) )[1] ) );
	$hours = dox_pos_restore_new_deadline( $order, $plan );
	if ( null !== $hours ) {
		dox_pos_layaway_set_deadline( $order, $hours );
		$note[] = __( 'Its deadline had passed, so it gets a new one.', 'dox-pos' ) . ' ' . dox_pos_deadline_phrase( $hours );
	} elseif ( in_array( $plan['status'], DOX_POS_OPEN, true ) && dox_pos_is_layaway( $order ) && (int) $order->get_meta( '_dox_pos_hold_until' ) > time() ) {
		as_unschedule_all_actions( 'dox_pos_release_hold', array( 'order_id' => $id ), 'dox-pos' );
		as_schedule_single_action( (int) $order->get_meta( '_dox_pos_hold_until' ), 'dox_pos_release_hold', array( 'order_id' => $id ), 'dox-pos' );
	}
	if ( $plan['guess'] ) {
		$note[] = __( 'Its previous status was not saved, so this is the safest one: check it afterwards.', 'dox-pos' );
	}
	$order->add_order_note( implode( ' ', $note ) );

	// Lo que WooCommerce y la caja hacen con el aviso que aquí no se lanzó.
	if ( in_array( $plan['status'], array( 'processing', 'on-hold', 'completed', 'enviado' ), true ) ) {
		wc_update_total_sales_counts( $id );
	}
	wc_update_coupon_usage_counts( $id );
	if ( class_exists( '\Automattic\WooCommerce\Caches\OrderCountCache' ) ) {
		( new \Automattic\WooCommerce\Caches\OrderCountCache() )->flush( 'shop_order' );
	}
	dox_pos_history_forget_cache();
	dox_pos_dash_ver_on_order_status( $id, 'cancelled', $plan['status'], $order );
	return $lost ? __( 'Order restored, but the stock of one of its products could not go down. Its notes say which one.', 'dox-pos' ) : '';
}

/**
 * Vuelve a gastar el saldo que se devolvió al cancelar y devuelve el abono que se había quitado. Cada movimiento borra
 * su marca al momento: si algo falla después y se repite, no se cobra dos veces.
 *
 * @param WC_Order $order Pedido, con el candado del saldo puesto.
 * @return WP_Error|null
 */
function dox_pos_restore_charge_credit( $order ) {
	$credit = dox_pos_restore_credit( $order );
	$key    = (string) $order->get_meta( '_dox_pos_credit_key' );
	$name   = trim( $order->get_formatted_billing_full_name() );
	/* translators: %s: order number */
	$note = sprintf( __( 'Order #%s was restored', 'dox-pos' ), $order->get_order_number() );
	$fail = new WP_Error( 'dox_pos_no_restaurado', __( 'The order could not be restored. Try again.', 'dox-pos' ) );
	if ( $credit['deposit'] > 0 ) {
		if ( ! dox_pos_credit_insert( $key, $name, $credit['deposit'], 'deposit', $order->get_id(), $note ) ) {
			return $fail;
		}
		$order->delete_meta_data( '_dox_pos_deposit_reversed' );
		$order->save_meta_data();
	}
	if ( $credit['use'] > 0 ) {
		if ( ! dox_pos_credit_insert( $key, $name, -$credit['use'], 'use', $order->get_id(), $note ) ) {
			return $fail;
		}
		$order->delete_meta_data( '_dox_pos_credit_restored' );
		$order->save_meta_data();
	}
	return null;
}
