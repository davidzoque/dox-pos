<?php
/**
 * Los pedidos: vender, apartar, y sus cambios de estado. Todo son pedidos de
 * WooCommerce creados con created_via = dox-pos, así que el stock lo mueve
 * WooCommerce solo: baja al pasar a "procesando" o "en espera" y vuelve al cancelar.
 * Con dos cajas a la vez, la última unidad la reserva primero el pedido con el
 * mecanismo del checkout (wc_reserve_stock_for_order), y el otro recibe el error.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const DOX_POS_VIA = 'dox-pos';

/**
 * De dónde viene un pedido: "caja" (este plugin), "web" (el checkout de la tienda),
 * "admin" (hecho a mano en WooCommerce > Pedidos) u "otro" (una app, la API).
 */
function dox_pos_order_origin( $order ) {
	if ( ! $order instanceof WC_Order ) {
		return 'otro'; // Un reembolso o algo que no es un pedido: no tiene de dónde venir.
	}
	$via = (string) $order->get_created_via();
	if ( DOX_POS_VIA === $via ) {
		return 'caja';
	}
	if ( in_array( $via, array( 'checkout', 'store-api', '' ), true ) ) {
		return 'web';
	}
	return 'admin' === $via ? 'admin' : 'otro';
}

function dox_pos_origin_label( $origin ) {
	$labels = array(
		'caja'  => __( 'POS', 'dox-pos' ),
		'web'   => __( 'Website', 'dox-pos' ),
		'admin' => __( 'Manual', 'dox-pos' ),
		'otro'  => __( 'Other', 'dox-pos' ),
	);
	return $labels[ $origin ] ?? $origin;
}

/**
 * Estado "Enviado": WooCommerce no lo trae y a Camila le hace falta entre procesando y completado.
 */
add_action( 'init', 'dox_pos_register_status' );
function dox_pos_register_status() {
	register_post_status(
		'wc-enviado',
		array(
			'label'                     => _x( 'Shipped', 'order status', 'dox-pos' ),
			'public'                    => true,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			/* translators: %s: number of orders */
			'label_count'               => _n_noop( 'Shipped <span class="count">(%s)</span>', 'Shipped <span class="count">(%s)</span>', 'dox-pos' ),
		)
	);
}

add_filter( 'wc_order_statuses', 'dox_pos_order_statuses' );
function dox_pos_order_statuses( $statuses ) {
	$out = array();
	foreach ( $statuses as $k => $v ) {
		$out[ $k ] = $v;
		if ( 'wc-processing' === $k ) {
			$out['wc-enviado'] = _x( 'Shipped', 'order status', 'dox-pos' );
		}
	}
	if ( ! isset( $out['wc-enviado'] ) ) {
		$out['wc-enviado'] = _x( 'Shipped', 'order status', 'dox-pos' );
	}
	return $out;
}

// Un pedido enviado cuenta como pagado (informes) y no devuelve stock.
add_filter( 'woocommerce_order_is_paid_statuses', 'dox_pos_paid_statuses' );
function dox_pos_paid_statuses( $statuses ) {
	$statuses[] = 'enviado';
	return $statuses;
}

// Un apartado ("en espera") se puede pagar por su link. En WooCommerce normal, solo los pendientes.
add_filter( 'woocommerce_valid_order_statuses_for_payment', 'dox_pos_statuses_for_payment', 10, 2 );
function dox_pos_statuses_for_payment( $statuses, $order ) {
	if ( $order instanceof WC_Order && DOX_POS_VIA === $order->get_created_via() ) {
		$statuses[] = 'on-hold';
	}
	return $statuses;
}

// Lo vendido sin producto (un diseño por encargo, un arreglo) se entrega como cualquier prenda: al pagarse
// queda "por enviar", no "entregado" (WooCommerce da por entregado lo que no tiene un producto físico).
add_filter( 'woocommerce_payment_complete_order_status', 'dox_pos_free_lines_need_processing', 10, 3 );
function dox_pos_free_lines_need_processing( $status, $order_id, $order = null ) {
	$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
	if ( 'completed' !== $status || ! $order instanceof WC_Order || DOX_POS_VIA !== $order->get_created_via() ) {
		return $status;
	}
	foreach ( $order->get_items() as $item ) {
		if ( $item->get_meta( '_dox_pos_free' ) ) {
			return 'processing';
		}
	}
	return $status;
}

/**
 * Si una foto subida para una línea sin producto se puede usar o borrar: tiene que estar todavía
 * pendiente (no usada) y ser de quien la subió, o de alguien que puede crear productos.
 *
 * @param int $id Adjunto.
 * @return bool
 */
function dox_pos_line_image_ok( $id ) {
	if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || ! get_post_meta( $id, '_dox_pos_pending', true ) ) {
		return false;
	}
	return (int) get_post_field( 'post_author', $id ) === dox_pos_actor_id() || dox_pos_actor_can( dox_pos_products_cap() );
}

// Los datos internos de la caja en cada línea (_dox_pos_free, _dox_pos_image, el costo...) no se enseñan
// en el pedido de WooCommerce: el panel lista todos los metas de la línea, también los que empiezan por "_".
add_filter( 'woocommerce_order_item_get_formatted_meta_data', 'dox_pos_hide_item_meta', 10, 1 );
function dox_pos_hide_item_meta( $meta ) {
	foreach ( (array) $meta as $id => $m ) {
		if ( isset( $m->key ) && 0 === strpos( (string) $m->key, '_dox_pos_' ) ) {
			unset( $meta[ $id ] );
		}
	}
	return $meta;
}

// En el pedido de WooCommerce, la foto de lo que se vendió sin producto, debajo de su nombre
// (WooCommerce solo pone miniatura a las líneas que tienen producto).
add_action( 'woocommerce_before_order_itemmeta', 'dox_pos_admin_free_line_image', 10, 2 );
function dox_pos_admin_free_line_image( $item_id, $item ) {
	if ( ! $item instanceof WC_Order_Item_Product || ! $item->get_meta( '_dox_pos_free' ) ) {
		return;
	}
	$img = (int) $item->get_meta( '_dox_pos_image' );
	if ( ! $img || ! wp_attachment_is_image( $img ) ) {
		return;
	}
	$full = wp_get_attachment_url( $img );
	echo '<a href="' . esc_url( $full ) . '" target="_blank" rel="noopener" style="display:inline-block;margin:6px 0 4px">'
		. wp_get_attachment_image( $img, 'thumbnail', false, array( 'style' => 'width:64px;height:64px;object-fit:cover;border-radius:6px;display:block' ) )
		. '</a>';
}

// Los correos al administrador sobran: el pedido lo acaba de crear él mismo desde la caja.
foreach ( array( 'new_order', 'cancelled_order', 'failed_order' ) as $dox_pos_mail ) {
	add_filter( 'woocommerce_email_enabled_' . $dox_pos_mail, 'dox_pos_disable_admin_mail', 10, 2 );
}
function dox_pos_disable_admin_mail( $enabled, $order ) {
	if ( $order instanceof WC_Order && DOX_POS_VIA === $order->get_created_via() ) {
		return false;
	}
	return $enabled;
}

// Un pedido de demostración (los crea Dox POS Pro) nunca manda correos a la clienta, lleve o no una dirección.
foreach ( array( 'customer_on_hold_order', 'customer_processing_order', 'customer_completed_order', 'customer_refunded_order', 'customer_failed_order', 'customer_invoice', 'customer_note' ) as $dox_pos_mail ) {
	add_filter( 'woocommerce_email_enabled_' . $dox_pos_mail, 'dox_pos_demo_no_customer_mail', 10, 2 );
}
function dox_pos_demo_no_customer_mail( $enabled, $order ) {
	return $order instanceof WC_Order && $order->get_meta( '_dox_pos_demo' ) ? false : $enabled;
}

/**
 * Los días que se pueden poner a una venta de otro día: desde hace 7 días hasta ayer, en la zona horaria de la tienda.
 *
 * @return array{min:string,max:string} AAAA-MM-DD.
 */
function dox_pos_backdate_window() {
	$today = new DateTimeImmutable( 'today', wp_timezone() );
	return array(
		'min' => $today->modify( '-7 days' )->format( 'Y-m-d' ),
		'max' => $today->modify( '-1 day' )->format( 'Y-m-d' ),
	);
}

/**
 * Revisa una "venta de otro día" que llega de la caja. Nada de lo que manda el navegador se da por bueno: quién
 * puede pedirla, el formato y el rango de la fecha y el motivo se comprueban aquí.
 *
 * @param mixed $raw {date: AAAA-MM-DD, reason: texto} tal como llegó.
 * @return array{date:string,reason:string}|WP_Error
 */
function dox_pos_backdate_check( $raw ) {
	// Solo quien administra la tienda (el mismo permiso con que se devuelve al saldo): una vendedora no cambia fechas.
	if ( ! dox_pos_actor_can( 'manage_woocommerce' ) ) {
		return new WP_Error( 'dox_pos_otro_dia_permiso', __( 'Only the store manager can record a sale from another day.', 'dox-pos' ) );
	}
	$raw  = is_array( $raw ) ? $raw : array();
	$date = is_string( $raw['date'] ?? null ) ? trim( $raw['date'] ) : '';
	if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
		return new WP_Error( 'dox_pos_otro_dia_fecha', __( 'Choose the day the sale was made.', 'dox-pos' ) );
	}
	$win = dox_pos_backdate_window();
	if ( $date < $win['min'] || $date > $win['max'] ) {
		return new WP_Error( 'dox_pos_otro_dia_rango', __( 'The day has to be from yesterday back to 7 days ago.', 'dox-pos' ) );
	}
	// Texto plano: se guarda tal cual (sin quitar etiquetas: "precio<5000" es un motivo válido) y se escapa al mostrarlo.
	$reason = is_string( $raw['reason'] ?? null ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $raw['reason'] ) ) ) : '';
	if ( '' === $reason ) {
		return new WP_Error( 'dox_pos_otro_dia_motivo', __( 'Write why the sale is recorded late.', 'dox-pos' ) );
	}
	if ( mb_strlen( $reason ) > 200 ) {
		return new WP_Error( 'dox_pos_otro_dia_motivo', __( 'The reason can have at most 200 characters.', 'dox-pos' ) );
	}
	return array( 'date' => $date, 'reason' => $reason );
}

/**
 * Pone a la venta el día elegido, a la hora local de ahora, y apunta cuándo se registró de verdad. Va al final, ya
 * pagada la venta: payment_complete() y los cambios de estado de WooCommerce ponen la fecha de pago en el momento.
 *
 * @param WC_Order $order    El pedido, ya pagado.
 * @param array    $backdate Lo que devuelve dox_pos_backdate_check().
 * @param WP_User  $user     Quien la registra.
 */
function dox_pos_apply_backdate( $order, $backdate, $user ) {
	$tz    = wp_timezone();
	$now   = new DateTimeImmutable( 'now', $tz );
	$day   = new DateTimeImmutable( $backdate['date'] . ' ' . $now->format( 'H:i:s' ), $tz );
	$order->set_date_created( $day->getTimestamp() );
	$order->set_date_paid( $day->getTimestamp() );
	$order->update_meta_data( '_dox_pos_backdated', array( 'entered' => $now->getTimestamp(), 'user' => (int) $user->ID, 'reason' => $backdate['reason'] ) );
	$order->save();
	// Las cifras de días pasados y lo más vendido se guardan una hora: esta venta cae en un día ya cerrado, así que se rehacen.
	if ( function_exists( 'dox_pos_bump_dash_ver' ) ) {
		dox_pos_bump_dash_ver();
	} else {
		update_option( 'dox_pos_dash_ver', (int) get_option( 'dox_pos_dash_ver', 0 ) + 1, false );
	}
	// Y Pedidos la sigue enseñando aunque por su fecha ya no esté entre las más recientes (ver dox_pos_list_orders).
	$recent = array_filter( (array) get_option( 'dox_pos_recent_backdated', array() ), fn( $t ) => (int) $t > $now->getTimestamp() - 7 * DAY_IN_SECONDS );
	$recent[ $order->get_id() ] = $now->getTimestamp();
	update_option( 'dox_pos_recent_backdated', $recent, false );
	$fmt = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	$order->add_order_note(
		sprintf(
			/* translators: 1: real date and time it was entered, 2: day chosen for the sale, 3: user, 4: reason */
			__( 'Registered on %1$s with date %2$s by %3$s: %4$s', 'dox-pos' ),
			wp_date( $fmt, $now->getTimestamp() ),
			wp_date( get_option( 'date_format' ), $day->getTimestamp() ),
			esc_html( $user->display_name ),
			esc_html( $backdate['reason'] ) // La nota se pinta como HTML; la caja la lee con html_entity_decode.
		)
	);
}

add_action( 'woocommerce_order_status_changed', 'dox_pos_dash_ver_on_order_status', 20, 4 );
/**
 * Sube dox_pos_dash_ver cuando cambia el estado de un pedido del POS o de un día anterior
 * (no en pedidos web de hoy, para no escribir en wp_options con alto tráfico de checkout).
 *
 * @param int           $order_id Pedido.
 * @param string        $from     Estado anterior.
 * @param string        $to       Estado nuevo.
 * @param WC_Order|null $order    Objeto pedido si WooCommerce lo pasó.
 */
function dox_pos_dash_ver_on_order_status( $order_id, $from, $to, $order = null ) {
	if ( $from === $to || ! function_exists( 'dox_pos_bump_dash_ver' ) ) {
		return;
	}
	$order = $order instanceof WC_Order ? $order : wc_get_order( (int) $order_id );
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	$today  = wp_date( 'Y-m-d' );
	$dt     = $order->get_date_created();
	$day    = $dt ? $dt->date_i18n( 'Y-m-d' ) : $today;
	$is_pos = DOX_POS_VIA === $order->get_created_via();
	if ( $day < $today || $is_pos ) {
		dox_pos_bump_dash_ver();
	}
}

add_action( 'woocommerce_order_refunded', 'dox_pos_dash_ver_on_refund', 20, 1 );
/**
 * Sube dox_pos_dash_ver cuando un pedido recibe un reembolso (incluye devoluciones desde WooCommerce Admin).
 *
 * @param int $order_id Pedido.
 */
function dox_pos_dash_ver_on_refund( $order_id ) {
	if ( ! function_exists( 'dox_pos_bump_dash_ver' ) ) {
		return;
	}
	$order = wc_get_order( (int) $order_id );
	if ( $order instanceof WC_Order ) {
		dox_pos_bump_dash_ver();
	}
}

/**
 * Crea el pedido. Si $hold, queda en espera (apartado) con su plazo; si no, es una venta.
 *
 * @param array $data lines, free [{name, price, qty}] (lo que se vende sin producto), deposit {name, amount} (un abono al saldo
 *                    a favor), credit (lo que se paga con saldo), channel, customer{name, phone, state, city, address, postcode},
 *                    payment, discount, shipping{label, method_id, instance_id, cost}, note, ref. En un apartado, además:
 *                    hold_hours (el plazo en horas, 0 = sin vencer; sin dato, el de Ajustes) y hold_deposit {amount, payment}
 *                    (lo que abona al apartar, includes/layaways.php). Una venta de otro día (solo quien administra): backdate {date, reason}.
 * @param bool  $hold Apartado en vez de venta.
 * @return array|WP_Error El pedido formateado, con el mensaje de WhatsApp.
 */
function dox_pos_create_order( $data, $hold ) {
	// Una venta del Mostrador entra entera en el turno abierto: mientras se crea, la caja no se cierra.
	if ( is_array( $data ) && dox_pos_sale_is_counter( $data ) ) {
		return dox_pos_counter_in_shift( fn() => dox_pos_create_order_now( $data, $hold ) );
	}
	return dox_pos_create_order_now( $data, $hold );
}

function dox_pos_create_order_now( $data, $hold ) {
	// La moneda del pedido no la elige la caja: es la de su zona. Solo la pone el abono a un apartado (layaways.php),
	// que no pasa por aquí. Así un cliente de la API no puede registrar una venta en otra moneda que sus precios.
	unset( $data['currency'], $data['credit_key'] );
	// Antes de leer nada: una lista donde va un texto o un número se guardaría como 1 o como "Array".
	$invalid = dox_pos_data_problem( $data );
	if ( $invalid ) {
		return $invalid;
	}
	$cust = is_array( $data['customer'] ?? null ) ? $data['customer'] : array();
	// El abono al apartar, revisado antes de crear nada (y antes del candado): con qué entra y a nombre de quién.
	$hd     = $hold && is_array( $data['hold_deposit'] ?? null ) ? $data['hold_deposit'] : null;
	$hd_amt = $hd ? dox_pos_parse_money( $hd['amount'] ?? '' ) : null;
	if ( null !== $hd_amt && $hd_amt > 0 ) {
		$methods = dox_pos_payment_methods();
		if ( empty( $methods[ sanitize_key( (string) ( $hd['payment'] ?? '' ) ) ]['paid'] ) ) {
			return new WP_Error( 'dox_pos_abono', __( 'A deposit is money that comes in now: choose the payment method it came in.', 'dox-pos' ) );
		}
		if ( '' === dox_pos_credit_key( (string) ( $cust['phone'] ?? '' ) ) ) {
			return new WP_Error( 'dox_pos_telefono', __( 'A deposit on a layaway needs the customer’s phone number.', 'dox-pos' ) );
		}
	} else {
		$hd = null;
	}
	// Con referencia, bloqueamos la referencia primero para que dos reintentos simultáneos (cola offline o 504)
	// nunca creen pedidos duplicados ni descuenten el stock dos veces.
	global $wpdb;
	$ref      = sanitize_text_field( (string) ( $data['ref'] ?? '' ) );
	$ref_lock = '' !== $ref ? 'dox_pos_ref_' . md5( $ref ) : '';
	if ( '' !== $ref_lock && ! (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $ref_lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return new WP_Error( 'dox_pos_ocupado', __( 'This sale is already being recorded. Wait a moment and check Orders.', 'dox-pos' ) );
	}
	try {
		// Con pago con saldo, la clienta queda bloqueada mientras se crea el pedido: otra caja que quisiera
		// gastar el mismo saldo a la vez espera a que este termine y ve lo que queda.
		$key = ( (float) dox_pos_parse_money( $data['credit'] ?? 0 ) > 0 || ! empty( $data['credit_all'] ) ) ? dox_pos_credit_key( (string) ( $cust['phone'] ?? '' ) ) : '';
		if ( '' !== $key && ! dox_pos_credit_lock( $key ) ) {
			return new WP_Error( 'dox_pos_ocupado', __( 'That balance is being used on another device. Try again in a moment.', 'dox-pos' ) );
		}
		try {
			$out = dox_pos_create_order_locked( $data, $hold );
		} finally {
			if ( '' !== $key ) {
				dox_pos_credit_unlock( $key );
			}
		}
		// El apartado ya quedó: ahora entra su abono. Si fallara, el apartado sigue en pie sin abono y se avisa.
		if ( $hd && ! is_wp_error( $out ) ) {
			$dep = dox_pos_layaway_add_deposit( (int) $out['order']['id'], $hd_amt, (string) $hd['payment'], '' !== $ref ? $ref . '-h' : '' );
			if ( is_wp_error( $dep ) ) {
				$out['deposit_error'] = $dep->get_error_message();
			} else {
				$fresh_ord = wc_get_order( (int) $out['order']['id'] );
				$out       = dox_pos_order_response( $fresh_ord, $fresh_ord instanceof WC_Order ? dox_pos_layaway_open( $fresh_ord ) : true );
			}
		}
		return $out;
	} finally {
		dox_pos_stock_turn_end(); // Por si algo cortó el cambio de estado antes de descontar.
		if ( '' !== $ref_lock ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $ref_lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}

/**
 * Lo que se va a leer como texto o número tiene que serlo, y los grupos (la clienta, el envío, las líneas, los
 * pagos) tienen que ser listas u objetos: si no, se perderían sin avisar. Lo usan la venta y la cotización, de la
 * caja web y de la app. Lo que no viene, o viene null, se queda como que no está.
 *
 * @param array $data Cuerpo de la venta.
 * @return WP_Error|null
 */
function dox_pos_data_problem( $data ) {
	$values = array();
	foreach ( array( 'ref', 'discount', 'credit', 'channel', 'payment', 'note', 'hold_hours' ) as $k ) {
		$values[ $k ] = $data[ $k ] ?? null;
	}
	$groups = array(
		'customer'     => array( 'name', 'phone', 'email', 'tax_id', 'address', 'city', 'state', 'postcode' ),
		'shipping'     => array( 'cost', 'label', 'method_id', 'instance_id' ),
		'hold_deposit' => array( 'amount', 'payment' ),
		'deposit'      => array( 'amount', 'name' ),
	);
	foreach ( $groups as $group => $keys ) {
		if ( isset( $data[ $group ] ) && ! is_array( $data[ $group ] ) ) {
			return dox_pos_app_bad_value( $group );
		}
		foreach ( $keys as $k ) {
			$values[ "$group.$k" ] = $data[ $group ][ $k ] ?? null;
		}
	}
	$lists = array(
		'lines'    => array( 'id', 'qty', 'real' ),
		'free'     => array( 'name', 'price', 'qty', 'image' ),
		'payments' => array( 'key', 'amount' ),
	);
	foreach ( $lists as $list => $keys ) {
		$invalid = dox_pos_rows_problem( $data, $list, $keys );
		if ( $invalid ) {
			return $invalid;
		}
	}
	foreach ( $values as $field => $v ) {
		if ( null !== $v && ! is_scalar( $v ) ) {
			return dox_pos_app_bad_value( $field );
		}
	}
	// El dinero recibido decide el cambio y el cierre de caja: un importe que no se entiende no puede pasar por 0.
	$money = array( 'tendered' => array( $data['tendered'] ?? null ), 'payments.amount' => array_column( $data['payments'] ?? array(), 'amount' ) );
	foreach ( $money as $field => $amounts ) {
		foreach ( $amounts as $v ) {
			if ( null !== $v && '' !== $v && ( ! is_scalar( $v ) || is_bool( $v ) || ! is_finite( dox_pos_parse_money( $v ) ?? INF ) ) ) {
				return dox_pos_app_bad_value( $field );
			}
		}
	}
	return null;
}

/**
 * Una lista de filas (las líneas de una venta o de una entrada): tiene que ser una lista de objetos, y lo que se
 * va a leer de cada uno, texto o número.
 *
 * @param array    $data El cuerpo.
 * @param string   $list El nombre de la lista.
 * @param string[] $keys Lo que se lee de cada fila.
 * @return WP_Error|null
 */
function dox_pos_rows_problem( $data, $list, $keys ) {
	if ( ! isset( $data[ $list ] ) ) {
		return null;
	}
	if ( ! is_array( $data[ $list ] ) ) {
		return dox_pos_app_bad_value( $list );
	}
	foreach ( $data[ $list ] as $row ) {
		if ( ! is_array( $row ) ) {
			return dox_pos_app_bad_value( $list );
		}
		foreach ( $keys as $k ) {
			if ( isset( $row[ $k ] ) && ! is_scalar( $row[ $k ] ) ) {
				return dox_pos_app_bad_value( "$list.$k" );
			}
		}
	}
	return null;
}

/**
 * ¿Es una venta del Mostrador? Un apartado nunca lo es, y con el Mostrador apagado tampoco. La venta y la
 * cotización preguntan aquí.
 *
 * @param array $data Cuerpo de la venta.
 * @return bool
 */
function dox_pos_sale_is_counter( $data ) {
	return ! empty( $data['counter'] ) && empty( $data['hold'] ) && dox_pos_counter_on();
}

/**
 * Un descuento mayor que los productos, o por encima del tope de Ajustes. Lo usan la venta y la cotización.
 *
 * @param float $discount Descuento en dinero.
 * @param float $subtotal Lo que suman los productos.
 * @return WP_Error|null
 */
function dox_pos_discount_problem( $discount, $subtotal ) {
	if ( $discount > $subtotal ) {
		return new WP_Error( 'dox_pos_descuento', __( 'The discount cannot be more than the products.', 'dox-pos' ) );
	}
	// El tope de Ajustes para quien no administra la tienda.
	$max = dox_pos_discount_max();
	if ( null !== $max && $discount > 0 && $discount > round( $subtotal * $max / 100, dox_pos_decimals() ) + 0.00001 ) {
		return new WP_Error(
			'dox_pos_descuento_tope',
			0 === $max ? __( 'Your user cannot give discounts.', 'dox-pos' ) : sprintf( /* translators: %d: percent */ __( 'The discount can be at most %d%% of the sale.', 'dox-pos' ), $max )
		);
	}
	return null;
}

/**
 * Un correo que sanitize_email() cambiaría (quita en silencio lo que no admite: maría@ queda mara@) se rechaza: nunca
 * se manda a otra dirección.
 *
 * @param string $raw Lo que escribieron.
 * @return WP_Error|null
 */
function dox_pos_email_problem( $raw ) {
	$email = sanitize_email( $raw );
	if ( '' !== $raw && ( ! is_email( $email ) || strtolower( $email ) !== strtolower( $raw ) ) ) {
		return new WP_Error( 'dox_pos_correo', __( 'Write a valid email address, or leave it empty.', 'dox-pos' ) );
	}
	return null;
}

/**
 * El pedido, ya con el saldo de la clienta bloqueado si lo usa (ver dox_pos_create_order).
 */
function dox_pos_create_order_locked( $data, $hold ) {
	// Si la misma venta ya entró (la cola sin señal reintenta), se devuelve la que existe.
	$ref = sanitize_text_field( $data['ref'] ?? '' );
	if ( $ref ) {
		// meta_key/meta_value y no meta_query: con los pedidos guardados como entradas (sin HPOS) WooCommerce ignora
		// meta_query y devolvería el primer pedido de la caja para cualquier referencia, sin crear la venta nueva.
		$existing = wc_get_orders( array( 'type' => 'shop_order', 'meta_key' => '_dox_pos_ref', 'meta_value' => $ref, 'limit' => 1 ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		if ( $existing ) {
			return dox_pos_order_response( $existing[0], $hold );
		}
	}

	// Un apartado sin teléfono no se puede cobrar ni avisar: la caja web ya lo exigía, y la app lo recibe del servidor.
	if ( $hold && '' === trim( sanitize_text_field( (string) ( $data['customer']['phone'] ?? '' ) ) ) ) {
		return new WP_Error( 'dox_pos_telefono', __( 'A layaway needs the customer’s phone number.', 'dox-pos' ) );
	}

	$lines = array();
	foreach ( (array) ( $data['lines'] ?? array() ) as $l ) {
		if ( ! is_array( $l ) ) {
			continue;
		}
		$p   = wc_get_product( (int) ( $l['id'] ?? 0 ) );
		$qty = (int) ( $l['qty'] ?? 0 );
		if ( ! $p || $qty < 1 ) {
			continue;
		}
		$parent = $p->is_type( 'variation' ) ? wc_get_product( $p->get_parent_id() ) : $p;
		if ( ! $parent || 'publish' !== $parent->get_status() || dox_pos_product_hidden( $p ) ) {
			// El nombre de un producto oculto solo se le dice a quien puede verlo.
			return new WP_Error( 'dox_pos_no_disponible', dox_pos_actor_can( dox_pos_products_cap() ) ? sprintf( /* translators: %s: product */ __( '%s is no longer for sale.', 'dox-pos' ), dox_pos_item_name( $p ) ) : __( 'This product is no longer for sale.', 'dox-pos' ) );
		}
		// El producto que tiene tallas o colores no se vende entero: se cobraría sin descontar ninguna.
		if ( $p->is_type( array( 'variable', 'variable-subscription', 'grouped' ) ) ) {
			return new WP_Error( 'dox_pos_sin_talla', sprintf( /* translators: %s: product */ __( 'Choose the option of %s that is being sold.', 'dox-pos' ), dox_pos_item_name( $p ) ) );
		}
		$falta = dox_pos_stock_problem( $p, $qty );
		if ( $falta ) {
			return $falta;
		}
		$lines[] = array( 'product' => $p, 'qty' => $qty, 'real' => (int) ( $l['real'] ?? 0 ) ); // real: la prenda que eligió la caja (0: la más cercana).
	}
	// Lo que se vende sin producto (un diseño por encargo, un arreglo): nombre, precio y cantidad. No mueve inventario.
	$dec  = dox_pos_decimals( (string) ( $data['currency'] ?? '' ) ); // Un abono a un apartado de otra moneda, con los decimales de esa.
	$free = array();
	foreach ( (array) ( $data['free'] ?? array() ) as $f ) {
		if ( ! is_array( $f ) ) {
			continue;
		}
		$fname  = sanitize_text_field( (string) ( $f['name'] ?? '' ) );
		$fprice = dox_pos_parse_money( $f['price'] ?? '' );
		if ( '' === $fname || null === $fprice || $fprice <= 0 ) {
			continue;
		}
		if ( $fprice > DOX_POS_MAX_AMOUNT ) {
			return new WP_Error( 'dox_pos_importe', __( 'That amount is too high.', 'dox-pos' ) );
		}
		$fimg   = (int) ( $f['image'] ?? 0 );
		$free[] = array(
			'name'  => $fname,
			'price' => round( $fprice, $dec ),
			'qty'   => max( 1, min( 999, (int) ( $f['qty'] ?? 1 ) ) ),
			'image' => $fimg && dox_pos_line_image_ok( $fimg ) ? $fimg : 0, // Su foto, si se la pusieron.
		);
	}
	// Un abono al saldo a favor de la clienta (credit.php): plata que entra hoy y se usa después.
	$deposit = null;
	if ( is_array( $data['deposit'] ?? null ) ) {
		$damt = dox_pos_parse_money( $data['deposit']['amount'] ?? '' );
		if ( null !== $damt && $damt > DOX_POS_MAX_AMOUNT ) {
			return new WP_Error( 'dox_pos_importe', __( 'That amount is too high.', 'dox-pos' ) );
		}
		if ( null !== $damt && $damt > 0 ) {
			$deposit = array( 'name' => sanitize_text_field( (string) ( $data['deposit']['name'] ?? '' ) ), 'amount' => round( $damt, $dec ) );
		}
	}
	$credit_want = dox_pos_parse_money( $data['credit'] ?? 0 );
	$credit_want = null === $credit_want ? 0.0 : max( 0.0, round( $credit_want, $dec ) );
	$credit_all  = ! empty( $data['credit_all'] );
	if ( ! $lines && ! $free && ! $deposit ) {
		return new WP_Error( 'dox_pos_sin_lineas', __( 'The order has no products.', 'dox-pos' ) );
	}
	// Varias tallas que comparten un mismo total pasan una a una la comprobación de arriba: se suman.
	$falta = dox_pos_shared_stock_problem( $lines );
	if ( $falta ) {
		return $falta;
	}
	// Un descuento mayor que los productos dejaría el pedido en cero (WooCommerce no baja de ahí) con el inventario descontado.
	$discount = max( 0, (float) ( $data['discount'] ?? 0 ) );
	$subtotal = 0.0;
	foreach ( $lines as $l ) {
		$subtotal += dox_pos_product_price( $l['product'] ) * $l['qty'];
	}
	foreach ( $free as $f ) {
		$subtotal += $f['price'] * $f['qty'];
	}
	if ( $subtotal > DOX_POS_MAX_AMOUNT ) { // Un cero de más pegado por error dejaría los informes sin sentido.
		return new WP_Error( 'dox_pos_importe', __( 'That amount is too high.', 'dox-pos' ) );
	}
	$problem = dox_pos_discount_problem( $discount, $subtotal );
	if ( $problem ) {
		return $problem;
	}
	// Una venta del Mostrador (includes/counter.php): sin envío, con el canal en mano y sus formas de pago,
	// y dentro del turno de la caja abierta (el cierre cuenta su efectivo).
	$counter = dox_pos_sale_is_counter( $data );
	if ( ! $counter && dox_pos_is_counter_only() ) {
		return new WP_Error( 'dox_pos_solo_mostrador', __( 'Your user only has access to the Counter.', 'dox-pos' ) );
	}
	// Abonar al saldo es de la caja completa: la pantalla del Mostrador no lo tiene, y a mano sería darse saldo.
	if ( $deposit && dox_pos_is_counter_only() ) {
		return new WP_Error( 'dox_pos_solo_mostrador', __( 'Your user only has access to the Counter.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$shift   = $counter ? dox_pos_counter_open_shift() : null;
	if ( $counter && ! $shift ) {
		return new WP_Error( 'dox_pos_caja_cerrada', __( 'Open the till before charging.', 'dox-pos' ) );
	}
	// El canal: uno de los de los ajustes; si llega otra cosa, el primero.
	$channels = wp_list_pluck( dox_pos_channels(), 'name' );
	$channel  = sanitize_text_field( $data['channel'] ?? '' );
	if ( $counter ) {
		$channel = dox_pos_counter_channel();
	} elseif ( ! in_array( $channel, $channels, true ) ) {
		$channel = (string) reset( $channels );
	}

	$methods = $counter ? dox_pos_counter_payments() : dox_pos_payment_methods();
	$pay_key = sanitize_key( $data['payment'] ?? 'transferencia' );
	$pay     = $methods[ $pay_key ] ?? $methods[ dox_pos_default_payment() ] ?? reset( $methods );
	$cust    = is_array( $data['customer'] ?? null ) ? $data['customer'] : array();
	$name    = sanitize_text_field( $cust['name'] ?? '' );
	$parts   = preg_split( '/\s+/', trim( $name ), 2 );
	$state   = sanitize_text_field( $cust['state'] ?? '' );
	// El correo es opcional; si lo escriben tiene que ser un correo (WooCommerce le manda sus avisos de pedido).
	$raw     = trim( (string) ( $cust['email'] ?? '' ) );
	$email   = sanitize_email( $raw );
	$problem = dox_pos_email_problem( $raw );
	if ( $problem ) {
		return $problem;
	}
	$tax_id  = trim( sanitize_text_field( (string) ( $cust['tax_id'] ?? '' ) ) );
	$tax_id  = function_exists( 'mb_substr' ) ? mb_substr( $tax_id, 0, 64 ) : substr( $tax_id, 0, 64 );
	$tid_cfg = dox_pos_tax_id_settings();
	// Si ya viene un pago cobrado en el lector de tarjetas (Stripe Terminal activo), no se rechaza el pedido por falta de documento.
	$has_terminal = ! empty( $data['terminal'] ) && has_filter( 'dox_pos_counter_charge' );
	if ( $tid_cfg['enabled'] && $tid_cfg['required'] && '' === $tax_id && ! $deposit && ! $hold && ! $has_terminal ) {
		/* translators: %s: tax ID / national ID field label */
		return new WP_Error( 'dox_pos_tax_id', sprintf( __( 'Write the customer’s %s.', 'dox-pos' ), $tid_cfg['label'] ) );
	}
	$address = array(
		'first_name' => $parts[0] ?? '',
		'last_name'  => $parts[1] ?? '',
		'phone'      => sanitize_text_field( $cust['phone'] ?? '' ),
		'address_1'  => sanitize_text_field( $cust['address'] ?? '' ),
		'city'       => dox_pos_city_from_list( sanitize_text_field( $cust['city'] ?? '' ), $state ), // Por si llega sin pasar por la caja (la app, otra versión en caché).
		'state'      => $state,
		'postcode'   => wc_format_postcode( sanitize_text_field( $cust['postcode'] ?? '' ), dox_pos_country() ),
		'country'    => dox_pos_country(),
	);
	// El saldo se lleva por teléfono: sin él no hay a quién abonarle ni de quién gastar.
	$credit_key = ! empty( $data['credit_key'] ) ? sanitize_text_field( (string) $data['credit_key'] ) : dox_pos_credit_key( $address['phone'] );
	if ( ( $deposit || $credit_want > 0 || $credit_all ) && '' === $credit_key ) {
		return new WP_Error( 'dox_pos_telefono', __( 'Store credit is kept by phone number: write the customer’s phone.', 'dox-pos' ) );
	}
	// Un abono es plata que entra ya: no se aparta ni se deja para cobrar en la entrega.
	if ( $deposit && ( $hold || ( ! $counter && empty( $pay['paid'] ) ) ) ) {
		return new WP_Error( 'dox_pos_abono', __( 'A deposit is money that comes in now: record it as paid, with the payment method it came in.', 'dox-pos' ) );
	}

	// Una venta de otro día (0.61.0): solo una venta ya pagada y de la caja de Vender. Un apartado o un cobro a la entrega
	// no se pagaron ese día, un abono al saldo es plata que entra ahora, y el Mostrador cuenta su efectivo por turnos
	// (_dox_pos_shift): plata de otro día no puede caer en el turno que está abierto hoy.
	$backdate = null;
	if ( ! empty( $data['backdate'] ) ) {
		$backdate = dox_pos_backdate_check( $data['backdate'] );
		if ( is_wp_error( $backdate ) ) {
			return $backdate;
		}
		if ( $hold || $counter || $deposit ) {
			return new WP_Error( 'dox_pos_otro_dia_tipo', __( 'A sale from another day has to be a sale already paid, from Sell, with no deposit to store credit.', 'dox-pos' ) );
		}
	}

	// Un añadido puede negarse a vender (el Pro: un producto sin precio en la moneda de la caja, un saldo de otra moneda).
	$problem = apply_filters( 'dox_pos_order_problem', null, $lines, $data );
	if ( is_wp_error( $problem ) ) {
		return $problem;
	}

	$order = wc_create_order( array( 'customer_id' => 0, 'created_via' => DOX_POS_VIA ) );
	if ( is_wp_error( $order ) ) {
		return $order;
	}
	foreach ( $lines as $l ) {
		// El precio de la caja (dox_pos_product_price). Si es otro que el del producto (el de una zona de precios),
		// la línea lo lleva sin impuesto, como lo calcula WooCommerce; si es el mismo, add_product hace lo de siempre.
		$args  = array();
		$price = dox_pos_product_price( $l['product'] );
		if ( abs( $price - (float) $l['product']->get_price() ) > 0.0000001 ) {
			$net  = wc_get_price_excluding_tax( $l['product'], array( 'qty' => $l['qty'], 'price' => $price ) );
			$args = array( 'subtotal' => $net, 'total' => $net );
		}
		$item_id = $order->add_product( $l['product'], $l['qty'], $args );
		// El nombre de la línea lleva talla y color, que si no el pedido dice solo "Gafas de Sol".
		$item = $order->get_item( $item_id, false );
		if ( $item ) {
			$item->set_name( dox_pos_item_name( $l['product'] ) );
			dox_pos_tag_real_size( $item, $l['product'] ); // "Talla real: 18-24 meses" si es otra talla de su grupo.
			dox_pos_real_tag_line( $item, $l['product'], $l['real'] ); // Y si el grupo lleva prendas por talla real: cuál sale.
			$item->save();
		}
	}
	// Las líneas sin producto. El precio escrito es lo que paga la clienta: si la tienda pone sus precios
	// con impuesto incluido, la línea lleva el precio sin él, como hace WooCommerce con un producto.
	$free_images = array();
	foreach ( $free as $f ) {
		$gross = $f['price'] * $f['qty'];
		$net   = $gross;
		if ( wc_tax_enabled() && wc_prices_include_tax() ) {
			$net = $gross - array_sum( WC_Tax::calc_tax( $gross, WC_Tax::get_base_tax_rates( '' ), true ) );
		}
		$item = new WC_Order_Item_Product();
		$item->set_name( $f['name'] );
		$item->set_quantity( $f['qty'] );
		$item->set_subtotal( $net );
		$item->set_total( $net );
		$item->add_meta_data( '_dox_pos_free', 1, true );
		if ( $f['image'] ) {
			$item->add_meta_data( '_dox_pos_image', $f['image'], true );
			$free_images[] = $f['image']; // Se desmarca como pendiente solo cuando el pedido queda firme.
		}
		$order->add_item( $item );
	}
	$discount_fee = null;
	if ( $discount > 0 ) {
		$discount_fee = new WC_Order_Item_Fee();
		$discount_fee->set_name( __( 'Discount', 'dox-pos' ) );
		$discount_fee->set_amount( -$discount );
		$discount_fee->set_total( -$discount );
		$discount_fee->set_tax_status( 'none' );
		$discount_fee->add_meta_data( '_dox_pos_fee', 'discount', true );
		$order->add_item( $discount_fee );
	}
	if ( $deposit ) {
		dox_pos_add_deposit_fee( $order, $deposit['name'], $deposit['amount'] );
	}
	$ship       = $counter ? array() : (array) ( $data['shipping'] ?? array() );
	$ship_item  = null;
	$ship_gross = 0.0;
	// Un envío con costo y sin nombre se cobra igual que lo cotiza sale/quote, con el nombre genérico.
	if ( empty( $ship['label'] ) && (float) ( $ship['cost'] ?? 0 ) > 0 ) {
		$ship['label'] = __( 'Shipping', 'dox-pos' );
	}
	if ( ! empty( $ship['label'] ) ) {
		$ship_gross = max( 0.0, (float) ( $ship['cost'] ?? 0 ) );
		$ship_item  = new WC_Order_Item_Shipping();
		$ship_item->set_method_title( sanitize_text_field( $ship['label'] ) );
		$ship_item->set_method_id( sanitize_key( $ship['method_id'] ?? 'dox_pos' ) );
		$ship_item->set_instance_id( (int) ( $ship['instance_id'] ?? 0 ) );
		$ship_item->set_total( $ship_gross );
		$order->add_item( $ship_item );
	}
	// Campo por campo y no con set_address(), que los escribe antes de guardar: WooCommerce ya no ve ningún cambio y deja
	// en blanco _billing_address_index, donde busca los pedidos por nombre y apellido juntos.
	foreach ( array( 'billing', 'shipping' ) as $type ) {
		foreach ( $address as $key => $value ) {
			if ( is_callable( array( $order, "set_{$type}_{$key}" ) ) ) {
				$order->{"set_{$type}_{$key}"}( $value );
			}
		}
	}
	if ( '' !== $email ) {
		// Antes de cambiar el estado: así los correos de WooCommerce a la clienta salen con su dirección.
		$order->set_billing_email( $email );
	}
	if ( '' !== $tax_id ) {
		// Se guarda en el mismo meta_key que usa el checkout de la tienda (o _billing_tax_id).
		$order->update_meta_data( dox_pos_tax_id_meta_key(), $tax_id );
	}
	$order->set_payment_method( $pay['id'] );
	$order->set_payment_method_title( $pay['title'] );
	$order->set_customer_note( sanitize_textarea_field( $data['note'] ?? '' ) );
	$user = dox_pos_actor(); // El cajero del PIN (si está activo) o el usuario de la sesión.
	$order->update_meta_data( '_dox_pos', 1 );
	$order->update_meta_data( '_dox_pos_channel', $channel );
	$order->update_meta_data( '_dox_pos_seller', $user->ID );
	$order->update_meta_data( '_dox_pos_seller_name', $user->display_name );
	// El idioma de la clienta, si la tienda tiene varios: antes de los correos, que salen al cambiar el estado.
	$lang = is_string( $cust['lang'] ?? null ) ? $cust['lang'] : '';
	if ( '' !== $lang && in_array( $lang, wp_list_pluck( dox_pos_customer_languages(), 'locale' ), true ) ) {
		$order->update_meta_data( '_dox_pos_lang', $lang );
	}
	if ( $ref ) {
		$order->update_meta_data( '_dox_pos_ref', $ref );
	}
	$hours = $hold ? dox_pos_hold_hours_from( $data['hold_hours'] ?? null ) : 0;
	if ( $hold ) {
		$order->update_meta_data( '_dox_pos_layaway', 1 );
		$order->update_meta_data( '_dox_pos_hold_until', $hours > 0 ? time() + $hours * HOUR_IN_SECONDS : 0 );
	}
	if ( $counter ) {
		$order->update_meta_data( '_dox_pos_counter', 1 ); // Antes de los totales: el impuesto sale de la dirección de la tienda.
	}
	// Los añadidos fijan lo suyo antes de los totales (el Pro: la moneda del pedido y la zona de precios).
	do_action( 'dox_pos_order_before_totals', $order, $lines, $data );
	// Quien pide una moneda (el abono a un apartado: la del apartado) la tiene que recibir. Si nadie puso el pedido en
	// ella (el Pro desactivado, o sin forma de cobrar en esa moneda), no se cobra: el abono entraría en la moneda de la
	// tienda y el apartado lo restaría como si fuera de la suya. Antes del inventario y del saldo, así no queda nada.
	$want = strtoupper( sanitize_text_field( (string) ( $data['currency'] ?? '' ) ) );
	if ( '' !== $want && strtoupper( (string) $order->get_currency() ) !== $want ) {
		$order->delete( true );
		/* translators: %s: currency code, like COP */
		return new WP_Error( 'dox_pos_moneda', sprintf( __( 'This layaway is in %s and the register cannot charge in that currency now. Nothing was charged.', 'dox-pos' ), $want ) );
	}
	$order->calculate_totals();
	// En tiendas con precios impuesto incluido, WC_Order_Item_Shipping siempre suma el impuesto encima de set_total().
	// Si el envío generó impuesto, lo ajustamos a su neto para que envío neto + impuesto = $ship_gross exacto (antes del descuento).
	if ( $ship_item instanceof WC_Order_Item_Shipping && $ship_gross > 0 && wc_tax_enabled() && wc_prices_include_tax() ) {
		$ship_tax  = array_sum( array_map( 'floatval', (array) ( $ship_item->get_taxes()['total'] ?? array() ) ) );
		$ship_base = (float) $ship_item->get_total();
		if ( $ship_tax > 0 && $ship_base > 0 ) {
			$ship_item->set_total( $ship_gross / ( 1.0 + ( $ship_tax / $ship_base ) ) );
			$order->calculate_totals();
		}
	}
	// En tiendas con precios impuesto incluido, ajustamos el monto neto del descuento usando su tasa efectiva real
	// (calculada solo sobre los productos por dox_pos_discount_fee_taxes) para que descuento + impuesto = -$discount exacto.
	if ( $discount_fee instanceof WC_Order_Item_Fee && wc_tax_enabled() && wc_prices_include_tax() ) {
		// Usamos los impuestos crudos sin redondear y el total real del fee (por si WooCommerce recortó un descuento > 84 % en la primera pasada).
		$fee_tax  = array_sum( array_map( 'floatval', (array) ( $discount_fee->get_taxes()['total'] ?? array() ) ) );
		$fee_base = abs( (float) $discount_fee->get_total() );
		if ( $fee_tax < 0 && $fee_base > 0 ) {
			$fee_net = $discount / ( 1.0 + ( -$fee_tax / $fee_base ) );
			$discount_fee->set_amount( -$fee_net );
			$discount_fee->set_total( -$fee_net );
			$order->calculate_totals();
		}
	}
	// El pago con saldo, ya con el total (impuestos incluidos): como mucho lo que la clienta tiene y lo
	// que cuesta la venta (un abono no se paga con saldo). Si mientras tanto gastó parte en otra caja,
	// se avisa en vez de cobrar menos de lo que se dijo. Con credit_all = true, cubre todo lo posible del total real (incluido impuesto).
	if ( $credit_want > 0 || $credit_all ) {
		$balance = dox_pos_credit_balance( $credit_key );
		$room    = round( (float) $order->get_total() - ( $deposit ? $deposit['amount'] : 0 ), $dec );
		if ( ! $credit_all && $balance + 0.00001 < $credit_want ) {
			$order->delete( true );
			/* translators: %s: balance */
			$msg = sprintf( __( 'The customer’s store credit is %s now. Check the amount.', 'dox-pos' ), dox_pos_money( $balance ) );
			$msg = apply_filters( 'dox_pos_credit_short_message', $msg, $credit_key, $balance ); // Un añadido puede avisar de otro saldo (el Pro: el que tiene en otra moneda).
			return new WP_Error( 'dox_pos_saldo', $msg, array( 'balance' => $balance ) );
		}
		if ( $credit_all && $credit_want > 0 && $balance + 0.00001 < min( $credit_want, max( 0.0, $room ) ) ) {
			$order->delete( true );
			/* translators: %s: balance */
			$msg = sprintf( __( 'The customer’s store credit is %s now. Check the amount.', 'dox-pos' ), dox_pos_money( $balance ) );
			$msg = apply_filters( 'dox_pos_credit_short_message', $msg, $credit_key, $balance );
			return new WP_Error( 'dox_pos_saldo', $msg, array( 'balance' => $balance ) );
		}
		$take = round( min( $credit_all ? $balance : $credit_want, max( 0.0, $room ) ), $dec );
		if ( $take > 0 ) {
			// Sin volver a calcular: WooCommerce reparte un cargo negativo entre los impuestos (como un
			// descuento) y lo limita al subtotal sin impuesto. Pagar con saldo es una forma de pago: el
			// impuesto se cobra entero y el saldo también puede pagarlo.
			dox_pos_add_credit_fee( $order, $take );
			$order->set_total( round( (float) $order->get_total() - $take, $dec ) );
		}
	}
	if ( $deposit || dox_pos_order_credit_used( $order ) > 0 ) {
		$order->update_meta_data( '_dox_pos_credit_key', $credit_key );
	}
	// Pagada entera con saldo: no entró dinero por ninguna forma de pago.
	$all_credit = dox_pos_order_credit_used( $order ) > 0 && (float) $order->get_total() <= 0;
	if ( $all_credit ) {
		$pay_key = 'saldo';
		$pay     = array( 'id' => 'dox_pos_credit', 'title' => __( 'Store credit', 'dox-pos' ), 'paid' => true );
		$order->set_payment_method( $pay['id'] );
		$order->set_payment_method_title( $pay['title'] );
	}
	// En Vender, el pago repartido entre varias formas de pago. Lo del Mostrador va más abajo, con su cambio y su caja.
	if ( ! $counter && ! $hold && ! $all_credit && (float) $order->get_total() > 0 && ! empty( $data['payments'] ) && is_array( $data['payments'] ) ) {
		$split = dox_pos_sale_split( $data['payments'], (float) $order->get_total() );
		if ( is_wp_error( $split ) ) {
			$order->delete( true );
			return $split;
		}
		if ( count( $split ) > 1 ) {
			$pay = array( 'id' => 'dox_pos_split', 'title' => implode( ' + ', wp_list_pluck( $split, 'title' ) ), 'paid' => true );
			$order->update_meta_data( '_dox_pos_pay_key', 'dividido' );
			$order->update_meta_data( '_dox_pos_payments', $split );
		} else {
			$pay = dox_pos_payment_methods()[ $split[0]['key'] ];
		}
		$order->set_payment_method( $pay['id'] );
		$order->set_payment_method_title( $pay['title'] );
	}
	// Una venta de otro día tiene que estar cobrada: con una forma de pago pagada, o entera con saldo (que se sabe recién ahora).
	if ( $backdate && empty( $pay['paid'] ) ) {
		$order->delete( true );
		return new WP_Error( 'dox_pos_otro_dia_tipo', __( 'A sale from another day has to be a sale already paid, from Sell, with no deposit to store credit.', 'dox-pos' ) );
	}
	// Cómo se cobró: una forma de pago o varias, y en efectivo con cuánto pagó y el cambio, para el
	// ticket y el cierre de caja. Si no alcanza (el total cambió entre que se cobró y se guardó), no
	// se registra nada.
	if ( $counter && $all_credit ) {
		$order->update_meta_data( '_dox_pos_pay_key', 'saldo' );
		$order->update_meta_data( '_dox_pos_payments', array() );
		$order->update_meta_data( '_dox_pos_shift', (int) $shift->id );
	} elseif ( $counter ) {
		$split = dox_pos_counter_split( (array) ( $data['payments'] ?? array() ), $pay_key, (float) $order->get_total(), isset( $data['tendered'] ) ? (float) wc_format_decimal( $data['tendered'] ) : null );
		if ( is_wp_error( $split ) ) {
			$order->delete( true );
			return $split;
		}
		if ( count( $split['parts'] ) > 1 ) {
			$pay_key = 'dividido';
			$order->set_payment_method( 'dox_pos_split' );
			$order->set_payment_method_title( implode( ' + ', wp_list_pluck( $split['parts'], 'title' ) ) );
			$pay = array( 'paid' => true );
		} else {
			$pay_key = $split['parts'][0]['key'];
			$pay     = dox_pos_counter_payments()[ $pay_key ];
			$order->set_payment_method( $pay['id'] );
			$order->set_payment_method_title( $pay['title'] );
		}
		$order->update_meta_data( '_dox_pos_pay_key', $pay_key );
		$order->update_meta_data( '_dox_pos_payments', $split['parts'] );
		$order->update_meta_data( '_dox_pos_shift', (int) $shift->id );
		if ( null !== $split['tendered'] ) {
			$order->update_meta_data( '_dox_pos_tendered', wc_format_decimal( $split['tendered'], dox_pos_decimals() ) );
			$order->update_meta_data( '_dox_pos_change', wc_format_decimal( $split['change'], dox_pos_decimals() ) );
		}
	}
	$order->save();
	// Si la caja se cerró mientras se guardaba la venta, su cierre ya no la cuenta: no queda.
	if ( $counter ) {
		$now = dox_pos_counter_get_shift( (int) $shift->id );
		if ( ! $now || 'open' !== $now->status ) {
			$order->delete( true );
			return new WP_Error( 'dox_pos_caja_cerrada', __( 'Open the till before charging.', 'dox-pos' ) );
		}
	}

	// Dos cajas registrando la última unidad en el mismo instante pasan las dos la
	// comprobación de arriba. La reserva de WooCommerce (la misma del checkout) es una
	// operación que la base de datos no deja repetir: la segunda falla y no queda pedido.
	$reserved = dox_pos_reserve_stock( $order, $lines );
	if ( is_wp_error( $reserved ) ) {
		$order->delete( true );
		return $reserved;
	}

	// En el mostrador, el último paso antes de dar la venta por pagada: el Pro captura aquí el cobro
	// del lector de tarjetas. Un WP_Error deja la venta sin registrar, como si no se hubiera cobrado.
	if ( $counter ) {
		$charged = apply_filters( 'dox_pos_counter_charge', true, $order, $data );
		if ( is_wp_error( $charged ) ) {
			if ( function_exists( 'wc_release_stock_for_order' ) ) {
				wc_release_stock_for_order( $order );
			}
			$order->delete( true );
			return $charged;
		}
	}

	// El pedido ya quedó firme: soltamos las fotos pendientes y apuntamos el saldo.
	foreach ( $free_images as $img_id ) {
		delete_post_meta( $img_id, '_dox_pos_pending' ); // Ya es de la venta: la limpieza diaria no la borra.
	}
	dox_pos_credit_post_order( $order );

	$who = $counter
		? sprintf( /* translators: %s: user */ __( 'Recorded at the counter by %s.', 'dox-pos' ), $user->display_name )
		: sprintf( /* translators: 1: user, 2: sales channel */ __( 'Recorded from the register by %1$s. Channel: %2$s.', 'dox-pos' ), $user->display_name, $channel );
	if ( $hold ) {
		/* translators: %s: "It expires on ..." or "It has no deadline." */
		$order->update_status( 'on-hold', sprintf( __( 'On layaway. %s', 'dox-pos' ), dox_pos_deadline_phrase( $hours ) ) . ' ' . $who );
		if ( $hours > 0 ) {
			dox_pos_schedule_release( $order->get_id(), $hours );
		}
	} elseif ( $pay['paid'] ) {
		$order->add_order_note( $who );
		if ( $counter ) {
			// Se lo lleva puesto: solo sale el correo de "completado", no también el de "procesando".
			add_filter( 'woocommerce_email_enabled_customer_processing_order', '__return_false' );
			try {
				$order->payment_complete();
				$order->update_status( 'completed', __( 'Handed over at the counter.', 'dox-pos' ) ); // Se lo llevó puesto: no queda "por enviar".
			} finally {
				remove_filter( 'woocommerce_email_enabled_customer_processing_order', '__return_false' );
			}
			// Aviso propio para ventas terminadas en el Mostrador (el Pro lo usa para abrir el cajón de efectivo).
			// Nunca debe abortar la respuesta de una venta ya completada si un añadido falla.
			try {
				do_action( 'dox_pos_counter_sale_done', $order );
			} catch ( Throwable $e ) {
				error_log( 'Dox POS counter_sale_done: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		} else {
			$order->payment_complete();
		}
	} else {
		$order->update_status( 'processing', __( 'Cash on delivery. ', 'dox-pos' ) . $who );
	}
	// La fecha elegida va después del pago y del estado: WooCommerce pone la de pago en el momento al cobrar.
	if ( $backdate ) {
		dox_pos_apply_backdate( $order, $backdate, $user );
	}
	// El estado nuevo ya descontó el inventario: la reserva sobra. WooCommerce la suelta
	// solo al cambiar el estado; se repite por si algún plugin cortó ese gancho.
	if ( function_exists( 'wc_release_stock_for_order' ) ) {
		wc_release_stock_for_order( $order );
	}
	return dox_pos_order_response( wc_get_order( $order->get_id() ), $hold );
}

/**
 * Lo que queda libre de un producto: sus existencias menos lo que la tienda tiene
 * retenido en pagos en curso (un cliente de la web en el checkout, u otra caja en
 * ese mismo instante).
 *
 * @param WC_Product $p       Producto o variación.
 * @param int        $exclude Pedido cuya reserva no cuenta (el que se está creando).
 * @return int[] [ libres, retenidas ].
 */
function dox_pos_stock_free( $p, $exclude = 0 ) {
	// Con una bolsa por color, lo retenido es el de toda la bolsa (dox_pos_pool_reserved_query) y lo que queda, lo de la bolsa.
	$held  = function_exists( 'wc_get_held_stock_quantity' ) ? (int) wc_get_held_stock_quantity( $p, $exclude ) : 0;
	$key   = dox_pos_pool_key( $p );
	$stock = '' !== $key ? dox_pos_pool_stock( (int) $p->get_parent_id(), $key ) : (int) $p->get_stock_quantity();
	return array( $stock - $held, $held );
}

/**
 * Lo mismo, sin tomar por agotado lo que se está descontando en este instante: WooCommerce baja las existencias y
 * enseguida la reserva, y en medio esas unidades se cuentan dos veces. Si lo que falta es por lo retenido, se espera
 * el turno del producto (dox_pos_stock_turn_acquire) y se vuelve a leer.
 *
 * @param WC_Product $p       Producto o variación.
 * @param int        $qty     Unidades que se piden.
 * @param int        $exclude Pedido cuya reserva no cuenta (el que se está creando).
 * @return int[] [ libres, retenidas ].
 */
function dox_pos_stock_free_sure( $p, $qty, $exclude = 0 ) {
	list( $free, $held ) = dox_pos_stock_free( $p, $exclude );
	// Con un candado ya puesto no se piden más: lo leído es firme, y pedirlos sueltos rompería el orden.
	if ( $free >= $qty || $free + $held < $qty || dox_pos_pool_lock_depth() ) {
		return array( $free, $held );
	}
	$locks = dox_pos_stock_lock_names( array( $p ) );
	if ( ! $locks || ! dox_pos_stock_turn_acquire( $locks ) ) {
		return array( $free, $held );
	}
	try {
		dox_pos_pool_forget();
		clean_post_cache( (int) $p->get_id() );
		if ( $p->get_parent_id() ) {
			clean_post_cache( (int) $p->get_parent_id() );
		}
		$fresh = wc_get_product( $p->get_id() );
		return $fresh ? dox_pos_stock_free( $fresh, $exclude ) : array( $free, $held );
	} finally {
		dox_pos_pool_lock_release( $locks );
	}
}

/**
 * Comprueba que alcance para $qty unidades. Es la comprobación rápida de antes de
 * crear el pedido; la que de verdad evita vender dos veces la última unidad es la
 * reserva de dox_pos_reserve_stock().
 *
 * @param WC_Product $p   Producto o variación.
 * @param int        $qty Unidades que se piden.
 * @return WP_Error|null Null si alcanza.
 */
function dox_pos_stock_problem( $p, $qty ) {
	$name = dox_pos_item_name( $p );
	if ( ! $p->is_in_stock() ) {
		return new WP_Error( 'dox_pos_sin_stock', sprintf( /* translators: %s: product */ __( '%s is out of stock.', 'dox-pos' ), $name ) );
	}
	if ( ! $p->managing_stock() || $p->backorders_allowed() ) {
		return null;
	}
	list( $free, $held ) = dox_pos_stock_free_sure( $p, $qty );
	// Con real_near > 0, no se pueden vender más piezas que las reales dentro del rango de cercanía.
	$real_max = function_exists( 'dox_pos_real_available_qty' ) ? dox_pos_real_available_qty( $p ) : null;
	$limit    = null === $real_max ? $free : min( $free, $real_max );
	if ( $limit >= $qty ) {
		return null;
	}
	$msg = sprintf( /* translators: 1: product, 2: how many are left, 3: how many were asked for */ __( 'There are %2$d of %1$s left, not %3$d.', 'dox-pos' ), $name, max( 0, $limit ), $qty );
	if ( $held > 0 && ( null === $real_max || $free <= $real_max ) ) {
		/* translators: %d: units held */
		$msg .= ' ' . sprintf( _n( '%d is in a payment in progress.', '%d are in payments in progress.', $held, 'dox-pos' ), $held );
	}
	return new WP_Error( 'dox_pos_sin_stock', $msg );
}

/**
 * Cuando varias líneas del pedido salen del mismo total (tallas que no llevan las suyas sino las
 * del producto, "en conjunto"), comprobarlas de a una no basta: cinco de una talla y cinco de otra
 * pasan las dos con cinco en total. Se suman por el producto que lleva las existencias.
 *
 * @param array $lines   [ [product, qty] ].
 * @param int   $exclude Pedido cuya reserva no cuenta (el que se está creando).
 * @return WP_Error|null Null si alcanza.
 */
function dox_pos_shared_stock_problem( $lines, $exclude = 0, $check_near = true ) {
	$by = array();
	foreach ( $lines as $l ) {
		$p = $l['product'];
		if ( ! $p->managing_stock() || $p->backorders_allowed() ) {
			continue;
		}
		$key = dox_pos_pool_key( $p );
		if ( '' !== $key ) { // La bolsa de su color: se suma con sus hermanas del mismo color.
			$g        = 'pool:' . (int) $p->get_parent_id() . ':' . $key;
			$by[ $g ] = array( 'qty' => ( $by[ $g ]['qty'] ?? 0 ) + (int) $l['qty'], 'n' => ( $by[ $g ]['n'] ?? 0 ) + 1, 'holder' => $p );
			continue;
		}
		$hid = (int) $p->get_stock_managed_by_id();
		if ( $hid === (int) $p->get_id() ) {
			continue; // Lleva las suyas: ya se comprobó sola.
		}
		$by[ $hid ] = array( 'qty' => ( $by[ $hid ]['qty'] ?? 0 ) + (int) $l['qty'], 'n' => ( $by[ $hid ]['n'] ?? 0 ) + 1, 'holder' => null );
	}
	foreach ( $by as $hid => $g ) {
		if ( $g['n'] < 2 ) {
			continue;
		}
		$holder = $g['holder'] ? $g['holder'] : wc_get_product( $hid );
		if ( ! $holder ) {
			continue;
		}
		list( $free, $held ) = dox_pos_stock_free_sure( $holder, $g['qty'], $exclude );
		if ( $free >= $g['qty'] ) {
			continue;
		}
		$name = $g['holder'] ? dox_pos_pool_title( $holder ) : $holder->get_name(); // "Romper Marian · Coral", o el producto.
		$msg  = sprintf( /* translators: 1: product, 2: how many are left, 3: how many the order takes */ __( '%1$s has %2$d left for all its sizes together, and the order takes %3$d.', 'dox-pos' ), $name, max( 0, $free ), $g['qty'] );
		if ( $held > 0 ) {
			/* translators: %d: units held */
			$msg .= ' ' . sprintf( _n( '%d is in a payment in progress.', '%d are in payments in progress.', $held, 'dox-pos' ), $held );
		}
		return new WP_Error( 'dox_pos_sin_stock', $msg );
	}
	// Con real_near > 0 en ventas, varias tallas del mismo grupo pueden competir por la misma pieza real cercana: simulamos su reparto.
	if ( $check_near && function_exists( 'dox_pos_real_near' ) && dox_pos_real_near() > 0 && function_exists( 'dox_pos_real_split' ) ) {
		$rem = array(); // [ rid => piezas restantes ]
		foreach ( $lines as $l ) {
			$p = $l['product'];
			if ( ! $p instanceof WC_Product || ! $p->is_type( 'variation' ) || ! $p->managing_stock() || $p->backorders_allowed() ) {
				continue;
			}
			$split = dox_pos_real_split( $p );
			if ( ! $split || 'unsplit' === $split['state'] ) {
				continue;
			}
			$cands = dox_pos_real_candidates( $p, $split );
			$need  = (int) $l['qty'];
			$got   = 0;
			foreach ( $cands as $c ) {
				$rid = (int) $c['id'];
				if ( ! array_key_exists( $rid, $rem ) ) {
					$rem[ $rid ] = (int) $c['qty'];
				}
				$take = min( $need - $got, max( 0, $rem[ $rid ] ) );
				if ( $take > 0 ) {
					$rem[ $rid ] -= $take;
					$got         += $take;
				}
				if ( $got >= $need ) {
					break;
				}
			}
			if ( $got < $need ) {
				return new WP_Error(
					'dox_pos_sin_stock',
					sprintf(
						/* translators: 1: product, 2: how many are left, 3: how many were asked for */
						__( 'There are %2$d of %1$s left, not %3$d.', 'dox-pos' ),
						dox_pos_item_name( $p ),
						$got,
						$need
					)
				);
			}
		}
	}
	return null;
}

/**
 * Reserva las unidades del pedido con el mecanismo del checkout de WooCommerce
 * (wc_reserve_stock_for_order): un INSERT condicionado que bloquea la fila del
 * inventario mientras compara, así que de dos pedidos simultáneos solo uno la consigue.
 * Si no alcanza, puede ser que otra venta esté descontando y sus unidades se cuenten dos veces: se espera el turno de
 * los productos y se intenta otra vez. Quien tiene unidades de sobra no espera a nadie.
 *
 * @param WC_Order $order Pedido recién guardado, todavía pendiente.
 * @param array    $lines [ [product, qty] ], para decir cuál faltó.
 * @return true|WP_Error
 */
function dox_pos_reserve_stock( $order, $lines ) {
	if ( ! function_exists( 'wc_reserve_stock_for_order' ) ) {
		return true; // WooCommerce anterior a 4.3: queda solo la comprobación previa.
	}
	$out = dox_pos_reserve_stock_try( $order, $lines );
	if ( ! is_wp_error( $out ) || 'dox_pos_sin_stock' !== $out->get_error_code() ) {
		return $out;
	}
	$locks = dox_pos_stock_lock_names( array_column( $lines, 'product' ) );
	if ( ! $locks || ! dox_pos_stock_turn_acquire( $locks ) ) {
		return $out;
	}
	try {
		return dox_pos_reserve_stock_try( $order, $lines );
	} finally {
		dox_pos_pool_lock_release( $locks );
	}
}

/**
 * Un intento de reserva. Las bolsas y los totales compartidos llevan además su candado común, el mismo del checkout,
 * las entradas y las bajas, para que no compitan dos variaciones distintas de la misma bolsa.
 *
 * @param WC_Order $order Pedido pendiente.
 * @param array    $lines [ [product, qty] ].
 * @return true|WP_Error
 */
function dox_pos_reserve_stock_try( $order, $lines ) {
	$pool_locks = function_exists( 'dox_pos_pool_lock_names' ) ? dox_pos_pool_lock_names( array_column( $lines, 'product' ) ) : array();
	if ( $pool_locks && ! dox_pos_pool_lock_acquire( $pool_locks, 10 ) ) {
		return new WP_Error( 'dox_pos_ocupado', __( 'One of the products is being sold on another device. Try again in a moment.', 'dox-pos' ) );
	}
	add_filter( 'woocommerce_query_for_reserved_stock', 'dox_pos_reserved_until_reduced', 20 );
	try {
		if ( $pool_locks ) {
			// Con el candado común de la bolsa puesto, validamos existencias frescas contra la base antes de reservar.
			dox_pos_pool_forget();
			dox_pos_real_forget();
			$fresh = array();
			foreach ( $lines as $l ) {
				$lid = (int) $l['product']->get_id();
				clean_post_cache( $lid );
				if ( $l['product']->get_parent_id() ) {
					$lpid = (int) $l['product']->get_parent_id();
					clean_post_cache( $lpid );
					if ( function_exists( 'dox_pos_real_size_ids' ) ) {
						foreach ( dox_pos_real_size_ids( $lpid ) as $rsid ) {
							clean_post_cache( (int) $rsid );
						}
					}
				}
				$fp = wc_get_product( $lid );
				if ( $fp ) {
					$err = dox_pos_stock_problem( $fp, (int) $l['qty'] );
					if ( $err ) {
						return $err;
					}
					$fresh[] = array( 'product' => $fp, 'qty' => (int) $l['qty'] );
				}
			}
			$shared_err = dox_pos_shared_stock_problem( $fresh, $order->get_id() );
			if ( $shared_err ) {
				return $shared_err;
			}
		}
		wc_reserve_stock_for_order( $order );
	} catch ( Exception $e ) {
		// WooCommerce ya soltó lo que este pedido llegó a reservar. Se busca la línea que faltó,
		// leyendo el producto de nuevo: el otro pedido pudo descontar ya.
		foreach ( $lines as $l ) {
			$p = wc_get_product( $l['product']->get_id() );
			if ( ! $p || ! $p->managing_stock() || $p->backorders_allowed() ) {
				continue;
			}
			list( $free ) = dox_pos_stock_free( $p, $order->get_id() );
			if ( $free < $l['qty'] ) {
				return new WP_Error( 'dox_pos_sin_stock', sprintf( /* translators: 1: product, 2: how many are left, 3: how many were asked for */ __( 'There are %2$d of %1$s left, not %3$d: it was just sold somewhere else.', 'dox-pos' ), dox_pos_item_name( $p ), max( 0, $free ), $l['qty'] ) );
			}
		}
		$shared = dox_pos_shared_stock_problem( $lines, $order->get_id() );
		if ( $shared ) {
			return $shared;
		}
		return new WP_Error( 'dox_pos_sin_stock', __( 'One of the products was just sold somewhere else. Check the stock and try again.', 'dox-pos' ) );
	} finally {
		remove_filter( 'woocommerce_query_for_reserved_stock', 'dox_pos_reserved_until_reduced', 20 );
		if ( $pool_locks ) {
			dox_pos_pool_lock_release( $pool_locks );
		}
	}
	return true;
}

/**
 * Al reservar en la caja, la reserva de otro pedido cuenta hasta que se suelta (al descontar), esté en el estado que
 * esté. WooCommerce anterior a la 11.3.1 deja de contarla en cuanto el pedido figura como pagado, y cualquiera si otro
 * plugin deja lo pagado en un estado suyo: en ese hueco, la misma unidad se vendía dos veces. Lo cancelado no cuenta.
 *
 * @param string $query La consulta de WooCommerce, ya preparada.
 * @return string
 */
function dox_pos_reserved_until_reduced( $query ) {
	$out = preg_replace( '/((?:posts\.post_|orders\.)status) IN \([^)]*\)/', "( $0 OR $1 NOT IN ( 'wc-cancelled', 'wc-refunded', 'wc-failed', 'trash', 'auto-draft' ) )", (string) $query, 1 );
	return is_string( $out ) ? $out : (string) $query; // Sin consulta, WooCommerce no dejaría reservar nada.
}

/**
 * El turno de unos productos: uno por bolsa, por total compartido o por cada producto o talla que lleva sus existencias.
 * Lo tiene quien las está descontando. Es distinto del candado de las bolsas: quien solo reserva no espera a un
 * descuento lento. Van ordenados: todos los piden en el mismo orden y no se traban.
 *
 * @param WC_Product[] $products Productos o variaciones.
 * @return string[]
 */
function dox_pos_stock_lock_names( $products ) {
	global $wpdb;
	$names = array();
	foreach ( (array) $products as $p ) {
		if ( $p instanceof WC_Product && $p->managing_stock() && ! $p->backorders_allowed() ) {
			$shared  = dox_pos_pool_lock_names( array( $p ) );
			$names[] = 'dox_pos_stock_' . md5( DB_NAME . $wpdb->prefix . ( $shared ? $shared[0] : $p->get_id() ) ); // Los candados son de todo el servidor de base de datos, no de cada tienda.
		}
	}
	$names = array_values( array_unique( $names ) );
	sort( $names, SORT_STRING );
	return $names;
}

/**
 * Pide el turno de unos productos. Toda la petición comparte unos 3 segundos de espera, y si una vez no llegó, las
 * siguientes solo miran si está libre: con un plugin lento en el descuento de otra venta, esta no se queda esperando en
 * cada producto. Ir sin turno no vende de más; como mucho, rechaza una venta que cabía.
 *
 * @param string[] $names Resultado de dox_pos_stock_lock_names().
 * @param int      $max   Lo más que se espera por cada uno, en segundos.
 * @return bool
 */
function dox_pos_stock_turn_acquire( $names, $max = 3 ) {
	static $left = 3.0;
	$taken = array();
	foreach ( $names as $name ) {
		$start = microtime( true );
		$got   = dox_pos_pool_lock_acquire( array( $name ), min( $max, (int) round( $left ) ) );
		$left  = $got ? max( 0.0, $left - ( microtime( true ) - $start ) ) : 0.0;
		if ( ! $got ) {
			dox_pos_pool_lock_release( $taken );
			return false;
		}
		$taken[] = $name;
	}
	return true;
}

add_filter( 'woocommerce_can_reduce_order_stock', 'dox_pos_stock_turn_on_reduce', PHP_INT_MAX, 2 );
/**
 * WooCommerce va a descontar un pedido, de la caja o de la web: toma el turno de sus productos, para que ninguna venta
 * de la caja los cuente a medias. La venta ya está hecha: si el turno no llega en un segundo se descuenta sin él.
 *
 * @param bool     $can   Si se descuenta.
 * @param WC_Order $order Pedido.
 * @return bool
 */
function dox_pos_stock_turn_on_reduce( $can, $order = null ) {
	if ( ! $can || ! $order instanceof WC_Order ) {
		return $can;
	}
	dox_pos_stock_turn_end(); // De un pedido anterior de esta misma petición que se cortó a medias.
	$products = array();
	foreach ( $order->get_items() as $item ) {
		$products[] = $item instanceof WC_Order_Item_Product && ! $item->get_meta( '_reduced_stock' ) ? $item->get_product() : null;
	}
	$locks = dox_pos_stock_lock_names( $products );
	if ( $locks && dox_pos_stock_turn_acquire( $locks, 1 ) ) {
		$GLOBALS['dox_pos_stock_turn'] = array( 'order' => (int) $order->get_id(), 'locks' => $locks );
	}
	return $can;
}

add_action( 'woocommerce_reduce_order_item_stock', 'dox_pos_stock_lower_held', 0, 3 );
/**
 * Lo que ya bajó de las existencias deja de contar como reservado. WooCommerce lo hace desde la 11.3.1; en los
 * anteriores la reserva entera sigue hasta después de descontar, y la caja la cuenta (dox_pos_reserved_until_reduced).
 *
 * @param WC_Order_Item_Product $item   Línea.
 * @param array                 $change {product, from, to}.
 * @param WC_Order              $order  Pedido.
 */
function dox_pos_stock_lower_held( $item, $change, $order ) {
	global $wpdb;
	if ( empty( $wpdb->wc_reserved_stock ) || method_exists( '\Automattic\WooCommerce\Checkout\Helpers\ReserveStock', 'lower_held_stock_for_product' ) || dox_pos_stock_lost( $change['product']->get_stock_managed_by_id() ) ) {
		return;
	}
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->wc_reserved_stock} SET stock_quantity = GREATEST( 0, stock_quantity - %f ) WHERE order_id = %d AND product_id = %d", (float) $change['from'] - (float) $change['to'], $order->get_id(), $change['product']->get_stock_managed_by_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

// Ya descontado: antes de los correos de "quedan pocas" y "agotado", que tardan, y si no los hay, al terminar. Y después
// del cambio de estado, por si otro plugin dijo que no se descontara cuando el turno ya estaba tomado.
foreach ( array( 'woocommerce_low_stock', 'woocommerce_no_stock', 'woocommerce_reduce_order_stock' ) as $dox_pos_hook ) {
	add_action( $dox_pos_hook, 'dox_pos_stock_turn_end', 0, 0 );
}
foreach ( array( 'woocommerce_order_status_processing', 'woocommerce_order_status_on-hold', 'woocommerce_order_status_completed', 'woocommerce_payment_complete' ) as $dox_pos_hook ) {
	add_action( $dox_pos_hook, 'dox_pos_stock_turn_end', 11, 0 ); // WooCommerce descuenta en el 10.
}
unset( $dox_pos_hook );
/**
 * Suelta el turno que tenga esta petición.
 */
function dox_pos_stock_turn_end() {
	$turn = $GLOBALS['dox_pos_stock_turn'] ?? null;
	unset( $GLOBALS['dox_pos_stock_turn'] );
	if ( $turn ) {
		dox_pos_pool_lock_release( $turn['locks'] );
	}
}

add_action( 'woocommerce_order_note_added', 'dox_pos_stock_turn_on_note', 10, 2 );
/**
 * Si algo revienta al descontar, los avisos de arriba no llegan: WooCommerce atrapa el error y deja una nota en el pedido.
 *
 * @param int      $note_id Nota.
 * @param WC_Order $order   Pedido.
 */
function dox_pos_stock_turn_on_note( $note_id, $order = null ) {
	if ( $order instanceof WC_Order && (int) $order->get_id() === ( $GLOBALS['dox_pos_stock_turn']['order'] ?? 0 ) ) {
		dox_pos_stock_turn_end();
	}
}

/**
 * El descuento de la caja aplica solo sobre los productos (nunca sobre el envío ni sobre un abono al saldo).
 * WooCommerce prorratea los cargos negativos sobre envío y otros cargos; aquí lo restringimos a las líneas de producto
 * para que un producto con 100% de descuento y envío sin IVA deje $0 de impuesto y no descuadre el total ni el IVA.
 *
 * @param WC_Order_Item_Fee $fee               El cargo.
 * @param array             $calculate_tax_for Ubicación fiscal.
 */
add_action( 'woocommerce_order_item_fee_after_calculate_taxes', 'dox_pos_discount_fee_taxes', 10, 2 );
function dox_pos_discount_fee_taxes( $fee, $calculate_tax_for = array() ) {
	if ( 'discount' !== (string) $fee->get_meta( '_dox_pos_fee', true, 'edit' ) ) {
		return;
	}
	$total = (float) $fee->get_total();
	if ( $total >= 0 || ! wc_tax_enabled() ) {
		return;
	}
	$order = $fee->get_order();
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	$costs = array();
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$line_tot = (float) $item->get_total();
		if ( $line_tot <= 0 ) {
			continue;
		}
		$cls           = 'taxable' === $item->get_tax_status() ? (string) $item->get_tax_class() : 'non-taxable';
		$costs[ $cls ] = ( $costs[ $cls ] ?? 0.0 ) + $line_tot;
	}
	$total_costs = array_sum( $costs );
	if ( $total_costs <= 0 ) {
		$fee->set_taxes( false );
		return;
	}
	$loc            = is_array( $calculate_tax_for ) ? $calculate_tax_for : array();
	$discount_taxes = array();
	foreach ( $costs as $tax_class => $class_cost ) {
		if ( 'non-taxable' === $tax_class ) {
			continue;
		}
		$prop              = $total * ( $class_cost / $total_costs );
		$loc['tax_class']  = $tax_class;
		$rates             = WC_Tax::find_rates( $loc );
		$discount_taxes    = wc_array_merge_recursive_numeric( $discount_taxes, WC_Tax::calc_tax( $prop, $rates ) );
	}
	$fee->set_taxes( array( 'total' => $discount_taxes ) );
}

// La reserva de la caja dura segundos; si la tienda tiene "retener inventario" en 0
// minutos, WooCommerce no reservaría nada y se perdería la protección (también en pedidos web con bolsas o tallas reales).
add_filter( 'woocommerce_order_hold_stock_minutes', 'dox_pos_hold_stock_minutes', 10, 2 );
function dox_pos_hold_stock_minutes( $minutes, $order ) {
	if ( ! $order instanceof WC_Order ) {
		return $minutes;
	}
	if ( DOX_POS_VIA === $order->get_created_via() ) {
		return 5;
	}
	if ( (int) $minutes < 1 && function_exists( 'dox_pos_pool_lock_names' ) ) {
		$prods = array();
		foreach ( $order->get_items( 'line_item' ) as $it ) {
			$p = $it->get_product();
			if ( $p ) {
				$prods[] = $p;
			}
		}
		if ( $prods && dox_pos_pool_lock_names( $prods ) ) {
			return 5;
		}
	}
	return $minutes;
}

/**
 * Programa la liberación del apartado.
 */
function dox_pos_schedule_release( $order_id, $hours ) {
	if ( function_exists( 'as_schedule_single_action' ) ) {
		as_unschedule_all_actions( 'dox_pos_release_hold', array( 'order_id' => $order_id ), 'dox-pos' );
		as_schedule_single_action( time() + $hours * HOUR_IN_SECONDS, 'dox_pos_release_hold', array( 'order_id' => $order_id ), 'dox-pos' );
	}
}

/**
 * Se vence el plazo: si sigue en espera, se cancela y WooCommerce devuelve el stock.
 */
add_action( 'dox_pos_release_hold', 'dox_pos_release_hold' );
function dox_pos_release_hold( $order_id ) {
	$order_id = (int) $order_id;
	if ( ! dox_pos_order_lock( $order_id ) ) {
		return;
	}
	try {
		$order = dox_pos_order_fresh( $order_id );
		// Un apartado cuyo enlace de pago falló queda en failed: también debe vencerse al cumplir su plazo.
		if ( $order && in_array( $order->get_status(), array( 'on-hold', 'failed' ), true ) && DOX_POS_VIA === $order->get_created_via() ) {
			// Con abonos no se cancela solo: la clienta ya pagó una parte. Queda vencido, en el Panel, hasta
			// que la tienda le alargue el plazo o lo cancele (y entonces decide qué pasa con su dinero).
			// Cuentan los abonos, no el saldo que ya tenía y usó al apartar (ese vuelve a su saldo al cancelarse).
			if ( dox_pos_order_layaway_deposits( $order ) > 0 ) {
				if ( ! $order->get_meta( '_dox_pos_hold_expired_noted' ) ) {
					$order->update_meta_data( '_dox_pos_hold_expired_noted', 1 );
					$order->save_meta_data();
					$order->add_order_note( __( 'Layaway expired. It has deposits, so it was not cancelled: extend the deadline or cancel it from the register.', 'dox-pos' ) );
				}
				return;
			}
			$ckey   = (string) $order->get_meta( '_dox_pos_credit_key' );
			$ckey   = '' !== $ckey ? $ckey : ( function_exists( 'dox_pos_credit_key' ) ? dox_pos_credit_key( $order->get_billing_phone() ) : '' );
			$locked = '' !== $ckey && function_exists( 'dox_pos_credit_lock' ) ? dox_pos_credit_lock( $ckey ) : false;
			if ( '' !== $ckey && ! $locked ) {
				return; // Otro proceso está moviendo el saldo de esta clienta: se reintentará.
			}
			try {
				$ctx = dox_pos_stock_context( 'release', $order->get_id(), __( 'The deadline passed', 'dox-pos' ) );
				$order->update_status( 'cancelled', __( 'Layaway expired: the stock is released.', 'dox-pos' ) );
				dox_pos_stock_context_end( $ctx );
			} finally {
				if ( $locked ) {
					dox_pos_credit_unlock( $ckey );
				}
			}
		}
	} finally {
		dox_pos_order_unlock( $order_id );
	}
}

/**
 * El pedido sobre el que se actúa: uno de la caja o, si el ajuste enseña los de la
 * web, cualquiera de la tienda.
 *
 * @return WC_Order|WP_Error
 */
function dox_pos_get_own_order( $id ) {
	$order = wc_get_order( (int) $id );
	if ( ! $order instanceof WC_Order ) {
		return new WP_Error( 'dox_pos_no_existe', __( 'That order does not exist.', 'dox-pos' ) );
	}
	if ( DOX_POS_VIA !== $order->get_created_via() && ! dox_pos_show_web_orders() ) {
		return new WP_Error( 'dox_pos_no_es_de_la_caja', __( 'That order is not from the register.', 'dox-pos' ) );
	}
	return $order;
}

/**
 * Lo que impide anular un pedido antes de mirar qué se hace con sus abonos. Lo usan la acción "cancel" y los
 * botones que la app recibe (includes/app-api.php), para que nunca ofrezca lo que el servidor va a negar.
 *
 * @param WC_Order $order El pedido.
 * @return WP_Error|null
 */
function dox_pos_cancel_problem( $order ) {
	if ( $order->has_status( array( 'cancelled', 'refunded' ) ) ) {
		return new WP_Error( 'dox_pos_estado', __( 'That order was already cancelled.', 'dox-pos' ) );
	}
	if ( (float) $order->get_total_refunded() > 0 || ! empty( $order->get_refunds() ) || (bool) $order->get_meta( '_dox_pos_return_reversed' ) || ( function_exists( 'dox_pos_order_layaway_deposits_refunded' ) && dox_pos_order_layaway_deposits_refunded( $order ) > 0 ) ) {
		return new WP_Error( 'dox_pos_reembolsado', __( 'This order already has a refund and cannot be cancelled. Process a return for the remaining items instead.', 'dox-pos' ) );
	}
	// El rol Caja anula lo abierto de la caja; lo enviado/entregado y los pedidos web ya pagados, solo quien administra.
	if ( ! dox_pos_can_cancel_from( $order, $order->get_status() ) ) {
		return new WP_Error( 'dox_pos_permiso', __( 'Only administrators and shop managers can cancel an order that was already shipped or delivered.', 'dox-pos' ) );
	}
	// Un abono ligado a un apartado abierto o ya pagado no se anula suelto; si el apartado ya se canceló/liberó, sí se deja limpiar (si el saldo no se gastó).
	$of = wc_get_order( (int) $order->get_meta( '_dox_pos_layaway_of' ) );
	if ( $of && dox_pos_layaway_open( $of ) ) {
		/* translators: %s: layaway order number */
		return new WP_Error( 'dox_pos_estado', sprintf( __( 'This is a deposit on layaway #%s. To give it back, release the layaway.', 'dox-pos' ), $of->get_order_number() ) );
	}
	if ( $of && ! $of->has_status( array( 'cancelled', 'refunded' ) ) ) {
		/* translators: %s: layaway order number */
		return new WP_Error( 'dox_pos_estado', sprintf( __( 'This deposit belongs to layaway #%s, which is already paid.', 'dox-pos' ), $of->get_order_number() ) );
	}
	return null;
}

/**
 * Cambios de estado desde la lista de pedidos.
 *
 * @param int    $id     Pedido.
 * @param string $action paid | release | shipped | delivered | cancel | restore | loss | deposit | deadline | photo.
 * @param array  $extra  carrier, tracking (shipped); amount, note (loss); payment (paid: con qué se pagó el resto de un
 *                       apartado); amount, payment, ref (deposit); ref (restore); hours (deadline: 0 = sin vencer); line, image (photo:
 *                       la foto de una línea vendida sin producto, ya subida por sale/image); refund y
 *                       refund_payment (release, cancel: devolver en dinero los abonos de un apartado en vez de dejarlos en su saldo).
 * @return array|WP_Error
 */
function dox_pos_order_action( $id, $action, $extra = array() ) {
	static $locked   = false;
	static $in_shift = false;
	// Pueden sacar dinero del cajón o devolver la venta a su turno: que no se cierre la caja a la mitad. Por fuera de los
	// demás candados, venga de la caja, de la app o del asistente del Pro.
	if ( ! $locked && ! $in_shift && in_array( $action, array( 'release', 'cancel', 'restore' ), true ) ) {
		$in_shift = true;
		try {
			return dox_pos_counter_in_shift( fn() => dox_pos_order_action( $id, $action, $extra ) );
		} finally {
			$in_shift = false;
		}
	}
	// Candado por pedido para evitar doble clic o carrera contra el cron de vencimiento (incluso en pedidos sin saldo o al abonar).
	if ( ! $locked && in_array( $action, array( 'paid', 'release', 'cancel', 'restore', 'deposit' ), true ) ) {
		if ( ! dox_pos_order_lock( $id ) ) {
			return new WP_Error( 'dox_pos_ocupado', __( 'This order is being updated on another device. Try again in a moment.', 'dox-pos' ) );
		}
		$locked = true;
		try {
			dox_pos_order_fresh( $id ); // Mientras se esperaba, otro pudo cambiarlo.
			$order = dox_pos_get_own_order( $id );
			if ( is_wp_error( $order ) ) {
				return $order;
			}
			$needs_credit_lock = dox_pos_is_layaway( $order ) || ( in_array( $action, array( 'cancel', 'restore' ), true ) && ( '' !== (string) $order->get_meta( '_dox_pos_credit_key' ) || dox_pos_order_credit_used( $order ) > 0 || dox_pos_order_deposit( $order ) > 0 ) );
			$key               = '';
			if ( $needs_credit_lock ) {
				$key = (string) $order->get_meta( '_dox_pos_credit_key' );
				$key = '' !== $key ? $key : dox_pos_credit_key( $order->get_billing_phone() );
				if ( '' !== $key && ! dox_pos_credit_lock( $key ) ) {
					return new WP_Error( 'dox_pos_ocupado', __( 'That balance is being used on another device. Try again in a moment.', 'dox-pos' ) );
				}
			}
			try {
				return dox_pos_order_action( $id, $action, $extra ); // Ya con candado de pedido (y saldo): vuelve a leer el pedido fresco.
			} finally {
				if ( '' !== $key ) {
					dox_pos_credit_unlock( $key );
				}
			}
		} finally {
			$locked = false;
			dox_pos_order_unlock( $id );
		}
	}
	$order = dox_pos_get_own_order( $id );
	if ( is_wp_error( $order ) ) {
		return $order;
	}
	$who  = dox_pos_actor()->display_name;
	$caja = DOX_POS_VIA === $order->get_created_via();
	$boss = dox_pos_actor_can( 'manage_woocommerce' ); // Administradores y gerentes de tienda (respetando PIN).
	// Los correos al administrador sobran también aquí: el cambio lo acaba de hacer la tienda misma
	// desde la caja (WooCommerce avisa "Pedido cancelado" hasta cuando lo cancela uno mismo).
	$muted_mails = array( 'new_order', 'cancelled_order', 'failed_order' );
	foreach ( $muted_mails as $mail ) {
		add_filter( 'woocommerce_email_enabled_' . $mail, '__return_false' );
	}
	try {
		switch ( $action ) {
			case 'paid':
				// En la web, "fallido" es un pago que la pasarela rechazó y que puede haber entrado por otro lado.
				if ( ! $order->has_status( array( 'on-hold', 'pending', 'failed' ) ) || ( $caja && dox_pos_is_layaway( $order ) && ! dox_pos_layaway_open( $order ) ) ) {
					return new WP_Error( 'dox_pos_estado', $caja ? __( 'That order is no longer on layaway.', 'dox-pos' ) : __( 'That order is no longer awaiting payment.', 'dox-pos' ) );
				}
				// Dar por pagado un pedido de la web (un pago que la pasarela no confirmó) es decisión de quien administra.
				if ( ! $caja && ! $boss ) {
					return new WP_Error( 'dox_pos_permiso', __( 'Only administrators and shop managers can confirm the payment of a website order.', 'dox-pos' ) );
				}
				// Un apartado: se cobra lo que falta, con la forma de pago con que entró.
				if ( $caja && dox_pos_is_layaway( $order ) ) {
					$done = dox_pos_layaway_complete( $order, (string) ( $extra['payment'] ?? '' ) );
					if ( is_wp_error( $done ) ) {
						return $done;
					}
					break;
				}
				as_unschedule_all_actions( 'dox_pos_release_hold', array( 'order_id' => $order->get_id() ), 'dox-pos' );
				$order->delete_meta_data( '_dox_pos_hold_until' );
				$order->add_order_note( sprintf( /* translators: %s: who confirmed it */ __( 'Payment confirmed from the register by %s.', 'dox-pos' ), $who ) );
				$order->payment_complete();
				break;
			case 'deposit':
				$r = dox_pos_layaway_add_deposit( $order->get_id(), $extra['amount'] ?? '', (string) ( $extra['payment'] ?? '' ), (string) ( $extra['ref'] ?? '' ) );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				break;
			case 'deadline':
				$r = dox_pos_layaway_change_deadline( $order, $extra['hours'] ?? null );
				if ( is_wp_error( $r ) ) {
					return $r;
				}
				break;
			case 'release':
				// Liberar es solo para los apartados de la caja; un pedido de la web se anula.
				if ( ! $caja || ! $order->has_status( array( 'on-hold', 'pending', 'failed' ) ) || ( dox_pos_is_layaway( $order ) && ! dox_pos_layaway_open( $order ) ) ) {
					return new WP_Error( 'dox_pos_estado', __( 'That order is no longer on layaway.', 'dox-pos' ) );
				}
				$ok = dox_pos_layaway_refund_check( $extra, $order );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
				as_unschedule_all_actions( 'dox_pos_release_hold', array( 'order_id' => $order->get_id() ), 'dox-pos' );
				$ctx = dox_pos_stock_context( 'release', $order->get_id() );
				try {
					$order->update_status( 'cancelled', sprintf( /* translators: %s: who released it */ __( 'Layaway released from the register by %s.', 'dox-pos' ), $who ) );
				} finally {
					dox_pos_stock_context_end( $ctx );
				}
				$warn = dox_pos_stock_return_warning( $order->get_id() );
				// Sus abonos ya volvieron al saldo de la clienta (credit.php); si la tienda prefiere devolver el dinero, se devuelve.
				if ( ! empty( $extra['refund'] ) ) {
					$warn = trim( $warn . ' ' . dox_pos_layaway_refund_warning( dox_pos_layaway_refund_deposits( wc_get_order( $order->get_id() ), (string) ( $extra['refund_payment'] ?? '' ) ) ) );
				}
				break;
			case 'shipped':
				if ( ! $order->has_status( 'processing' ) ) {
					return new WP_Error( 'dox_pos_estado', __( 'Only an order that is ready to ship can be marked as shipped.', 'dox-pos' ) );
				}
				$carrier  = sanitize_text_field( $extra['carrier'] ?? '' );
				$guide    = sanitize_text_field( $extra['tracking'] ?? '' );
				$tracking = trim( $carrier . ' ' . $guide );
				if ( $tracking ) {
					$order->update_meta_data( '_dox_pos_tracking', $tracking );
					$order->update_meta_data( '_dox_pos_carrier', $carrier );
					$order->update_meta_data( '_dox_pos_guide', $guide );
					$url = dox_pos_tracking_url( $carrier, $guide );
					if ( '' !== $url ) {
						$order->update_meta_data( '_dox_pos_tracking_url', $url );
					} else {
						$order->delete_meta_data( '_dox_pos_tracking_url' );
					}
				}
				$order->update_status( 'enviado', sprintf( /* translators: 1: tracking number, 2: who marked it */ __( 'Shipped. %1$s Marked by %2$s.', 'dox-pos' ), $tracking, $who ) );
				$ship = dox_pos_ship_notify( $order ); // El correo a la clienta (si tiene) y el WhatsApp listo.
				break;
			case 'delivered':
				if ( ! $order->has_status( array( 'enviado', 'processing' ) ) ) {
					return new WP_Error( 'dox_pos_estado', __( 'That order is not on its way.', 'dox-pos' ) );
				}
				$order->update_status( 'completed', sprintf( /* translators: %s: who marked it */ __( 'Delivered. Marked by %s.', 'dox-pos' ), $who ) );
				break;
			case 'cancel':
				$no = dox_pos_cancel_problem( $order );
				if ( $no ) {
					return $no;
				}
				$layaway = $caja && dox_pos_is_layaway( $order );
				if ( $layaway ) {
					$ok = dox_pos_layaway_refund_check( $extra, $order );
					if ( is_wp_error( $ok ) ) {
						return $ok;
					}
				}
				$can = dox_pos_credit_can_cancel( $order ); // Un abono cuyo saldo ya se gastó no se anula sin más.
				if ( is_wp_error( $can ) ) {
					return $can;
				}
				as_unschedule_all_actions( 'dox_pos_release_hold', array( 'order_id' => $order->get_id() ), 'dox-pos' );
				$order->update_status( 'cancelled', sprintf( /* translators: %s: who voided it */ __( 'Cancelled from the register by %s. The stock goes back.', 'dox-pos' ), $who ) );
				$warn = dox_pos_stock_return_warning( $order->get_id() );
				if ( $layaway && ! empty( $extra['refund'] ) ) {
					$warn = trim( $warn . ' ' . dox_pos_layaway_refund_warning( dox_pos_layaway_refund_deposits( wc_get_order( $order->get_id() ), (string) ( $extra['refund_payment'] ?? '' ) ) ) );
				}
				break;
			case 'restore':
				// La caja web no la manda; las apps mandan un UUID. Se guarda en el pedido: corta y sin nada raro.
				if ( isset( $extra['ref'] ) && ( ! is_string( $extra['ref'] ) || ! preg_match( '/^[A-Za-z0-9._-]{1,64}$/D', $extra['ref'] ) ) ) {
					return dox_pos_app_bad_value( 'ref' );
				}
				$warn = dox_pos_restore_order( $order, $extra['ref'] ?? '' );
				if ( is_wp_error( $warn ) ) {
					return $warn;
				}
				break;
			case 'loss':
				// La pérdida: lo que ese pedido costó de más (un envío más caro de lo cobrado, un flete
				// devuelto, un arreglo). En cualquier estado, que a veces se sabe después de entregar. Con
				// 0 se quita. Solo quien administra la tienda.
				if ( ! dox_pos_can_see_losses() ) {
					return new WP_Error( 'dox_pos_permiso', __( 'Only administrators and shop managers can note a loss.', 'dox-pos' ) );
				}
				$amount = dox_pos_parse_money( $extra['amount'] ?? '' );
				$amount = null === $amount ? 0.0 : max( 0.0, $amount );
				$note   = sanitize_text_field( $extra['note'] ?? '' );
				$was    = dox_pos_order_loss( $order );
				if ( $amount > 0 ) {
					$order->update_meta_data( '_dox_pos_loss', wc_format_decimal( $amount, 2 ) );
					$order->update_meta_data( '_dox_pos_loss_note', $note );
					dox_pos_add_private_order_note( $order, trim( sprintf( /* translators: 1: amount, 2: who noted it, 3: reason */ __( 'Loss of %1$s noted from the register by %2$s. %3$s', 'dox-pos' ), dox_pos_money( $amount, $order->get_currency() ), $who, $note ) ), 'loss' );
				} else {
					$order->delete_meta_data( '_dox_pos_loss' );
					$order->delete_meta_data( '_dox_pos_loss_note' );
					if ( $was > 0 ) {
						dox_pos_add_private_order_note( $order, sprintf( /* translators: %s: who removed it */ __( 'Loss removed from the register by %s.', 'dox-pos' ), $who ), 'loss' );
					}
				}
				$order->save();
				if ( function_exists( 'dox_pos_bump_dash_ver' ) ) {
					dox_pos_bump_dash_ver();
				}
				break;
			case 'photo':
				// Poner o cambiar la foto de lo que se vendió sin producto (un personalizado) después de la venta.
				// La foto ya subió por sale/image y sigue pendiente; aquí pasa a ser de la línea. La anterior se
				// queda en la biblioteca de medios: no se borra nada.
				$item = $order->get_item( (int) ( $extra['line'] ?? 0 ) );
				if ( ! $item instanceof WC_Order_Item_Product || ! $item->get_meta( '_dox_pos_free' ) ) {
					return new WP_Error( 'dox_pos_foto', __( 'Only what was sold without a product takes a photo here.', 'dox-pos' ) );
				}
				$image = (int) ( $extra['image'] ?? 0 );
				if ( ! dox_pos_line_image_ok( $image ) ) {
					return new WP_Error( 'dox_pos_foto', __( 'That photo is not pending.', 'dox-pos' ) );
				}
				$item->update_meta_data( '_dox_pos_image', $image );
				$item->save();
				delete_post_meta( $image, '_dox_pos_pending' ); // Ya es de la venta: la limpieza diaria no la borra.
				/* translators: 1: line name, 2: who changed it */
				$order->add_order_note( sprintf( __( 'Photo of “%1$s” added from the register by %2$s.', 'dox-pos' ), $item->get_name(), $who ) );
				$order->save();
				break;
			default:
				return new WP_Error( 'dox_pos_accion', __( 'Unknown action.', 'dox-pos' ) );
		}
	} finally {
		foreach ( $muted_mails as $mail ) {
			remove_filter( 'woocommerce_email_enabled_' . $mail, '__return_false' );
		}
	}
	$out = dox_pos_format_orders( array( wc_get_order( $order->get_id() ) ) )[0];
	if ( isset( $ship ) ) {
		$out['ship'] = $ship;
	}
	if ( ! empty( $warn ) ) {
		$out['warning'] = $warn;
	}
	return $out;
}

/**
 * Conteo real de pedidos pendientes por estado de caja (coincide con el Panel aunque haya más de 80 pedidos).
 *
 * @return array<string,int>
 */
function dox_pos_order_status_counts() {
	$args = array(
		'limit'  => 300, // Mismo tope que el Panel (dashboard.php): evita cargar miles de pedidos web sin pagar.
		'type'   => 'shop_order',
		'status' => array( 'wc-pending', 'wc-on-hold', 'wc-processing', 'wc-enviado', 'wc-failed' ),
	);
	if ( ! dox_pos_show_web_orders() ) {
		$args['created_via'] = DOX_POS_VIA;
	}
	$out = array(
		'por_enviar'    => 0,
		'enviado'       => 0,
		'apartado'      => 0,
		'por_confirmar' => 0,
		'sin_pagar'     => 0,
	);
	foreach ( wc_get_orders( $args ) as $o ) {
		if ( $o->get_meta( '_dox_pos_layaway_of' ) ) {
			continue;
		}
		$st = $o->get_status();
		if ( 'processing' === $st ) {
			++$out['por_enviar'];
		} elseif ( 'enviado' === $st ) {
			++$out['enviado'];
		} elseif ( 'caja' === dox_pos_order_origin( $o ) ) {
			++$out['apartado'];
		} elseif ( 'on-hold' === $st ) {
			++$out['por_confirmar'];
		} elseif ( 'pending' === $st ) {
			++$out['sin_pagar'];
		}
	}
	return $out;
}

/**
 * Los pedidos, los más recientes primero: los de la caja y, si el ajuste lo dice
 * (de fábrica sí), también los de la página web y los hechos a mano en WooCommerce.
 * Con $q, solo los que coinciden (de cualquier fecha, no solo los últimos).
 * Con $status, solo los de ese estado de caja (por_enviar, apartado, por_confirmar, enviado, sin_pagar, entregado).
 *
 * @param int    $limit  Cuántos como mucho.
 * @param string $q      Lo que se busca: nombre, teléfono, correo, dirección, producto o número de pedido.
 * @param string $status Estado de caja opcional.
 */
function dox_pos_list_orders( $limit = 80, $q = '', $status = '' ) {
	$all_statuses = array( 'wc-pending', 'wc-on-hold', 'wc-processing', 'wc-enviado', 'wc-completed', 'wc-cancelled', 'wc-failed', 'wc-refunded' );
	$status       = in_array( $status, array( 'por_enviar', 'apartado', 'por_confirmar', 'enviado', 'sin_pagar', 'entregado' ), true ) ? $status : '';
	$args         = array(
		'limit'   => $limit,
		'type'    => 'shop_order', // Sin esto entran también los reembolsos, que no son pedidos.
		'orderby' => 'date',
		'order'   => 'DESC',
		'status'  => $all_statuses,
	);
	if ( ! dox_pos_show_web_orders() ) {
		$args['created_via'] = DOX_POS_VIA;
	}
	$q = trim( ltrim( trim( $q ), '#' ) );
	if ( '' !== $q ) {
		$out = array();
		foreach ( dox_pos_search_order_ids( $q ) as $id ) {
			$o = wc_get_order( $id );
			if ( ! $o instanceof WC_Order || 'shop_order' !== $o->get_type() || ! in_array( 'wc-' . $o->get_status(), $args['status'], true ) || $o->get_meta( '_dox_pos_layaway_of' ) ) {
				continue;
			}
			if ( isset( $args['created_via'] ) && DOX_POS_VIA !== $o->get_created_via() ) {
				continue;
			}
			$out[] = $o;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return dox_pos_format_orders( $out );
	}
	// Filtro por estado de caja en servidor: no se queda cortado a los últimos 80 pedidos totales.
	$origin_filter = '';
	if ( 'por_enviar' === $status ) {
		$args['status'] = array( 'wc-processing' );
	} elseif ( 'enviado' === $status ) {
		$args['status'] = array( 'wc-enviado' );
	} elseif ( 'entregado' === $status ) {
		$args['status'] = array( 'wc-completed' );
	} elseif ( 'apartado' === $status ) {
		$args['status']      = array( 'wc-on-hold', 'wc-pending', 'wc-failed' );
		$args['created_via'] = DOX_POS_VIA;
		$origin_filter       = 'caja';
	} elseif ( 'por_confirmar' === $status ) {
		$args['status'] = array( 'wc-on-hold' );
		$origin_filter  = 'web';
	} elseif ( 'sin_pagar' === $status ) {
		$args['status'] = array( 'wc-pending' );
		$origin_filter  = 'web';
	}
	// Los abonos de un apartado no son ventas aparte: se quitan en PHP, porque con los pedidos guardados como
	// entradas (sin HPOS) WooCommerce ignora meta_query. Se piden por páginas hasta juntar el límite.
	$out   = array();
	$page  = 1;
	$count = 0;
	do {
		$args['paged'] = $page;
		$batch         = wc_get_orders( $args );
		$more          = count( $batch ) >= $limit;
		foreach ( $batch as $o ) {
			if ( $o->get_meta( '_dox_pos_layaway_of' ) ) {
				continue;
			}
			if ( 'caja' === $origin_filter && 'caja' !== dox_pos_order_origin( $o ) ) {
				continue;
			}
			if ( 'web' === $origin_filter && 'caja' === dox_pos_order_origin( $o ) ) {
				continue;
			}
			$out[] = $o;
			++$count;
		}
		++$page;
	} while ( $more && $count < $limit && $page <= 10 );
	$out = array_slice( $out, 0, $limit );
	// Las ventas de otro día de la última semana: por su fecha caen más abajo, y sin esto quien la acaba de registrar no la vería.
	if ( '' === $status || 'por_enviar' === $status || 'entregado' === $status ) {
		$have = array_map( fn( $o ) => $o->get_id(), $out );
		foreach ( (array) get_option( 'dox_pos_recent_backdated', array() ) as $rid => $at ) {
			if ( (int) $at < time() - 7 * DAY_IN_SECONDS || in_array( (int) $rid, $have, true ) ) {
				continue;
			}
			$o = wc_get_order( (int) $rid );
			if ( $o instanceof WC_Order && DOX_POS_VIA === $o->get_created_via() && in_array( 'wc-' . $o->get_status(), $args['status'], true ) ) {
				$out[] = $o;
			}
		}
	}
	// Una venta de otro día se ordena por cuándo se registró de verdad (arriba, recién hecha); en la lista sigue con la fecha de la venta.
	$sort = function ( $o ) {
		$m = $o->get_meta( '_dox_pos_backdated' );
		return is_array( $m ) && ! empty( $m['entered'] ) ? (int) $m['entered'] : ( $o->get_date_created() ? $o->get_date_created()->getTimestamp() : 0 );
	};
	usort( $out, fn( $a, $b ) => $sort( $b ) <=> $sort( $a ) );
	return dox_pos_format_orders( $out );
}

/**
 * Los pedidos que coinciden con lo buscado, los más nuevos primero. Usa la búsqueda de WooCommerce (la
 * misma del panel: nombre, teléfono, dirección, productos y número), con o sin HPOS. Un teléfono se
 * encuentra aunque se haya guardado con espacios, guiones o el +57 y se busque de otra forma, y un
 * correo completo, por su correo.
 *
 * @param string $q Lo que se busca.
 * @return int[]
 */
function dox_pos_search_order_ids( $q ) {
	$terms  = array( $q );
	$digits = preg_replace( '/\D+/', '', $q );
	if ( strlen( $digits ) >= 6 && $digits !== $q ) {
		$terms[] = $digits;
	}
	$ids   = ctype_digit( $q ) ? array( (int) $q ) : array(); // El número del pedido.
	$store = WC_Data_Store::load( 'order' );
	foreach ( $terms as $t ) {
		$ids = array_merge( $ids, array_map( 'intval', (array) $store->search_orders( $t ) ) );
	}
	$ids = array_merge( $ids, dox_pos_search_order_ids_by_name( $q ) );
	// Un teléfono guardado como "305 111 2233" o "+57 305-111-2233" no lo encuentra "3051112233": se buscan
	// sus 4 últimos dígitos y se queda solo con los pedidos cuyo teléfono, sin signos, lleva todo lo escrito
	// (o al revés: lo escrito con el +57 delante y el teléfono guardado sin él).
	if ( strlen( $digits ) >= 7 && strlen( $digits ) >= strlen( preg_replace( '/[\s\-+().]/', '', $q ) ) ) {
		foreach ( array_slice( array_map( 'intval', (array) $store->search_orders( substr( $digits, -4 ) ) ), 0, 400 ) as $id ) {
			$o    = wc_get_order( $id );
			$have = $o ? preg_replace( '/\D+/', '', (string) $o->get_billing_phone() ) : '';
			if ( strlen( $have ) >= 7 && ( false !== strpos( $have, $digits ) || substr( $digits, -strlen( $have ) ) === $have ) ) {
				$ids[] = $id;
			}
		}
	}
	if ( is_email( $q ) ) {
		$ids = array_merge( $ids, array_map( 'intval', wc_get_orders( array( 'billing_email' => $q, 'limit' => 400, 'return' => 'ids', 'type' => 'shop_order' ) ) ) );
	}
	// Buscar también por documento de identidad / ID fiscal si está encendido (exacto y sin puntos ni guiones).
	$q_trim = trim( $q );
	if ( strlen( $q_trim ) >= 4 && dox_pos_tax_id_settings()['enabled'] ) {
		$tid_terms = array( $q_trim );
		if ( strlen( $digits ) >= 6 && $digits !== $q_trim ) {
			$tid_terms[] = $digits;
		}
		$tid_key = dox_pos_tax_id_meta_key();
		foreach ( $tid_terms as $tt ) {
			$tid_ids = wc_get_orders(
				array(
					'meta_key'   => $tid_key,
					'meta_value' => $tt,
					'limit'      => 100,
					'return'     => 'ids',
					'type'       => 'shop_order',
				)
			);
			$ids = array_merge( $ids, array_map( 'intval', (array) $tid_ids ) );
		}
	}
	$ids = array_values( array_unique( array_filter( $ids ) ) );
	rsort( $ids );
	return array_slice( $ids, 0, 400 ); // Tope: con más, que afine la búsqueda.
}

/**
 * Los pedidos cuyo nombre lleva lo escrito, también el nombre y el apellido juntos. WooCommerce los busca en _billing_address_index, que las
 * ventas de la caja anteriores a la 0.75.0 tienen en blanco: aquí se miran los dos campos.
 *
 * @param string $q Lo que se busca.
 * @return int[]
 */
function dox_pos_search_order_ids_by_name( $q ) {
	global $wpdb;
	$q = trim( (string) preg_replace( '/\s+/u', ' ', $q ) );
	if ( ! preg_match( '/\p{L}/u', $q ) ) {
		return array(); // Un número o un teléfono.
	}
	$like = '%' . $wpdb->esc_like( $q ) . '%';
	if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
		$sql = $wpdb->prepare(
			"SELECT a.order_id FROM {$wpdb->prefix}wc_order_addresses a
			INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = a.order_id AND o.type = 'shop_order'
			WHERE a.address_type = 'billing' AND CONCAT( TRIM( COALESCE( a.first_name, '' ) ), ' ', TRIM( COALESCE( a.last_name, '' ) ) ) LIKE %s
			ORDER BY a.order_id DESC LIMIT 400",
			$like
		);
	} else {
		$sql = $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_billing_first_name'
			INNER JOIN {$wpdb->postmeta} l ON l.post_id = p.ID AND l.meta_key = '_billing_last_name'
			WHERE p.post_type = 'shop_order' AND CONCAT( TRIM( f.meta_value ), ' ', TRIM( l.meta_value ) ) LIKE %s
			ORDER BY p.ID DESC LIMIT 400",
			$like
		);
	}
	return array_map( 'intval', $wpdb->get_col( $sql ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
}

/**
 * El nombre de una línea con lo que eligió la clienta. La caja ya guarda "Producto · talla · color", pero
 * WooCommerce, en los pedidos de la web, a veces deja solo el nombre del producto y los valores en metas aparte
 * (sin esto, quien empaca no sabe qué talla sacar: unas baletas sin talla, Rosella 24/10/2026) y a veces ya los
 * pone, como "Producto - talla, color": entonces no se repiten.
 */
function dox_pos_order_line_name( $item ) {
	$name = $item->get_name();
	if ( ! $item->get_variation_id() ) {
		return $name;
	}
	// Las claves de los atributos: las de la variación, o si ya no existe, las metas de atributos globales.
	$v    = $item->get_product();
	$keys = $v ? array_keys( $v->get_attributes() ) : array();
	if ( ! $v ) {
		foreach ( $item->get_meta_data() as $m ) {
			if ( 0 === strpos( $m->key, 'pa_' ) ) {
				$keys[] = $m->key;
			}
		}
	}
	// Solo lo que va detrás del nombre del producto: una talla "4" no está en "Conjunto 2 - 4".
	$base  = $v ? (string) $v->get_title() : '';
	$added = '' !== $base && 0 === strpos( $name, $base ) ? substr( $name, strlen( $base ) ) : $name;
	foreach ( $keys as $key ) {
		$val = (string) $item->get_meta( $key );
		if ( '' === $val ) {
			continue;
		}
		if ( taxonomy_exists( $key ) ) {
			$term = get_term_by( 'slug', $val, $key );
			$val  = $term ? $term->name : $val;
		}
		// Entre separadores, no como texto suelto: una talla "S" no está en "Sirenita".
		if ( ! preg_match( '/(?: · | - |, )' . preg_quote( $val, '/' ) . '(?= · | - |, |$)/iu', $added ) ) {
			$name .= ' · ' . $val;
		}
	}
	return $name;
}

if ( ! function_exists( 'dox_pos_order_units' ) ) {
	/**
	 * Las unidades que se llevó la clienta: las de cada línea menos las que devolvió (por dinero o al saldo).
	 * Vive en un archivo siempre cargado porque lo usan también format_order() y credit.php.
	 *
	 * @param WC_Order $order El pedido.
	 * @return int
	 */
	function dox_pos_order_units( $order ) {
		$u = 0;
		foreach ( $order->get_items() as $id => $item ) {
			$u += max( 0, (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $id ) ) );
		}
		return $u;
	}
}

/**
 * Cómo se ve en la caja un estado de WooCommerce: el código que usa la pantalla y su nombre.
 *
 * @param string $status Estado, sin "wc-".
 * @param bool   $caja   Si el pedido es de la caja (en espera es un apartado) o de la web (un pago por confirmar).
 * @return string[] [ código, nombre ]
 */
function dox_pos_order_status_look( $status, $caja ) {
	$map = array(
		'processing' => array( 'por_enviar', __( 'To ship', 'dox-pos' ) ),
		'enviado'    => array( 'enviado', __( 'Shipped', 'dox-pos' ) ),
		'completed'  => array( 'entregado', __( 'Delivered', 'dox-pos' ) ),
		'cancelled'  => array( 'anulado', __( 'Cancelled', 'dox-pos' ) ),
		'refunded'   => array( 'reembolsado', __( 'Refunded', 'dox-pos' ) ),
	);
	if ( $caja ) {
		$map['on-hold'] = array( 'apartado', __( 'Layaway', 'dox-pos' ) );
		$map['pending'] = array( 'apartado', __( 'Layaway', 'dox-pos' ) );
		$map['failed']  = array( 'apartado', __( 'Layaway', 'dox-pos' ) ); // El link de pago no pasó: sigue apartado.
	} else {
		$map['pending'] = array( 'sin_pagar', __( 'Unpaid', 'dox-pos' ) );
		$map['on-hold'] = array( 'por_confirmar', __( 'Payment to confirm', 'dox-pos' ) );
		$map['failed']  = array( 'fallido', __( 'Payment failed', 'dox-pos' ) );
	}
	return $map[ $status ] ?? array( $status, wc_get_order_status_name( $status ) );
}

/**
 * Cuánto entró por cada forma de pago en un pedido con el pago repartido. Vacío si se pagó con una sola.
 *
 * @param WC_Order $order El pedido.
 * @return array<int,array{title:string,amount:float}>
 */
function dox_pos_order_split_parts( $order ) {
	$parts = 'dox_pos_split' === $order->get_payment_method() ? $order->get_meta( '_dox_pos_payments' ) : array();
	$out   = array();
	foreach ( is_array( $parts ) ? $parts : array() as $p ) {
		if ( is_array( $p ) && (float) ( $p['amount'] ?? 0 ) > 0 ) {
			$out[] = array( 'title' => (string) ( $p['title'] ?? '' ), 'amount' => (float) $p['amount'] );
		}
	}
	return count( $out ) > 1 ? $out : array();
}

/**
 * Un pedido tal como lo entiende la caja. Los estados se leen según el origen: en la
 * caja, "en espera" es un apartado; en la web, "pendiente" es que dejó el pago a medias
 * (sin inventario descontado), "en espera" que el pago va en camino (PSE) y "fallido"
 * que la pasarela lo rechazó.
 */
function dox_pos_format_order( $order ) {
	$status = $order->get_status();
	$origin = dox_pos_order_origin( $order );
	$caja   = 'caja' === $origin;
	$st     = dox_pos_order_status_look( $status, $caja );
	$items = array();
	foreach ( $order->get_items() as $item ) {
		$real    = (string) $item->get_meta( DOX_POS_REAL_SIZE_ITEM ); // La pieza que hay que sacar, si se vendió otra talla de su grupo.
		/* translators: %s: the size on the label of the piece, e.g. "18-24 months" */
		$items[] = dox_pos_order_line_name( $item ) . ( '' !== $real ? ' (' . sprintf( __( 'actual size %s', 'dox-pos' ), $real ) . ')' : '' ) . ( $item->get_quantity() > 1 ? ' ×' . $item->get_quantity() : '' );
	}
	$deposit = dox_pos_order_deposit( $order );
	$de_apartado = (int) $order->get_meta( '_dox_pos_layaway_of' ) > 0; // "Abono al apartado #72" ya dice que es un abono.
	foreach ( dox_pos_order_deposit_lines( $order ) as $d ) {
		/* translators: %s: what the deposit is for */
		$items[] = $de_apartado ? $d['name'] : sprintf( __( 'Deposit: %s', 'dox-pos' ), $d['name'] );
	}
	// Un abono al saldo (sin nada que entregar) no se "entrega": dice que es un abono. El estado sigue siendo el
	// mismo para todo lo demás (botones, informes).
	$credit_returned = function_exists( 'dox_pos_order_credit_returned_total' ) ? dox_pos_order_credit_returned_total( $order ) : 0.0;
	$refunded        = (float) $order->get_total_refunded();
	$all_returned    = (bool) $order->get_items() && 0 === dox_pos_order_units( $order );
	if ( $deposit > 0 && ! $order->get_items() && 'completed' === $status ) {
		$st[1] = __( 'Deposit', 'dox-pos' );
	} elseif ( 'completed' === $status && $all_returned ) {
		if ( $credit_returned > 0 && $refunded <= 0 ) {
			$st[1] = __( 'Returned to credit', 'dox-pos' );
		} elseif ( $refunded > 0 || $credit_returned > 0 ) {
			$st[1] = _x( 'Returned', 'order status', 'dox-pos' );
		}
	}
	$until = (int) $order->get_meta( '_dox_pos_hold_until' );
	$hold  = $caja && in_array( $status, array( 'on-hold', 'pending', 'failed' ), true );
	$open  = ! in_array( $status, array( 'completed', 'cancelled', 'refunded' ), true );
	// La dirección de envío si la hay: en la web puede ser distinta de la de facturación.
	$ship  = $order->has_shipping_address();
	$city  = $ship ? $order->get_shipping_city() : $order->get_billing_city();
	$state = $ship ? $order->get_shipping_state() : $order->get_billing_state();
	$phone = $order->get_billing_phone() ? $order->get_billing_phone() : $order->get_shipping_phone();
	$wa    = '';
	if ( $hold ) {
		$wa = dox_pos_whatsapp_url( $phone, dox_pos_hold_message( $order ) );
	} elseif ( 'enviado' === $status && $phone ) {
		$wa = dox_pos_whatsapp_url( $phone, dox_pos_ship_message( $order ) ); // Con la guía y el enlace de rastreo.
	} elseif ( ! $caja && $open && $phone ) {
		$wa = dox_pos_whatsapp_url( $phone, dox_pos_web_message( $order ) );
	}
	return array(
		'id'           => $order->get_id(),
		'number'       => $order->get_order_number(),
		'date'         => $order->get_date_created() ? $order->get_date_created()->date_i18n( 'd/m H:i' ) : '',
		'customer'     => trim( $order->get_formatted_billing_full_name() ),
		'phone'        => $phone,
		'tax_id'       => dox_pos_order_tax_id( $order ),
		'city'         => trim( $city . ( $state ? ', ' . dox_pos_state_name( $state ) : '' ), ', ' ),
		'address'      => $ship ? $order->get_shipping_address_1() : $order->get_billing_address_1(),
		'items'        => implode( ' + ', $items ),
		'origin'       => $origin,
		'origin_label' => dox_pos_origin_label( $origin ),
		'source'       => 'web' === $origin ? dox_pos_order_source( $order ) : '',
		'channel'      => $caja ? $order->get_meta( '_dox_pos_channel' ) : dox_pos_origin_label( $origin ),
		'payment'      => $order->get_payment_method_title(),
		'payments'     => dox_pos_order_split_parts( $order ), // Cuánto entró por cada una, si el pago fue repartido.
		// Al teléfono, un contraentrega sin entregar no está pagado. La caja web mira paid junto con cod y sigue igual.
		'paid'         => $order->is_paid() && ! ( 'cod' === $order->get_payment_method() && in_array( $st[0], array( 'por_enviar', 'enviado' ), true ) && dox_pos_app_phone() ),
		'cod'          => 'cod' === $order->get_payment_method(), // Contraentrega: "procesando" no es pagado.
		'loss'         => dox_pos_can_see_losses() ? dox_pos_order_loss( $order ) : null, // La pérdida anotada, para marcarla en la lista (solo quien administra).
		'total'           => (float) $order->get_total(),
		'credit_used'     => dox_pos_order_credit_used( $order ), // Lo que pagó con saldo a favor (no está en el total).
		'credit_returned' => $credit_returned,                   // Lo acreditado a saldo por devoluciones de este pedido.
		'all_returned'    => $all_returned,                      // Si tenía productos y ya se devolvieron todas las unidades.
		'deposit'         => $deposit,                           // Lo que abonó a su saldo.
		'refunded'        => $refunded, // Lo devuelto en dinero.
		'net'             => round( (float) $order->get_total() - $refunded, dox_pos_decimals( $order->get_currency() ) ), // Lo que quedó de la venta.
		'status'       => $st[0],
		'label'        => $st[1],
		'can_restore'  => dox_pos_can_restore( $order ),                         // Cancelado, y esta persona lo puede restaurar.
		'hours_left'   => $hold && $until ? max( 0, (int) ceil( ( $until - time() ) / HOUR_IN_SECONDS ) ) : 0,
		'layaway'      => dox_pos_layaway_brief( $order ),                       // Vale, abonado, falta y vence (null si no es apartado).
		'layaway_of'   => (int) $order->get_meta( '_dox_pos_layaway_of' ),       // Un pedido de abono: de qué apartado.
		'tracking'     => $order->get_meta( '_dox_pos_tracking' ),
		'carrier'      => (string) $order->get_meta( '_dox_pos_carrier' ),
		'guide'        => (string) $order->get_meta( '_dox_pos_guide' ),
		'tracking_url' => (string) $order->get_meta( '_dox_pos_tracking_url' ),
		'email'        => (string) $order->get_billing_email(),
		'note'         => $order->get_customer_note(),
		'seller'       => $order->get_meta( '_dox_pos_seller_name' ),
		'counter'      => (bool) $order->get_meta( '_dox_pos_counter' ),                                // Vendido en el Mostrador.
		'late'         => dox_pos_order_late( $order ),                                                  // Registrada tarde: cuándo entró de verdad y por qué (null si no).
		'tendered'     => '' !== (string) $order->get_meta( '_dox_pos_tendered' ) ? (float) $order->get_meta( '_dox_pos_tendered' ) : null, // En efectivo: con cuánto pagó.
		'change'       => '' !== (string) $order->get_meta( '_dox_pos_change' ) ? (float) $order->get_meta( '_dox_pos_change' ) : null,     // Y el cambio.
		'pay_url'      => $hold ? $order->get_checkout_payment_url() : '',
		'whatsapp'     => $wa,
		'currency'     => $order->get_currency() !== dox_pos_currency() ? $order->get_currency() : '', // Vacío: la de la caja; si no, la de este pedido (el Pro: un pedido en USD con la caja en COP, o al revés).
	);
}

/**
 * Una lista de pedidos para la respuesta. Con la conexión de los teléfonos encendida llevan además lo que
 * pinta la app (includes/app-api.php).
 *
 * @param WC_Order[] $orders Pedidos.
 * @return array
 */
function dox_pos_format_orders( $orders ) {
	return dox_pos_app_enabled() ? dox_pos_app_order_rows( $orders ) : array_map( 'dox_pos_format_order', $orders );
}

/**
 * Si el pedido es una venta de otro día: cuándo se registró de verdad y el motivo.
 *
 * @param WC_Order $order El pedido.
 * @return array{entered:string,reason:string}|null
 */
function dox_pos_order_late( $order ) {
	$m = $order->get_meta( '_dox_pos_backdated' );
	if ( ! is_array( $m ) || empty( $m['entered'] ) ) {
		return null;
	}
	return array(
		'entered' => wp_date( 'd/m H:i', (int) $m['entered'] ),
		'reason'  => (string) ( $m['reason'] ?? '' ),
	);
}

/**
 * La respuesta al crear: el pedido y, si es apartado, el mensaje para WhatsApp.
 */
function dox_pos_order_response( $order, $hold ) {
	// Al teléfono, la misma forma que GET orders (saldo, acciones, foto); la caja web recibe lo de siempre.
	$out = array( 'order' => dox_pos_app_phone() ? dox_pos_app_order_rows( array( $order ) )[0] : dox_pos_format_order( $order ) );
	// Si abonó o pagó con saldo: cuánto le queda y el mensaje para avisarle.
	$key = (string) $order->get_meta( '_dox_pos_credit_key' );
	if ( '' !== $key ) {
		$ccur          = dox_pos_credit_currency( $order->get_id() );
		$out['credit'] = array(
			'used'     => dox_pos_order_credit_used( $order ),
			'deposit'  => dox_pos_order_deposit( $order ),
			'balance'  => dox_pos_credit_balance( $key, $ccur ),
			'name'     => trim( $order->get_formatted_billing_full_name() ),
			'whatsapp' => dox_pos_credit_message_url( $key, $ccur ),
		);
	}
	if ( $hold ) {
		$out['message']  = dox_pos_hold_message( $order );
		$out['whatsapp'] = dox_pos_whatsapp_url( $order->get_billing_phone(), $out['message'] );
	}
	return $out;
}

/**
 * El mensaje del apartado, listo para pegar en WhatsApp. Sale de la plantilla del
 * ajuste, con sus comodines, y al final lo de "cómo pagar por fuera del link".
 */
function dox_pos_hold_message( $order ) {
	return dox_pos_in_order_language( $order, 'dox_pos_write_hold_message' );
}

function dox_pos_write_hold_message( $order ) {
	$items = array();
	foreach ( $order->get_items() as $item ) {
		$items[] = $item->get_name() . ( $item->get_quantity() > 1 ? ' ×' . $item->get_quantity() : '' );
	}
	$info = dox_pos_layaway_info( $order, false );
	// Un dato que no aplica (sin plazo, sin abonos) se queda vacío y se quita la frase que lo lleva (no
	// la línea entera: una plantilla de una sola línea perdería el saludo). Así la misma plantilla sirve
	// para un apartado con fecha o sin ella, con abono o sin él. El enlace de pago nunca se quita.
	$vacio = "\x00";
	$link  = $order->get_checkout_payment_url();
	$text  = strtr(
		dox_pos_hold_message_template(),
		array(
			'{name}'      => $order->get_billing_first_name(),
			'{items}'     => implode( ' + ', $items ),
			'{total}'     => dox_pos_money( $info ? $info['value'] : $order->get_total(), $order->get_currency() ),
			'{hours}'     => $info && $info['until'] && ! $info['expired'] ? (string) $info['hours_left'] : $vacio, // Vencido: no se le dice una fecha que ya pasó.
			'{due}'       => $info && $info['due'] && ! $info['expired'] ? $info['due'] : $vacio,
			'{deposit}'   => $info && $info['deposited'] > 0 ? dox_pos_money( $info['deposited'], $order->get_currency() ) : $vacio,
			'{remaining}' => $info && $info['deposited'] > 0 ? dox_pos_money( $info['remaining'], $order->get_currency() ) : $vacio,
			'{link}'      => $link,
			'{store}'     => dox_pos_brand_name(),
		)
	);
	$lines = array();
	foreach ( explode( "\n", $text ) as $line ) {
		if ( false === strpos( $line, $vacio ) ) {
			$lines[] = $line;
			continue;
		}
		$keep = array();
		foreach ( preg_split( '/(?<=[.!?])\s+/u', $line ) as $sentence ) {
			if ( false === strpos( $sentence, $vacio ) ) {
				$keep[] = $sentence;
			} elseif ( false !== strpos( $sentence, $link ) ) {
				$keep[] = str_replace( $vacio, '', $sentence );
			}
		}
		if ( '' !== trim( implode( ' ', $keep ) ) ) {
			$lines[] = implode( ' ', $keep );
		}
	}
	$text = implode( "\n", $lines );
	// Sin nombre, "Hola , te aparté" queda "Hola, te aparté".
	$text = preg_replace( '/[ \t]+([,.!?])/', '$1', $text );
	$text = preg_replace( '/[ \t]{2,}/', ' ', $text );
	$note = dox_pos_payment_note();
	if ( $note ) {
		$text .= "\n" . $note;
	}
	return trim( $text );
}

/**
 * El enlace para escribirle a la clienta con el mensaje ya puesto: wa.me donde se usa WhatsApp, y
 * sms: (la app de Mensajes del teléfono) donde no, según Ajustes > Ventas. Un número local (sin
 * indicativo) lleva delante el del país de la tienda: en Colombia, 3001234567 pasa a 573001234567.
 */
function dox_pos_message_url( $phone, $text ) {
	$digits = function_exists( 'dox_pos_phone_international' ) ? dox_pos_phone_international( $phone ) : preg_replace( '/\D/', '', (string) $phone );
	if ( 'sms' === dox_pos_messaging() ) {
		return 'sms:+' . $digits . '?&body=' . rawurlencode( $text ); // "?&body=" lo entienden iPhone y Android; "?body=" solo Android.
	}
	return 'https://wa.me/' . $digits . '?text=' . rawurlencode( $text );
}

/**
 * El nombre de antes de dox_pos_message_url(): lo usa el Pro.
 */
function dox_pos_whatsapp_url( $phone, $text ) {
	return dox_pos_message_url( $phone, $text );
}

/**
 * Mensaje corto para escribirle por WhatsApp a quien compró por la web.
 */
function dox_pos_web_message( $order ) {
	/* translators: 1: customer name, 2: shop, 3: order number */
	$text = sprintf( __( 'Hi %1$s, I am writing from %2$s about your order #%3$s.', 'dox-pos' ), $order->get_billing_first_name(), dox_pos_brand_name(), $order->get_order_number() );
	return trim( preg_replace( '/[ \t]+([,.!?])/', '$1', $text ) );
}

/**
 * De dónde llegó el cliente de la web, según la atribución que guarda WooCommerce
 * (Instagram, Google, Facebook...). Vacío si entró directo o no se sabe.
 */
function dox_pos_order_source( $order ) {
	$type = (string) $order->get_meta( '_wc_order_attribution_source_type' );
	$src  = strtolower( trim( (string) $order->get_meta( '_wc_order_attribution_utm_source' ) ) );
	if ( 'typein' === $type || '' === $src || '(direct)' === $src ) {
		return '';
	}
	$known = array( 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'google' => 'Google', 'tiktok' => 'TikTok', 'whatsapp' => 'WhatsApp', 'pinterest' => 'Pinterest', 'youtube' => 'YouTube' );
	foreach ( $known as $needle => $name ) {
		if ( false !== strpos( $src, $needle ) ) {
			return $name;
		}
	}
	if ( in_array( $src, array( 'ig', 'fb' ), true ) ) {
		return 'ig' === $src ? 'Instagram' : 'Facebook';
	}
	return ucfirst( preg_replace( '/^(www|l|m|lm)\./', '', $src ) );
}

/**
 * El nombre del departamento a partir de su código.
 */
function dox_pos_state_name( $code ) {
	$states = WC()->countries->get_states( dox_pos_country() );
	return $states[ $code ] ?? $code;
}

/* =====================================================================
 * El aviso del envío: el mensaje de WhatsApp y el correo a la clienta
 * ===================================================================== */

/**
 * El mensaje de WhatsApp del envío, con la transportadora, la guía y el enlace de rastreo.
 * Una línea cuyo dato quedó vacío ("Guía:") se quita sola.
 */
function dox_pos_ship_message( $order ) {
	return dox_pos_in_order_language( $order, 'dox_pos_write_ship_message' );
}

function dox_pos_write_ship_message( $order ) {
	$items = array();
	foreach ( $order->get_items() as $item ) {
		$items[] = $item->get_name() . ( $item->get_quantity() > 1 ? ' ×' . $item->get_quantity() : '' );
	}
	$carrier = trim( (string) $order->get_meta( '_dox_pos_carrier' ) );
	$text    = strtr(
		dox_pos_ship_message_template(),
		array(
			'{name}'     => $order->get_billing_first_name(),
			'{order}'    => $order->get_order_number(),
			'{carrier}'  => $carrier ? $carrier : __( 'the carrier', 'dox-pos' ),
			'{tracking}' => trim( (string) $order->get_meta( '_dox_pos_guide' ) ),
			'{link}'     => (string) $order->get_meta( '_dox_pos_tracking_url' ),
			'{items}'    => implode( ' + ', $items ),
			'{store}'    => dox_pos_brand_name(),
		)
	);
	$text = preg_replace( '/^[^\n]*:[ \t]*$/m', '', $text );
	$text = preg_replace( '/[ \t]+([,.!?])/', '$1', $text );
	$text = preg_replace( '/[ \t]{2,}/', ' ', $text );
	$text = preg_replace( "/\n{2,}/", "\n", $text );
	return trim( $text );
}

/**
 * Al marcar enviado: el correo a la clienta si el pedido tiene correo (y el ajuste está
 * encendido), y el enlace de WhatsApp listo si tiene teléfono. Un pedido de demostración no
 * manda correos. Devuelve lo que pasó, para que la caja lo diga.
 *
 * @return array email, sent, whatsapp, demo.
 */
function dox_pos_ship_notify( $order ) {
	$order = wc_get_order( $order->get_id() ); // Con los datos recién guardados.
	$out   = array( 'email' => '', 'sent' => false, 'whatsapp' => '', 'demo' => (bool) $order->get_meta( '_dox_pos_demo' ) );
	$email = sanitize_email( (string) $order->get_billing_email() );
	if ( $email && dox_pos_ship_email_on() && ! $out['demo'] ) {
		$out['email'] = $email;
		dox_pos_mail_locale_start( $order->get_id() ); // El correo entero en el idioma de la clienta, no en el del teléfono.
		try {
			$out['sent'] = dox_pos_ship_email( $order );
		} finally {
			dox_pos_mail_locale_end();
		}
		/* translators: %s: email address */
		$order->add_order_note( $out['sent'] ? sprintf( __( 'Shipping notice emailed to %s.', 'dox-pos' ), $email ) : sprintf( __( 'The shipping notice could not be emailed to %s.', 'dox-pos' ), $email ) );
	}
	$phone = $order->get_billing_phone() ? $order->get_billing_phone() : $order->get_shipping_phone();
	if ( $phone ) {
		$out['whatsapp'] = dox_pos_whatsapp_url( $phone, dox_pos_ship_message( $order ) );
	}
	return $out;
}

/**
 * El correo a la clienta cuando su pedido sale: transportadora, guía, enlace de rastreo, lo que
 * va en el paquete y a dónde. Con la plantilla de correos de WooCommerce (logo, colores y pie de
 * la tienda) y desde el remitente de la tienda, así que se ve como los demás correos que recibe.
 *
 * @return bool Si salió.
 */
function dox_pos_ship_email( $order ) {
	$to = sanitize_email( (string) $order->get_billing_email() );
	if ( ! $to || ! function_exists( 'WC' ) || ! WC()->mailer() ) {
		return false;
	}
	$brand   = dox_pos_brand_name();
	$number  = $order->get_order_number();
	$carrier = trim( (string) $order->get_meta( '_dox_pos_carrier' ) );
	$guide   = trim( (string) $order->get_meta( '_dox_pos_guide' ) );
	$url     = (string) $order->get_meta( '_dox_pos_tracking_url' );
	$color   = sanitize_hex_color( (string) get_option( 'woocommerce_email_base_color', '#7f54b3' ) );
	$color   = $color ? $color : '#7f54b3';
	$items   = array();
	foreach ( $order->get_items() as $it ) {
		$items[] = esc_html( $it->get_name() . ( $it->get_quantity() > 1 ? ' ×' . $it->get_quantity() : '' ) );
	}
	$addr = $order->get_formatted_shipping_address();
	if ( ! $addr ) {
		$addr = $order->get_formatted_billing_address();
	}
	$name = trim( (string) $order->get_billing_first_name() );
	/* translators: %s: name */
	$html = '<p>' . ( $name ? sprintf( esc_html__( 'Hi %s,', 'dox-pos' ), esc_html( $name ) ) : esc_html__( 'Hi,', 'dox-pos' ) ) . '</p>';
	/* translators: 1: order number, 2: carrier */
	$html .= '<p>' . ( $carrier ? sprintf( esc_html__( 'Your order #%1$s has shipped with %2$s.', 'dox-pos' ), esc_html( $number ), esc_html( $carrier ) ) : sprintf( /* translators: %s: order number */ esc_html__( 'Your order #%s has shipped.', 'dox-pos' ), esc_html( $number ) ) );
	if ( $guide ) {
		/* translators: %s: tracking number */
		$html .= ' ' . sprintf( esc_html__( 'Tracking number: %s.', 'dox-pos' ), '<strong>' . esc_html( $guide ) . '</strong>' );
	}
	$html .= '</p>';
	if ( $url ) {
		$html .= '<p><a href="' . esc_url( $url ) . '" style="display:inline-block;padding:12px 22px;background:' . esc_attr( $color ) . ';color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600">' . esc_html__( 'Track the shipment', 'dox-pos' ) . '</a></p>';
		if ( $guide && false === strpos( $url, rawurlencode( $guide ) ) ) {
			$html .= '<p>' . esc_html__( 'On that page, enter the tracking number to see where it is.', 'dox-pos' ) . '</p>';
		}
	}
	if ( $items ) {
		$html .= '<p><strong>' . esc_html__( 'What is in the parcel', 'dox-pos' ) . '</strong><br>' . implode( '<br>', $items ) . '</p>';
	}
	if ( $addr ) {
		$html .= '<p><strong>' . esc_html__( 'Shipping to', 'dox-pos' ) . '</strong><br>' . wp_kses( $addr, array( 'br' => array() ) ) . '</p>';
	}
	$html .= '<p>' . esc_html__( 'If you have any questions, just reply to this email.', 'dox-pos' ) . '</p>';
	$html .= '<p>' . esc_html__( 'Thanks for your order,', 'dox-pos' ) . '<br>' . esc_html( $brand ) . '</p>';
	/* translators: %s: order number */
	$heading = sprintf( __( 'Your order #%s is on its way', 'dox-pos' ), $number );
	/* translators: 1: shop, 2: order number */
	$subject = sprintf( __( '%1$s: your order #%2$s is on its way', 'dox-pos' ), $brand, $number );
	$mailer  = WC()->mailer();
	return (bool) $mailer->send( $to, $subject, $mailer->wrap_message( $heading, $html ) );
}

/* =====================================================================
 * El detalle de un pedido, para abrirlo desde la lista
 * ===================================================================== */

/**
 * Un pedido con todo lo que la caja enseña al abrirlo: cada producto con su foto, código, talla
 * y color, enlace a la tienda y existencias; los totales; el cliente y su dirección; el pago y
 * el envío; y el historial (las últimas doce notas del pedido, que WooCommerce apunta con cada
 * cambio de estado y la caja con cada aviso).
 *
 * @param int $id Pedido.
 * @return array|WP_Error
 */
/**
 * Añade una nota privada al pedido marcada en meta (_dox_pos_private) para que nunca se filtre al rol Caja.
 *
 * @param WC_Order $order Pedido.
 * @param string   $note  Texto de la nota.
 * @param string   $kind  Tipo privado (ej. 'loss').
 * @return int ID del comentario.
 */
function dox_pos_add_private_order_note( $order, $note, $kind = 'loss' ) {
	$note_id = (int) $order->add_order_note( $note );
	if ( $note_id > 0 ) {
		add_comment_meta( $note_id, '_dox_pos_private', sanitize_key( (string) $kind ), true );
	}
	return $note_id;
}

/**
 * ¿Esta nota del pedido es privada de pérdidas (marcada con meta o nota histórica previa)?
 *
 * @param object $n    Nota devuelta por wc_get_order_notes().
 * @param string $text Texto plano de la nota.
 * @return bool
 */
function dox_pos_is_private_loss_note( $n, $text ) {
	if ( '' !== (string) get_comment_meta( (int) $n->id, '_dox_pos_private', true ) ) {
		return true;
	}
	$prefixes = array_filter(
		array(
			'Loss of ',
			'Loss removed from the register',
			'Pérdida de ',
			'Pérdida quitada desde la caja',
			'Pérdida eliminada desde la caja',
			strstr( __( 'Loss of %1$s noted from the register by %2$s. %3$s', 'dox-pos' ), '%', true ),
			strstr( __( 'Loss removed from the register by %s.', 'dox-pos' ), '%', true ),
		),
		fn( $p ) => is_string( $p ) && strlen( trim( $p ) ) >= 6
	);
	foreach ( $prefixes as $pref ) {
		if ( 0 === stripos( $text, $pref ) ) {
			return true;
		}
	}
	return false;
}

function dox_pos_order_detail( $id ) {
	$order = dox_pos_get_own_order( $id );
	if ( is_wp_error( $order ) ) {
		return $order;
	}
	$f     = dox_pos_format_orders( array( $order ) )[0];
	$see   = dox_pos_can_see_costs();
	$items = array();
	foreach ( $order->get_items() as $it ) {
		$pid    = (int) $it->get_product_id();
		$vid    = (int) $it->get_variation_id();
		$p      = $vid ? wc_get_product( $vid ) : ( $pid ? wc_get_product( $pid ) : null );
		$p      = $p ? $p : null;
		$parent = $p && $p->is_type( 'variation' ) ? wc_get_product( $p->get_parent_id() ) : $p;
		$parent = $parent ? $parent : null;
		$img    = $p ? (int) $p->get_image_id() : 0;
		if ( ! $img && $parent ) {
			$img = (int) $parent->get_image_id();
		}
		if ( ! $img && $it->get_meta( '_dox_pos_free' ) ) {
			$img = (int) $it->get_meta( '_dox_pos_image' ); // La foto de lo que se vendió sin producto.
		}
		$sku = $p ? (string) $p->get_sku( 'edit' ) : '';
		if ( '' === $sku && $parent ) {
			$sku = (string) $parent->get_sku( 'edit' );
		}
		$qty   = (int) $it->get_quantity();
		$stock = null;
		$pool  = $p ? dox_pos_pool_key( $p ) : ''; // La bolsa de su color, si comparte por color.
		if ( $p && $p->managing_stock() ) {
			$stock = 'parent' === $p->get_manage_stock() && $parent ? (int) $parent->get_stock_quantity() : (int) $p->get_stock_quantity();
			if ( '' !== $pool ) {
				$stock = dox_pos_pool_stock( (int) $p->get_parent_id(), $pool );
			}
		}
		$items[] = array(
			'line'         => (int) $it->get_id(),                 // La línea del pedido (para devolverla).
			'free'         => (bool) $it->get_meta( '_dox_pos_free' ), // Se vendió sin producto.
			'refundable'   => max( 0, $qty - abs( (int) $order->get_qty_refunded_for_item( $it->get_id() ) ) ),
			'unit_value'   => $qty > 0 ? round( dox_pos_unit_value( $order, $it ), dox_pos_decimals( $order->get_currency() ) ) : 0, // Lo que vale una unidad devuelta.
			'id'           => $vid ? $vid : $pid,
			'product_id'   => $pid,
			'variation_id' => $vid,
			'name'         => dox_pos_order_line_name( $it ),
			'sku'          => $sku,
			'qty'          => $qty,
			'price'        => $qty > 0 ? round( (float) $it->get_subtotal() / $qty, dox_pos_decimals( $order->get_currency() ) ) : 0,
			'total'        => (float) $it->get_total(),
			'image'        => $img ? (string) wp_get_attachment_image_url( $img, 'woocommerce_thumbnail' ) : '',
			'url'          => $parent && 'publish' === $parent->get_status() ? get_permalink( $parent->get_id() ) : '',
			'stock'        => dox_pos_product_hidden( $p ) ? null : $stock, // El pedido se sigue leyendo; las existencias de hoy, no.
			'exists'       => (bool) $p,
			'editable'     => (bool) $parent && in_array( $parent->get_type(), array( 'simple', 'variable' ), true ),
			'shared'       => (bool) $p && ( 'parent' === $p->get_manage_stock() || '' !== $pool ), // Comparte unidades con las otras tallas (del producto, o de su color).
			'pool_name'    => '' !== $pool ? dox_pos_pool_name( $p ) : '',
			'unit_cost'    => $see ? dox_pos_line_unit_cost( $it ) : null, // El costo congelado al venderse.
			'real_size'    => (string) $it->get_meta( DOX_POS_REAL_SIZE_ITEM ), // La talla de la pieza que hay que sacar, si se vendió otra de su grupo.
		);
	}
	$discount       = dox_pos_order_discount( $order );
	$boss           = dox_pos_actor_can( 'manage_woocommerce' );
	$titles         = function_exists( 'dox_pos_counter_payments' ) ? wp_list_pluck( dox_pos_counter_payments(), 'title' ) : array();
	$dec            = dox_pos_decimals( $order->get_currency() );
	$can_move_order = $boss
		&& in_array( $order->get_status(), array( 'processing', 'enviado', 'completed' ), true )
		&& ! ( 'cod' === $order->get_payment_method() && ! $order->has_status( 'completed' ) )
		&& ! $order->get_meta( '_dox_pos_return_reversed' );
	$rem_refund = 0.0;
	if ( $can_move_order ) {
		$rem_refund = max( 0.0, round( (float) $order->get_remaining_refund_amount(), $dec ) );
		if ( function_exists( 'dox_pos_order_layaway_deposits' ) && dox_pos_order_layaway_deposits( $order ) > 0 && function_exists( 'dox_pos_layaway_refundable_deposits' ) ) {
			$ord_cur = strtoupper( (string) $order->get_currency() );
			foreach ( dox_pos_layaway_refundable_deposits( $order ) as $ld ) {
				if ( '' === $ord_cur || '' === $ld['currency'] || $ld['currency'] === $ord_cur ) {
					$rem_refund = round( $rem_refund + $ld['amount'], $dec );
				}
			}
		}
	}
	$order_cur      = $can_move_order && function_exists( 'dox_pos_credit_currency' ) ? dox_pos_credit_currency( $order->get_id() ) : '';
	$bal_cache      = array();
	// Lo devuelto: en dinero (el Mostrador o saldo pasado a dinero) o al saldo a favor.
	$returns = array();
	foreach ( $order->get_refunds() as $r ) {
		$credit      = (string) $r->get_meta( '_dox_pos_credit' );
		$credit_val  = '' !== $credit ? (float) $credit : null;
		$method      = (string) $r->get_meta( '_dox_pos_refund_method' );
		$moved_to    = (int) $r->get_meta( '_dox_pos_credit_moved' );
		$from_credit = (int) $r->get_meta( '_dox_pos_from_credit' );
		$method_lbl  = '';
		if ( $from_credit > 0 ) {
			if ( 'none' === $method ) {
				$method_lbl = __( 'No money went out', 'dox-pos' );
			} elseif ( 'efectivo' === $method ) {
				$method_lbl = $titles['efectivo'] ?? __( 'Cash', 'dox-pos' );
			} elseif ( function_exists( 'dox_pos_refund_method_title' ) ) {
				$method_lbl = dox_pos_refund_method_title( $r, $order, $titles );
			}
		}
		$can_move = false;
		if ( $can_move_order && 'saldo' === $method && null !== $credit_val && $credit_val > 0 && $moved_to <= 0 && ! $r->get_meta( '_dox_pos_return_reversed' ) ) {
			$credit_dec = round( $credit_val, $dec );
			if ( $credit_dec <= $rem_refund + 0.00001 && function_exists( 'dox_pos_refund_credit_key' ) ) {
				$rkey = dox_pos_refund_credit_key( $order, $r );
				if ( is_string( $rkey ) && '' !== $rkey ) {
					if ( ! array_key_exists( $rkey, $bal_cache ) ) {
						$bal_cache[ $rkey ] = dox_pos_credit_balance( $rkey, $order_cur );
					}
					if ( $bal_cache[ $rkey ] + 0.00001 >= $credit_dec ) {
						$can_move = true;
					}
				}
			}
		}
		$returns[] = array(
			'id'           => (int) $r->get_id(),
			'date'         => $r->get_date_created() ? $r->get_date_created()->date_i18n( 'd/m H:i' ) : '',
			'amount'       => round( (float) $r->get_amount() + (float) $r->get_meta( '_dox_pos_deps_refunded' ), $dec ),
			'credit'       => $credit_val,
			'fee'          => '' !== (string) $r->get_meta( '_dox_pos_credit_fee' ) ? (float) $r->get_meta( '_dox_pos_credit_fee' ) : null,
			'units'        => array_sum( array_map( fn( $i ) => abs( (int) $i->get_quantity() ), $r->get_items() ) ),
			'reason'       => (string) $r->get_reason(),
			'method'       => $method,
			'method_label' => $method_lbl,
			'moved_to'     => $moved_to > 0 ? $moved_to : null,
			'from_credit'  => $from_credit > 0 ? $from_credit : null,
			'can_move'     => $can_move,
		);
	}
	$ship_method = '';
	foreach ( $order->get_shipping_methods() as $sm ) {
		$ship_method = (string) $sm->get_method_title();
	}
	// Las doce últimas notas, sin las de correo ni las notas privadas de pérdidas para el rol Caja.
	$notes      = array();
	$can_losses = dox_pos_can_see_losses();
	foreach ( wc_get_order_notes( array( 'order_id' => $order->get_id(), 'limit' => 40 ) ) as $n ) {
		if ( 'email_notification' === get_comment_meta( (int) $n->id, 'note_group', true ) ) {
			continue;
		}
		$ntext = trim( html_entity_decode( wp_strip_all_tags( (string) $n->content ), ENT_QUOTES, 'UTF-8' ) ); // WooCommerce escribe "4&rarr;3" en sus notas.
		if ( ! $can_losses && dox_pos_is_private_loss_note( $n, $ntext ) ) {
			continue;
		}
		$notes[] = array(
			'date'     => $n->date_created ? $n->date_created->date_i18n( 'd/m H:i' ) : '',
			'text'     => $ntext,
			'customer' => ! empty( $n->customer_note ),
		);
		if ( count( $notes ) >= 12 ) {
			break;
		}
	}
	$ship  = $order->has_shipping_address();
	$until = (int) $order->get_meta( '_dox_pos_hold_until' );
	/* translators: PHP date format: https://wordpress.org/documentation/article/customize-date-and-time-format/ */
	$fmt   = _x( 'F j, G:i', 'date and time format', 'dox-pos' );
	$out   = array_merge(
		$f,
		array(
			'items_list'      => $items,
			'subtotal'        => (float) $order->get_subtotal(),
			'discount'        => $discount,
			'deposits'        => dox_pos_order_deposit_lines( $order ),
			'returns'         => $returns,
			// ¿Se puede devolver al saldo? Quien administra, en una venta pagada con algo por devolver.
			'can_credit'      => $boss && in_array( $order->get_status(), array( 'processing', 'enviado', 'completed' ), true ) && ! ( 'cod' === $order->get_payment_method() && ! $order->has_status( 'completed' ) ) && array_sum( wp_list_pluck( $items, 'refundable' ) ) > 0,
			'shipping_total'  => (float) $order->get_shipping_total(),
			'shipping_method' => $ship_method,
			'address2'        => (string) ( $ship ? $order->get_shipping_address_2() : $order->get_billing_address_2() ),
			'created'         => $order->get_date_created() ? $order->get_date_created()->date_i18n( $fmt ) : '',
			'paid_at'         => $order->get_date_paid() ? $order->get_date_paid()->date_i18n( $fmt ) : '',
			'completed_at'    => $order->get_date_completed() ? $order->get_date_completed()->date_i18n( $fmt ) : '',
			'hold_until'      => $until ? wp_date( $fmt, $until ) : '',
			'layaway'         => dox_pos_layaway_info( $order ), // Con la lista de abonos.
			'notes'           => $notes,
			'restore'         => dox_pos_restore_info( $order ), // A qué estado vuelve y qué se mueve, o por qué no se puede (null si no toca).
			'edit_url'        => $boss ? $order->get_edit_order_url() : '',
			'demo'            => (bool) $order->get_meta( '_dox_pos_demo' ),
			// La clienta del saldo a favor y lo que le queda hoy (el detalle de un abono lo enseña arriba).
			'credit_key'      => (string) $order->get_meta( '_dox_pos_credit_key' ),
			'credit_balance'  => '' !== (string) $order->get_meta( '_dox_pos_credit_key' ) ? dox_pos_credit_balance( (string) $order->get_meta( '_dox_pos_credit_key' ), dox_pos_credit_currency( $order->get_id() ) ) : null,
		),
		$see ? dox_pos_order_profit_fields( $order ) : array(),
		// La pérdida anotada y su motivo, para quien administra (lleve costos o no).
		dox_pos_can_see_losses() ? array( 'loss' => dox_pos_order_loss( $order ), 'loss_note' => (string) $order->get_meta( '_dox_pos_loss_note' ) ) : array()
	);
	return dox_pos_app_enabled() ? dox_pos_app_restore_confirm( $out ) : $out;
}

/**
 * El costo, la ganancia y el margen de un pedido, como los enseña la caja (solo a quien administra).
 *
 * @param WC_Order $order El pedido.
 * @return array cost, profit, margin, cost_missing.
 */
function dox_pos_order_profit_fields( $order ) {
	$pr = dox_pos_order_profit( $order );
	return array(
		'cost'         => $pr['cost'],
		'profit'       => $pr['profit'],
		'margin'       => null === $pr['profit'] ? null : dox_pos_margin( $pr['profit'], $pr['revenue'] ),
		'cost_missing' => $pr['missing'], // Líneas sin costo: con alguna, la ganancia no se sabe.
	);
}

// Un pedido de demostración (los crea Dox POS Pro) nunca toca el inventario: ni al pagarse, ni al anularse.
// Va aquí, y no en el Pro, para que siga valiendo aunque el Pro se desactive con pedidos de ejemplo vivos.
add_filter( 'woocommerce_can_reduce_order_stock', 'dox_pos_demo_no_stock', 5, 2 );
add_filter( 'woocommerce_can_restore_order_stock', 'dox_pos_demo_no_stock', 5, 2 );
function dox_pos_demo_no_stock( $can, $order ) {
	return $order instanceof WC_Order && $order->get_meta( '_dox_pos_demo' ) ? false : $can;
}

/**
 * Cotiza el impuesto de una venta en Vender antes de guardarla (para tiendas con precios sin impuesto,
 * woocommerce_prices_include_tax = no), sin escribir en la base de datos y usando las mismas tasas,
 * ubicación fiscal, envío y prorrateo de descuento que WooCommerce aplica en $order->calculate_totals().
 *
 * @param array $data lines, free, discount, shipping{cost}, customer{state, city, postcode}.
 * @return array{subtotal:float,discount:float,shipping:float,tax:float,total:float,included:bool}
 */
function dox_pos_sale_quote( $data ) {
	$dec      = dox_pos_decimals();
	$on       = wc_tax_enabled();
	$included = wc_prices_include_tax();
	$sub      = 0.0;
	$rows     = array();
	$classes  = array();
	$cust     = is_array( $data['customer'] ?? null ) ? $data['customer'] : array();
	$based    = (string) get_option( 'woocommerce_tax_based_on', 'shipping' );
	$counter  = dox_pos_app_enabled() && dox_pos_sale_is_counter( $data ); // La caja web no cotiza el Mostrador por aquí.
	if ( 'base' === $based || $counter ) { // El Mostrador paga los impuestos de la tienda.
		$c   = WC()->countries;
		$loc = array(
			'country'  => $c->get_base_country(),
			'state'    => $c->get_base_state(),
			'postcode' => $c->get_base_postcode(),
			'city'     => $c->get_base_city(),
		);
	} else {
		$state = sanitize_text_field( (string) ( $cust['state'] ?? '' ) );
		$loc   = array(
			'country'  => dox_pos_country(),
			'state'    => $state,
			'postcode' => wc_format_postcode( sanitize_text_field( (string) ( $cust['postcode'] ?? '' ) ), dox_pos_country() ),
			'city'     => dox_pos_city_from_list( sanitize_text_field( (string) ( $cust['city'] ?? '' ) ), $state ),
		);
	}
	foreach ( (array) ( $data['lines'] ?? array() ) as $l ) {
		$p   = is_array( $l ) ? wc_get_product( (int) ( $l['id'] ?? 0 ) ) : null;
		$qty = is_array( $l ) ? (int) ( $l['qty'] ?? 0 ) : 0;
		if ( ! $p || $qty < 1 || dox_pos_product_hidden( $p ) ) {
			continue;
		}
		$line = dox_pos_product_price( $p ) * $qty;
		$sub += $line;
		if ( $on && ! $included && $p->is_taxable() ) {
			$cls       = (string) $p->get_tax_class();
			$classes[] = $cls;
			$rows[]    = array( $line, WC_Tax::find_rates( array_merge( $loc, array( 'tax_class' => $cls ) ) ) );
		}
	}
	foreach ( (array) ( $data['free'] ?? array() ) as $f ) {
		if ( ! is_array( $f ) ) {
			continue;
		}
		$fp  = dox_pos_parse_money( $f['price'] ?? '' );
		$qty = max( 1, min( 999, (int) ( $f['qty'] ?? 1 ) ) );
		if ( null === $fp || $fp <= 0 ) {
			continue;
		}
		$line = round( $fp, $dec ) * $qty;
		$sub += $line;
		if ( $on && ! $included ) {
			$classes[] = '';
			$rows[]    = array( $line, WC_Tax::find_rates( array_merge( $loc, array( 'tax_class' => '' ) ) ) );
		}
	}
	$discount = max( 0.0, min( (float) ( $data['discount'] ?? 0 ), $sub ) );
	$ship     = ! $counter && is_array( $data['shipping'] ?? null ) ? max( 0.0, (float) ( $data['shipping']['cost'] ?? 0 ) ) : 0.0; // El Mostrador no lleva envío.
	if ( ! $on || $included ) {
		return array(
			'subtotal' => round( $sub, $dec ),
			'discount' => round( $discount, $dec ),
			'shipping' => round( $ship, $dec ),
			'tax'      => 0.0,
			'total'    => round( max( 0.0, $sub - $discount + $ship ), $dec ),
			'included' => $included,
		);
	}
	$ship_data    = is_array( $data['shipping'] ?? null ) ? $data['shipping'] : array();
	$ship_inst    = (int) ( $ship_data['instance_id'] ?? 0 );
	$ship_taxable = true;
	if ( $ship_inst > 0 && class_exists( 'WC_Shipping_Zones' ) ) {
		$sm = WC_Shipping_Zones::get_shipping_method( $ship_inst );
		if ( $sm instanceof WC_Shipping_Method && 'none' === $sm->tax_status ) {
			$ship_taxable = false;
		}
	}
	$ship_rates = array();
	if ( $ship > 0 && $ship_taxable ) {
		$scls = (string) get_option( 'woocommerce_shipping_tax_class', '' );
		if ( 'inherit' === $scls ) {
			// Misma prioridad que WC_Abstract_Order::calculate_taxes(): si no hay productos gravados, el envío no hereda impuesto.
			$found = array_values( array_intersect( array_merge( array( '' ), WC_Tax::get_tax_class_slugs() ), $classes ) );
			$scls  = $found ? (string) $found[0] : false;
		}
		if ( false !== $scls ) {
			$ship_rates = WC_Tax::find_shipping_rates( array_merge( $loc, array( 'tax_class' => $scls ) ) );
		}
	}
	// El descuento aplica solo sobre las líneas de producto (misma regla que dox_pos_discount_fee_taxes).
	$taxes   = array();
	$fee_tax = 0.0;
	foreach ( $rows as $r ) {
		$taxes[] = array_sum( WC_Tax::calc_tax( $r[0], $r[1], false ) );
		if ( $discount > 0 && $sub > 0 ) {
			$fee_tax += array_sum( WC_Tax::calc_tax( -$discount * $r[0] / $sub, $r[1], false ) );
		}
	}
	$ship_tax = 0.0;
	if ( $ship > 0 && $ship_taxable && $ship_rates ) {
		$ship_tax = array_sum( WC_Tax::calc_shipping_tax( $ship, $ship_rates ) );
	}
	$round = 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' );
	$tax   = $round ? wc_round_tax_total( array_sum( $taxes ) ) : array_sum( array_map( 'wc_round_tax_total', $taxes ) );
	$tax  += wc_round_tax_total( $ship_tax ) + wc_round_tax_total( $fee_tax );
	$tax   = round( max( 0.0, $tax ), $dec );
	$total = round( max( 0.0, $sub - $discount + $ship + $tax ), $dec );
	return array(
		'subtotal' => round( $sub, $dec ),
		'discount' => round( $discount, $dec ),
		'shipping' => round( $ship, $dec ),
		'tax'      => $tax,
		'total'    => $total,
		'included' => false,
	);
}

/**
 * Lo que no es un pedido (una entrada de mercancía, un carrito) se marca como demostración con
 * el prefijo de su referencia. Anular una entrada de ejemplo no puede restar existencias de verdad.
 *
 * @param string $ref La referencia de la fila.
 * @return bool
 */
function dox_pos_is_demo_ref( $ref ) {
	return 0 === strpos( (string) $ref, DOX_POS_DEMO_REF );
}
