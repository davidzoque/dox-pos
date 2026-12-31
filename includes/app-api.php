<?php
/**
 * Lo que la caja le da a las apps nativas además de lo que ya usa la web: las rutas /app/home, /app/reports, /app/scan y
 * /app/products/{id}, y los campos añadidos a la lista de pedidos y a la cotización. Las cuentas y las reglas
 * viven aquí, en el servidor, para que la app no calcule nada. Todo existe solo con la conexión encendida
 * (ver includes/app.php); con ella apagada, la caja responde igual que siempre.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const DOX_POS_APP_HOME_RECENT = 6;  // Las últimas ventas del Inicio.
const DOX_POS_APP_HOME_ITEMS  = 20; // Cuántos pedidos por cobrar y por enviar trae el Inicio.
const DOX_POS_APP_REPORT_TOP = 10; // Cuántos productos trae lo más vendido.
const DOX_POS_APP_REPORT_DAYS = 62; // Con más días que estos la gráfica va por meses.
const DOX_POS_APP_MAX_STOCK   = 1000000; // Más que esto en existencias es un dedo mal puesto.

/**
 * Las rutas exclusivas de la app. Se enganchan desde dox_pos_app_boot(), así que solo existen con la conexión encendida.
 */
function dox_pos_app_api_routes() {
	$ns = 'dox-pos/v1';
	register_rest_route(
		$ns,
		'/app/home',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => fn() => rest_ensure_response( dox_pos_app_home() ),
			'permission_callback' => 'dox_pos_rest_permission',
		)
	);
	register_rest_route(
		$ns,
		'/app/reports',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => fn( WP_REST_Request $request ) => rest_ensure_response( dox_pos_app_reports( $request->get_param( 'period' ), $request->get_param( 'from' ), $request->get_param( 'to' ) ) ),
			'permission_callback' => 'dox_pos_rest_history_permission',
		)
	);
	register_rest_route(
		$ns,
		'/app/scan',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => fn( WP_REST_Request $request ) => dox_pos_rest_out( dox_pos_app_scan( is_scalar( $request->get_param( 'code' ) ) ? sanitize_text_field( (string) $request->get_param( 'code' ) ) : '' ) ),
			'permission_callback' => 'dox_pos_rest_permission',
		)
	);
	register_rest_route(
		$ns,
		'/app/products/(?P<id>\d+)',
		array(
			'methods'             => 'POST, PATCH',
			'callback'            => fn( WP_REST_Request $request ) => dox_pos_rest_out( dox_pos_app_edit_product( (int) $request['id'], (array) $request->get_json_params() ) ),
			'permission_callback' => 'dox_pos_rest_products_permission',
		)
	);
}

/* ------------------------------------------------ La fila de un pedido */

/**
 * Deja en la memoria de la petición lo que hace falta de un lote de pedidos (líneas, cargos, metas, reembolsos),
 * para que una lista no haga consultas por cada fila.
 *
 * @param int[] $ids Pedidos.
 */
function dox_pos_app_prime_orders( $ids ) {
	$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
	if ( ! $ids ) {
		return;
	}
	try {
		$store = WC_Data_Store::load( 'order' );
		if ( method_exists( $store->get_current_class_name(), 'prime_caches_for_orders' ) ) {
			$store->prime_caches_for_orders( $ids, array( 'type' => 'shop_order', 'return' => 'objects' ) );
		}
	} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Si WooCommerce cambia el método, solo se pierde el atajo.
	}
}

/**
 * Un lote de pedidos como los entiende la app: lo de dox_pos_format_order() más la foto, cuántos productos más
 * hay, lo que falta por cobrar, el impuesto, el vencimiento y lo que esta persona puede hacer ahora.
 *
 * @param WC_Order[] $orders Pedidos.
 * @return array
 */
function dox_pos_app_order_rows( $orders ) {
	$orders = array_values( $orders );
	dox_pos_app_prime_orders( array_map( fn( $o ) => $o->get_id(), $orders ) );
	// Los productos de las fotos, de una vez.
	$products = array();
	foreach ( $orders as $o ) {
		foreach ( $o->get_items() as $item ) {
			$products[] = (int) $item->get_product_id();
			$products[] = (int) $item->get_variation_id();
			break; // Solo la foto de la primera línea.
		}
	}
	$products = array_values( array_unique( array_filter( $products ) ) );
	if ( $products ) {
		_prime_post_caches( $products, false, true );
	}
	$images = array();
	foreach ( $orders as $o ) {
		foreach ( $o->get_items() as $item ) {
			$vid = (int) $item->get_variation_id();
			$pid = (int) $item->get_product_id();
			$img = $vid ? (int) get_post_meta( $vid, '_thumbnail_id', true ) : 0;
			if ( ! $img && $pid ) {
				$img = (int) get_post_meta( $pid, '_thumbnail_id', true );
			}
			if ( ! $img && $item->get_meta( '_dox_pos_free' ) ) {
				$img = (int) $item->get_meta( '_dox_pos_image' );
			}
			$images[ $o->get_id() ] = $img;
			break;
		}
	}
	$ids = array_values( array_unique( array_filter( $images ) ) );
	if ( $ids ) {
		_prime_post_caches( $ids, false, true );
	}
	$out = array();
	foreach ( $orders as $o ) {
		$img   = $images[ $o->get_id() ] ?? 0;
		$out[] = dox_pos_app_order_fields( dox_pos_format_order( $o ), $o, $img ? (string) wp_get_attachment_image_url( $img, 'woocommerce_thumbnail' ) : '' );
	}
	return $out;
}

/**
 * Lo que se le añade a un pedido ya formateado.
 *
 * @param array    $f     Lo de dox_pos_format_order().
 * @param WC_Order $order El pedido.
 * @param string   $photo Foto de la primera línea.
 * @return array
 */
function dox_pos_app_order_fields( $f, $order, $photo ) {
	$l = $f['layaway'];
	// "Por cobrar" como el Panel: el resto de un apartado, o un contraentrega que no se ha entregado.
	$balance = 0.0;
	if ( 'apartado' === $f['status'] || ( $f['cod'] && in_array( $f['status'], array( 'por_enviar', 'enviado' ), true ) ) ) {
		$balance = 'apartado' === $f['status'] ? (float) $f['total'] : max( 0.0, round( (float) $f['total'] - (float) $order->get_total_refunded(), dox_pos_decimals( $order->get_currency() ) ) );
	}
	$f['photo']        = $photo;
	$f['more_items']   = max( 0, count( $order->get_items() ) - 1 );
	$f['balance']      = $balance;
	$f['tax']          = round( (float) $order->get_total_tax(), dox_pos_decimals( $order->get_currency() ) ); // El impuesto que va dentro del total.
	$f['tax_included'] = (bool) $order->get_prices_include_tax();                                             // Si los precios de la tienda ya lo traían.
	$f['due']          = $l && $l['open'] && $l['until'] ? array( 'at' => $l['until'], 'label' => $l['due'], 'expired' => (bool) $l['expired'] ) : null;
	$f['actions']      = dox_pos_app_order_actions( $f, $order );
	return $f;
}

/**
 * Lo que esta persona puede hacer ahora con un pedido: los botones de la caja web (botonesPedido() en caja.js)
 * con los permisos que exige dox_pos_order_action(). Si allá cambia una regla, cambia aquí.
 *
 * @param array    $f     El pedido formateado.
 * @param WC_Order $order El pedido.
 * @return array [{action, label, primary, confirm, fields}]
 */
function dox_pos_app_order_actions( $f, $order ) {
	static $deposit_methods = null;
	if ( null === $deposit_methods ) {
		$deposit_methods = (bool) array_filter( dox_pos_payment_methods(), fn( $m ) => ! empty( $m['paid'] ) );
	}
	$out    = array();
	$add    = function ( $action, $label, $fields = array(), $confirm = '' ) use ( &$out ) {
		$out[] = array(
			'action'  => $action,
			'label'   => $label,
			'primary' => ! $out,
			'confirm' => $confirm,
			'fields'  => $fields,
		);
	};
	$boss   = dox_pos_actor_can( 'manage_woocommerce' );
	$caja   = DOX_POS_VIA === $order->get_created_via();
	$number = $f['number'];
	// Anular: sin devolución al saldo ni todo devuelto (la caja web no lo ofrece) y lo que el servidor deje.
	$cancel = function () use ( $f, $order ) {
		if ( $f['credit_returned'] > 0 || $f['all_returned'] || dox_pos_cancel_problem( $order ) ) {
			return false;
		}
		return $f['deposit'] <= 0 || ! is_wp_error( dox_pos_credit_can_cancel( $order ) );
	};
	// Sacar plata de la caja es de quien administra (dox_pos_layaway_refund_check): a los demás no se les ofrece, se les avisa que queda como saldo.
	$paid_in = $f['layaway'] && $f['layaway']['deposited'] > 0;
	$refund  = function () use ( $paid_in, $boss ) {
		return $paid_in && $boss ? array( 'refund', 'refund_payment' ) : array();
	};
	switch ( $f['status'] ) {
		case 'apartado':
			$l  = $f['layaway'];
			$is = dox_pos_is_layaway( $order );
			if ( $is && ! dox_pos_layaway_open( $order ) ) {
				break;
			}
			$add( 'paid', __( 'Charge the rest', 'dox-pos' ), $is ? array( 'payment' ) : array() );
			if ( $l && $l['open'] ) {
				// El saldo se lleva por teléfono: sin uno que sirva de clave, el servidor no recibe el abono.
				$key = (string) $order->get_meta( '_dox_pos_credit_key' );
				if ( $deposit_methods && $l['remaining'] > 0 && '' !== ( '' !== $key ? $key : dox_pos_credit_key( $order->get_billing_phone() ) ) ) {
					$add( 'deposit', __( 'Add deposit', 'dox-pos' ), array( 'amount', 'payment' ) );
				}
				$add( 'deadline', __( 'Change deadline', 'dox-pos' ), array( 'hours' ) );
			}
			$who     = '' !== $f['customer'] ? $f['customer'] : __( 'this customer', 'dox-pos' );
			$confirm = '';
			if ( ! $paid_in ) {
				/* translators: %s: customer name */
				$confirm = sprintf( __( 'Release the layaway for %s? The product goes back to stock.', 'dox-pos' ), $who );
			} elseif ( ! $boss ) {
				/* translators: %s: customer name */
				$confirm = sprintf( __( 'Release the layaway for %s? The product goes back to stock. What they paid stays as store credit.', 'dox-pos' ), $who );
			}
			$add( 'release', __( 'Release', 'dox-pos' ), $refund(), $confirm );
			break;
		case 'sin_pagar':
		case 'por_confirmar':
		case 'fallido':
			$no_stock = 'por_confirmar' !== $f['status']; // Sin pagar o rechazado: todavía no descontó inventario.
			if ( $caja || $boss ) {
				/* translators: %s: order number */
				$add( 'paid', __( 'Paid', 'dox-pos' ), array(), sprintf( $no_stock ? __( 'Confirm the payment of order #%s? It moves to ready to ship and the stock goes down.', 'dox-pos' ) : __( 'Confirm the payment of order #%s? It moves to ready to ship.', 'dox-pos' ), $number ) );
			}
			if ( ! dox_pos_cancel_problem( $order ) ) {
				/* translators: %s: order number */
				$add( 'cancel', __( 'Cancel', 'dox-pos' ), array(), sprintf( $no_stock ? __( 'Cancel order #%s?', 'dox-pos' ) : __( 'Cancel order #%s? The stock goes back.', 'dox-pos' ), $number ) );
			}
			break;
		case 'por_enviar':
			$add( 'shipped', __( 'Mark as shipped', 'dox-pos' ), array( 'carrier', 'tracking' ) );
			if ( $cancel() ) {
				/* translators: %s: order number */
				if ( $paid_in && ! $boss ) {
					/* translators: %s: order number */
					$msg = __( 'Cancel order #%s? The stock goes back. The deposits stay as store credit; anything else they paid is not refunded here.', 'dox-pos' );
				} else {
					/* translators: %s: order number */
					$msg = $f['paid'] && ! $f['cod'] ? __( 'Cancel order #%s? The stock goes back. What they paid is not refunded here: give it back yourself if needed.', 'dox-pos' ) : __( 'Cancel order #%s? The stock goes back.', 'dox-pos' );
				}
				$add( 'cancel', __( 'Cancel', 'dox-pos' ), $refund(), sprintf( $msg, $number ) );
			}
			break;
		case 'enviado':
			/* translators: %s: order number */
			$add( 'delivered', __( 'Mark as delivered', 'dox-pos' ), array(), sprintf( __( 'Mark order #%s as delivered? The order is closed.', 'dox-pos' ), $number ) );
			if ( $boss && $cancel() ) {
				/* translators: %s: order number */
				$add( 'cancel', __( 'Cancel', 'dox-pos' ), $refund(), sprintf( $f['paid'] && ! $f['cod'] ? __( 'Cancel order #%s? It was already shipped. The stock goes back. What they paid is not refunded here: give it back yourself if needed.', 'dox-pos' ) : __( 'Cancel order #%s? It was already shipped. The stock goes back.', 'dox-pos' ), $number ) );
			}
			break;
		case 'anulado':
			if ( $f['can_restore'] ) {
				/* translators: %s: order number */
				$add( 'restore', __( 'Restore', 'dox-pos' ), array(), sprintf( __( 'Restore order #%s?', 'dox-pos' ), $number ) );
			}
			break;
	}
	if ( dox_pos_can_see_losses() ) {
		$add( 'loss', $f['loss'] > 0 ? __( 'Loss', 'dox-pos' ) : __( 'Note a loss', 'dox-pos' ), array( 'amount', 'note' ) );
		$out[ count( $out ) - 1 ]['primary'] = false; // Anotar una pérdida nunca es lo principal.
	}
	return $out;
}

/**
 * En el detalle ya se sabe a qué estado vuelve un pedido y qué se mueve: la pregunta de Restaurar es ese texto. En la
 * lista va la corta, que mirarlo en cada pedido (existencias, saldo, cierres) la haría lenta.
 *
 * @param array $f El detalle del pedido, con actions y restore.
 * @return array
 */
function dox_pos_app_restore_confirm( $f ) {
	foreach ( $f['restore'] ? $f['actions'] : array() as $i => $a ) {
		if ( 'restore' === $a['action'] ) {
			$f['actions'][ $i ]['confirm'] = $f['restore']['text'];
		}
	}
	return $f;
}

/* --------------------------------------------------------------- Inicio */

/**
 * El Inicio de la app en una sola petición. Las cifras son las del Panel (mismos pedidos y mismas reglas):
 * sin permiso de Informes no va ninguna, solo los pedidos por cobrar y por enviar.
 *
 * @param DateTime|null $now El momento que cuenta como "ahora" (las pruebas del cambio de hora); la ruta usa el real.
 * @return array
 */
function dox_pos_app_home( $now = null ) {
	$tz       = wp_timezone();
	$now      = $now ? $now->setTimezone( $tz ) : new DateTime( 'now', $tz );
	$today    = $now->format( 'Y-m-d' );
	$clock    = $now->format( 'H:i:s' );
	$hour     = (int) $now->format( 'G' );
	$currency = strtoupper( dox_pos_report_currency() ? dox_pos_report_currency() : dox_pos_currency() );
	$full     = dox_pos_history_full();
	$out      = array(
		'reports'  => $full,
		'now'      => array( 'date' => $today, 'time' => $now->format( 'H:i' ), 'hour' => $hour, 'timezone' => wp_timezone_string() ),
		'currency' => $currency,
		'decimals' => dox_pos_decimals( $currency ),
	);
	$recent = array();
	if ( $full ) {
		$yday   = ( new DateTime( $today . ' 12:00:00', $tz ) )->modify( '-1 day' )->format( 'Y-m-d' ); // Al mediodía: restar días no tropieza con cambios de hora.
		$series = array( $today => array_fill( 0, 24, 0.0 ), $yday => array_fill( 0, 24, 0.0 ) );
		$sum    = array( $today => array( 'sold' => 0.0, 'orders' => 0 ), $yday => array( 'sold' => 0.0, 'orders' => 0 ) );
		// Los dos días de una vez, con la regla de dox_pos_history_sales(): lo vendido es el total menos lo devuelto en dinero.
		dox_pos_history_each_order(
			dox_pos_history_order_ids( dox_pos_history_range( $yday, $today ), 0, DOX_POS_SOLD ),
			function ( $o ) use ( $today, $clock, &$series, &$sum, &$recent ) {
				$recent[ $o->get_id() ] = $o;
				if ( count( $recent ) > DOX_POS_APP_HOME_RECENT * 4 ) {
					$recent = dox_pos_app_latest_sales( $recent ); // Para no cargar en memoria las ventas de los dos días.
				}
				$at = dox_pos_order_sale_date( $o );
				if ( ! $at ) {
					return;
				}
				$day = $at->date_i18n( 'Y-m-d' );
				if ( ! isset( $sum[ $day ] ) ) {
					return;
				}
				$net = round( (float) $o->get_total() - (float) $o->get_total_refunded(), 2 );
				$series[ $day ][ (int) $at->date_i18n( 'G' ) ] += $net;
				// Ayer cuenta solo hasta esta misma hora de reloj (así el cambio de hora no descuadra nada).
				if ( $day === $today || $at->date_i18n( 'H:i:s' ) <= $clock ) {
					$sum[ $day ]['sold'] += $net;
					++$sum[ $day ]['orders'];
				}
			}
		);
		foreach ( $sum as $day => $s ) {
			$sum[ $day ]['sold'] = round( $s['sold'], 2 );
		}
		$out['today']     = $sum[ $today ] + array( 'cashed' => round( (float) dox_pos_history_cash( $today, $today, false )['totals']['cashed'], 2 ) );
		$out['yesterday'] = $sum[ $yday ];
		$out['compare']   = array(
			'sold_pct'    => $sum[ $yday ]['sold'] > 0 ? round( ( $sum[ $today ]['sold'] - $sum[ $yday ]['sold'] ) / $sum[ $yday ]['sold'] * 100, 1 ) : null,
			'orders_diff' => $sum[ $today ]['orders'] - $sum[ $yday ]['orders'],
		);
		$out['series']    = array(
			'today'     => array_map( fn( $h ) => $h > $hour ? null : round( $series[ $today ][ $h ], 2 ), range( 0, 23 ) ),
			'yesterday' => array_map( fn( $v ) => round( $v, 2 ), $series[ $yday ] ),
		);
		// En una tienda con poco movimiento, las últimas ventas pueden ser de antes de ayer.
		if ( count( $recent ) < DOX_POS_APP_HOME_RECENT ) {
			$args = array(
				'limit'   => DOX_POS_APP_HOME_RECENT * 3,
				'type'    => 'shop_order',
				'orderby' => 'date',
				'order'   => 'DESC',
				'status'  => array_map( fn( $s ) => 0 === strpos( $s, 'wc-' ) ? $s : 'wc-' . $s, DOX_POS_SOLD ),
			);
			if ( ! dox_pos_show_web_orders() ) {
				$args['created_via'] = DOX_POS_VIA;
			}
			$only = dox_pos_report_currency();
			// Un apartado creado hace semanas cuenta el día que se terminó de pagar: esos se buscan aparte, por su último cambio.
			$old = array_merge(
				wc_get_orders( $args ),
				wc_get_orders( array_merge( $args, array( 'orderby' => 'modified', 'meta_key' => '_dox_pos_layaway' ) ) ) // phpcs:ignore WordPress.DB.SlowDBQuery
			);
			foreach ( $old as $o ) {
				if ( '' === $only || strtoupper( (string) $o->get_currency() ) === $only ) {
					$recent[ $o->get_id() ] = $o;
				}
			}
		}
		$recent = array_slice( dox_pos_app_latest_sales( $recent ), 0, DOX_POS_APP_HOME_RECENT, true );
	}
	$open    = array();
	$pending = dox_pos_dashboard_pending( $open );
	$collect = array_slice( $open['to_collect'], 0, DOX_POS_APP_HOME_ITEMS );
	$ship    = array_slice( $open['to_ship'], 0, DOX_POS_APP_HOME_ITEMS );
	// Todas las filas en un solo lote (un pedido puede estar en varias listas).
	$all = array();
	foreach ( array_merge( array_values( $recent ), $collect, $ship ) as $o ) {
		$all[ $o->get_id() ] = $o;
	}
	$rows = array();
	foreach ( dox_pos_app_order_rows( $all ) as $r ) {
		$rows[ $r['id'] ] = $r;
	}
	$pick              = fn( $orders ) => array_values( array_map( fn( $o ) => $rows[ $o->get_id() ], $orders ) );
	$out['to_collect'] = array( 'items' => $pick( $collect ), 'more' => count( $open['to_collect'] ) > count( $collect ) );
	$out['to_ship']    = array( 'items' => $pick( $ship ), 'more' => count( $open['to_ship'] ) > count( $ship ) );
	if ( $full ) {
		$out['recent'] = $pick( array_values( $recent ) );
		$by            = array();
		foreach ( $pending['by_currency'] as $c ) {
			$by[] = array( 'currency' => $c['currency'], 'amount' => round( $c['cod'] + $c['holds'], dox_pos_decimals( $c['currency'] ) ), 'count' => $c['cod_n'] + $c['holds_n'] );
		}
		$main                           = $by && $by[0]['currency'] === $currency ? $by[0] : array( 'amount' => 0.0, 'count' => 0 );
		$out['to_collect']['amount']      = $main['amount'];
		$out['to_collect']['count']       = $main['count'];
		$out['to_collect']['by_currency'] = $by;
		$out['to_ship']['count']          = $pending['por_enviar'];
	}
	return $out;
}

/**
 * Unas ventas de la más reciente a la más vieja, según la fecha en que cuentan (dox_pos_order_sale_date).
 *
 * @param WC_Order[] $orders Pedidos, por su id.
 * @return WC_Order[] Como mucho DOX_POS_APP_HOME_RECENT, por su id.
 */
function dox_pos_app_latest_sales( $orders ) {
	$when = function ( $o ) {
		$d = dox_pos_order_sale_date( $o );
		return $d ? $d->getTimestamp() : 0;
	};
	uasort( $orders, fn( $a, $b ) => array( $when( $b ), $b->get_id() ) <=> array( $when( $a ), $a->get_id() ) );
	return array_slice( $orders, 0, DOX_POS_APP_HOME_RECENT, true );
}

/* ------------------------------------------------ Código de barras o SKU */

/**
 * El producto de un código (SKU o GTIN), esté o no encendido el Mostrador. Uno oculto solo lo ve
 * quien puede editar productos.
 *
 * @param string $code Lo que se leyó.
 * @return array|WP_Error {item, vid, published}
 */
function dox_pos_app_scan( $code ) {
	$code = trim( (string) $code );
	$none = new WP_Error( 'dox_pos_no_existe', __( 'That product does not exist.', 'dox-pos' ), array( 'status' => 404 ) );
	if ( '' === $code ) {
		return $none;
	}
	$found = dox_pos_counter_scan( $code );
	if ( $found ) {
		return $found + array( 'published' => true );
	}
	if ( ! dox_pos_actor_can( dox_pos_products_cap() ) ) {
		return $none;
	}
	$id = (int) wc_get_product_id_by_sku( $code );
	if ( ! $id && function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
		$id = (int) wc_get_product_id_by_global_unique_id( $code );
	}
	$id   = $id ? dox_pos_lang_main_id( $id ) : 0; // Si el código dio con la ficha en otro idioma, va la principal.
	$pid  = $id ? dox_pos_parent_id( $id ) : 0;
	$item = $pid ? dox_pos_format_product( $pid, true ) : null;
	if ( ! $item || 'trash' === get_post_status( $pid ) ) {
		return $none;
	}
	$vid = $pid !== $id ? $id : ( 1 === count( $item['variations'] ) ? (int) $item['variations'][0]['id'] : 0 );
	return array( 'item' => $item, 'vid' => $vid, 'published' => 'publish' === get_post_status( $pid ) );
}

/* ------------------------------------------------ Edición parcial */

/**
 * El error de un campo que llegó con algo que no es.
 *
 * @param string $field El campo.
 * @return WP_Error
 */
function dox_pos_app_bad_value( $field ) {
	/* translators: %s: name of the field */
	return new WP_Error( 'dox_pos_dato_invalido', sprintf( __( 'The value of “%s” is not valid.', 'dox-pos' ), $field ) );
}

/**
 * Un entero de verdad dentro de un rango: 3, "3" o 3.0; nunca 2.7, true ni "12abc".
 *
 * @return int|null
 */
function dox_pos_app_int( $v, $min, $max ) {
	$ok = is_int( $v ) || ( is_float( $v ) && is_finite( $v ) && floor( $v ) === $v && abs( $v ) <= DOX_POS_APP_MAX_STOCK ) || ( is_string( $v ) && preg_match( '/^-?\d{1,9}$/D', $v ) );
	return $ok && (int) $v >= $min && (int) $v <= $max ? (int) $v : null;
}

/**
 * Un precio: número finito y no negativo, o su texto con punto decimal; nunca "1e3", "1,5" ni true.
 *
 * @return string|null
 */
function dox_pos_app_amount( $v ) {
	if ( is_string( $v ) ) {
		return preg_match( '/^\d{1,12}(\.\d{1,8})?$/D', $v ) ? wc_format_decimal( $v ) : null;
	}
	return ( is_int( $v ) || is_float( $v ) ) && is_finite( $v ) && $v >= 0 && $v < 1e12 ? wc_format_decimal( $v ) : null;
}

/**
 * La ficha con los precios guardados, que son los que la app edita. `price` sigue siendo el que se cobra
 * (la oferta, o el de la zona de precios). En un producto con variaciones, los de arriba van solo si todas
 * coinciden; si no, null y se miran en cada una.
 *
 * @param array $card La ficha (dox_pos_product_card).
 * @return array
 */
function dox_pos_app_card_prices( $card ) {
	$of = function ( $id ) {
		$p = wc_get_product( $id );
		$r = $p ? (string) $p->get_regular_price( 'edit' ) : '';
		$s = $p ? (string) $p->get_sale_price( 'edit' ) : '';
		return array( 'regular_price' => '' === $r ? null : (float) $r, 'sale_price' => '' === $s ? null : (float) $s );
	};
	foreach ( $card['variations'] as $i => $v ) {
		$card['variations'][ $i ] = array_merge( $v, $of( $v['id'] ) );
	}
	foreach ( array( 'regular_price', 'sale_price' ) as $k ) {
		$all        = 'variable' === $card['type'] ? array_column( $card['variations'], $k ) : array( $of( $card['id'] )[ $k ] );
		$card[ $k ] = $all && 1 === count( array_unique( $all, SORT_REGULAR ) ) ? $all[0] : null;
	}
	$card['price_currency'] = strtoupper( (string) get_option( 'woocommerce_currency' ) );
	return $card;
}

/**
 * Las fotos de un producto en su orden: la principal y después la galería.
 *
 * @param WC_Product $p El producto.
 * @return int[]
 */
function dox_pos_app_product_images( $p ) {
	$ids = array_merge( array( (int) $p->get_image_id( 'edit' ) ), array_map( 'intval', $p->get_gallery_image_ids( 'edit' ) ) );
	return array_values( array_filter( array_unique( $ids ), 'wp_attachment_is_image' ) );
}

/**
 * Una lista de ids de fotos sin repetidos, o null si llegó otra cosa.
 *
 * @param mixed $v Lo que llegó.
 * @return int[]|null
 */
function dox_pos_app_ids( $v ) {
	if ( ! is_array( $v ) || array_values( $v ) !== $v ) {
		return null;
	}
	$ids = array();
	foreach ( $v as $one ) {
		$id = dox_pos_app_int( $one, 1, PHP_INT_MAX );
		if ( null === $id || in_array( $id, $ids, true ) ) {
			return null;
		}
		$ids[] = $id;
	}
	return $ids;
}

/**
 * Cambia de un producto solo lo que llega: precio normal, oferta, existencias, nombre, publicado y sus fotos. No toca
 * categorías, descripción, opciones ni la foto propia de cada variación, y no lo oculta si no se pide. Se valida todo
 * antes de guardar nada.
 *
 * @param int   $id   Producto (o una de sus tallas).
 * @param array $data {name?, published?, price_currency?, regular_price?, sale_price?, stock?, stock_was?,
 *                    variations?: [{id, regular_price?, sale_price?, stock?, stock_was?}], images?: int[],
 *                    images_was?: int[]}. null es como no mandarlo; sale_price "" quita la oferta e images [] las fotos.
 * @param callable|null $before_save Validación opcional del lote bajo los candados del producto.
 * @return array|WP_Error La ficha, como GET products/{id}/card.
 */
function dox_pos_app_edit_product( $id, $data, $before_save = null ) {
	global $wpdb;
	$p = wc_get_product( (int) $id );
	if ( $p && $p->is_type( 'variation' ) ) {
		$p = wc_get_product( $p->get_parent_id() );
	}
	if ( ! $p || 'trash' === $p->get_status() ) {
		return new WP_Error( 'dox_pos_no_existe', __( 'That product does not exist.', 'dox-pos' ), array( 'status' => 404 ) );
	}
	if ( ! in_array( $p->get_type(), array( 'simple', 'variable' ), true ) ) {
		return new WP_Error( 'dox_pos_no_editable', __( 'That product cannot be edited from the register.', 'dox-pos' ) );
	}
	$pid  = (int) $p->get_id();
	$lock = 'dox_pos_edit_' . $wpdb->prefix . $pid;
	if ( ! (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return new WP_Error( 'dox_pos_ocupado', __( 'This product’s stock is being updated on another device. Try again in a moment.', 'dox-pos' ) );
	}
	$pool_locks = array();
	try {
		$ids  = $p->is_type( 'variable' ) ? array_map( 'intval', $p->get_children() ) : array();
		$objs = array( $p );
		foreach ( $ids as $vid ) {
			$v = wc_get_product( $vid );
			if ( $v ) {
				$objs[] = $v;
			}
		}
		$names = dox_pos_pool_lock_names( $objs );
		if ( $names && ! dox_pos_pool_lock_acquire( $names, 10 ) ) {
			return new WP_Error( 'dox_pos_ocupado', __( 'This product’s stock is being updated on another device. Try again in a moment.', 'dox-pos' ) );
		}
		$pool_locks = $names;
		// Bajo candado, todo se vuelve a leer: otra petición pudo cambiarlo mientras se esperaba.
		dox_pos_pool_forget();
		foreach ( array_merge( array( $pid ), $ids ) as $cid ) {
			clean_post_cache( $cid );
		}
		if ( $before_save ) {
			$checked = $before_save();
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}
		return dox_pos_app_edit_product_locked( $pid, $ids, $data );
	} finally {
		if ( $pool_locks ) {
			dox_pos_pool_lock_release( $pool_locks );
		}
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

/**
 * La edición, ya con los candados puestos (ver dox_pos_app_edit_product).
 *
 * @param int   $pid  Producto.
 * @param int[] $vids Sus variaciones.
 * @param array $data Lo que llegó.
 * @return array|WP_Error
 */
function dox_pos_app_edit_product_locked( $pid, $vids, $data ) {
	$p        = wc_get_product( $pid );
	$variable = $p->is_type( 'variable' );
	$changed  = false;
	$name     = null;
	$clean    = fn( $a ) => array_filter( (array) $a, fn( $v ) => null !== $v ); // null es lo mismo que no mandarlo.
	$data     = $clean( $data );
	if ( isset( $data['variations'] ) && ! is_array( $data['variations'] ) ) {
		return dox_pos_app_bad_value( 'variations' );
	}

	// Lo pedido por cada variación, por su id.
	$rows = array();
	foreach ( $data['variations'] ?? array() as $row ) {
		if ( ! is_array( $row ) ) {
			return dox_pos_app_bad_value( 'variations' );
		}
		$row = $clean( $row );
		$vid = dox_pos_app_int( $row['id'] ?? null, 1, PHP_INT_MAX );
		if ( null === $vid || ! in_array( $vid, $vids, true ) ) {
			return new WP_Error( 'dox_pos_no_existe', __( 'That product does not exist.', 'dox-pos' ), array( 'status' => 404 ) );
		}
		$rows[ $vid ] = $row;
	}

	// Los precios son los guardados, en la moneda de la tienda. `price` es el que se está cobrando (con oferta, o el
	// de una zona en otra moneda): escribirlo cambiaría el precio por otro, así que nunca se recibe.
	$money = false;
	foreach ( array_merge( array( $data ), array_values( $rows ) ) as $row ) {
		if ( array_key_exists( 'price', $row ) ) {
			return new WP_Error( 'dox_pos_precio_campo', __( 'This price was not saved: update the app and try again.', 'dox-pos' ) );
		}
		$money = $money || array_key_exists( 'regular_price', $row ) || array_key_exists( 'sale_price', $row );
	}
	$base = strtoupper( (string) get_option( 'woocommerce_currency' ) );
	if ( $money && ( ! is_string( $data['price_currency'] ?? null ) || strtoupper( $data['price_currency'] ) !== $base ) ) {
		/* translators: %s: currency code, like USD */
		return new WP_Error( 'dox_pos_moneda', sprintf( __( 'Prices are saved in %s, the store’s currency. Reload the product and try again.', 'dox-pos' ), $base ) );
	}

	if ( array_key_exists( 'name', $data ) ) {
		if ( ! is_string( $data['name'] ) ) {
			return dox_pos_app_bad_value( 'name' );
		}
		$name = sanitize_text_field( $data['name'] );
		if ( '' === $name ) {
			return new WP_Error( 'dox_pos_sin_nombre', __( 'Give the product a name.', 'dox-pos' ) );
		}
		$changed = true;
	}
	$published = $data['published'] ?? null;
	if ( null !== $published && ! is_bool( $published ) ) {
		return dox_pos_app_bad_value( 'published' );
	}
	$changed = $changed || null !== $published;

	// Las fotos, en el orden final: la primera es la principal y el resto la galería.
	$images = null;
	if ( array_key_exists( 'images', $data ) ) {
		$images = dox_pos_app_ids( $data['images'] );
		if ( null === $images ) {
			return dox_pos_app_bad_value( 'images' );
		}
		if ( array_key_exists( 'images_was', $data ) ) {
			$was = dox_pos_app_ids( $data['images_was'] );
			if ( null === $was ) {
				return dox_pos_app_bad_value( 'images_was' );
			}
			if ( dox_pos_app_product_images( $p ) !== $was ) {
				return new WP_Error( 'dox_pos_fotos_cambio', __( 'The photos of this product changed while you were editing. Reload the product and try again.', 'dox-pos' ), array( 'status' => 409 ) );
			}
		}
		foreach ( $images as $iid ) {
			if ( 'attachment' !== get_post_type( $iid ) || ! wp_attachment_is_image( $iid ) ) {
				return new WP_Error( 'dox_pos_foto', __( 'One of the photos no longer exists. Reload the product and try again.', 'dox-pos' ) );
			}
		}
		$changed = true;
	}

	// Los de arriba van a todo el producto; los de una variación mandan sobre ellos.
	$prices = array();
	foreach ( $variable ? $vids : array( $pid ) as $tid ) {
		$ask = array_intersect_key( $rows[ $tid ] ?? array(), array( 'regular_price' => 1, 'sale_price' => 1 ) )
			+ array_intersect_key( $data, array( 'regular_price' => 1, 'sale_price' => 1 ) );
		if ( ! $ask ) {
			continue;
		}
		$t = wc_get_product( $tid );
		if ( ! $t ) {
			continue;
		}
		$regular = (string) $t->get_regular_price( 'edit' );
		$sale    = (string) $t->get_sale_price( 'edit' );
		$set     = array();
		if ( array_key_exists( 'regular_price', $ask ) ) {
			$regular = dox_pos_app_amount( $ask['regular_price'] );
			if ( null === $regular ) {
				return dox_pos_app_bad_value( 'regular_price' );
			}
			if ( (float) $regular <= 0 ) {
				return new WP_Error( 'dox_pos_sin_precio', __( 'The price has to be greater than zero.', 'dox-pos' ) );
			}
			$set['regular_price'] = $regular;
		}
		if ( array_key_exists( 'sale_price', $ask ) ) {
			$sale = '' === $ask['sale_price'] ? '' : dox_pos_app_amount( $ask['sale_price'] ); // "" quita la oferta.
			if ( null === $sale ) {
				return dox_pos_app_bad_value( 'sale_price' );
			}
			if ( '' !== $sale && (float) $sale <= 0 ) {
				return new WP_Error( 'dox_pos_sin_precio', __( 'The price has to be greater than zero.', 'dox-pos' ) );
			}
			$set['sale_price'] = $sale;
		}
		// La oferta nunca se borra sola: si queda igual o por encima del precio normal, no se guarda nada.
		if ( '' !== $sale && (float) $sale >= (float) $regular ) {
			return new WP_Error( 'dox_pos_oferta_invalida', __( 'The sale price must be lower than the regular price.', 'dox-pos' ) );
		}
		$prices[ $tid ] = $set;
		$changed        = true;
	}

	// Las existencias. Cada cambio va a quien lleva el número: la talla, el producto (total compartido) o la
	// bolsa de su color (se escribe en una talla y sus hermanas la siguen, includes/pools.php).
	$stock = array(); // clave => [id que se escribe, cantidad, lo que la app veía].
	$asked = array();
	if ( array_key_exists( 'stock', $data ) ) {
		$asked[] = array( $pid, $data['stock'], $data['stock_was'] ?? null );
	}
	foreach ( $rows as $vid => $row ) {
		if ( array_key_exists( 'stock', $row ) ) {
			$asked[] = array( $vid, $row['stock'], $row['stock_was'] ?? null );
		}
	}
	$none = new WP_Error( 'dox_pos_sin_existencias', __( 'The stock of this product cannot be changed from the app. Change it in the register.', 'dox-pos' ) );
	foreach ( $asked as $a ) {
		list( $tid, $qty, $was ) = $a;
		$qty = dox_pos_app_int( $qty, 0, DOX_POS_APP_MAX_STOCK );
		if ( null === $qty ) {
			return dox_pos_app_bad_value( 'stock' );
		}
		// Obligatorio: sin lo que la app veía, el número se pondría tal cual y pisaría las ventas hechas entretanto.
		$was = dox_pos_app_int( $was, -DOX_POS_APP_MAX_STOCK, DOX_POS_APP_MAX_STOCK ); // Puede ir negativo (pedidos en espera).
		if ( null === $was ) {
			return dox_pos_app_bad_value( 'stock_was' );
		}
		$t = wc_get_product( $tid );
		if ( ! $t || ! $t->managing_stock() ) {
			return $none;
		}
		$pool = $t->is_type( 'variation' ) ? dox_pos_pool_key( $t ) : '';
		$hold = '' !== $pool ? $tid : (int) $t->get_stock_managed_by_id();
		// Con prendas repartidas por talla real, cambiar solo el total descuadraría el reparto.
		foreach ( $vids as $vid ) {
			$v = wc_get_product( $vid );
			if ( $v && ( $vid === $tid || (int) $v->get_stock_managed_by_id() === $hold || ( '' !== $pool && dox_pos_pool_key( $v ) === $pool ) ) && null !== dox_pos_real_info( $v ) ) {
				return $none;
			}
		}
		$key = '' !== $pool ? 'pool:' . $pool : 'id:' . $hold;
		if ( isset( $stock[ $key ] ) && $stock[ $key ][1] !== $qty ) {
			return $none; // Las mismas unidades compartidas con dos números distintos.
		}
		$now = '' !== $pool ? (int) dox_pos_pool_stock( $pid, $pool ) : (int) $t->get_stock_quantity();
		if ( $was !== $now ) {
			/* translators: 1: current stock in store, 2: stock when the form was opened */
			return new WP_Error( 'dox_pos_stock_cambio', sprintf( __( 'Stock changed while you were editing (now %1$d, was %2$d). Reload the product and try again.', 'dox-pos' ), $now, $was ) );
		}
		$stock[ $key ] = array( '' !== $pool ? $tid : $hold, $qty, $was );
		$changed       = true;
	}

	if ( ! $changed ) {
		return new WP_Error( 'dox_pos_nada', __( 'There is nothing to change.', 'dox-pos' ) );
	}
	$invalid = apply_filters( 'dox_pos_product_validate', null, $data, $pid );
	if ( is_wp_error( $invalid ) ) {
		return $invalid;
	}

	$ctx = dox_pos_stock_context( 'edit' ); // El kardex: "Editado en la caja".
	try {
		foreach ( $prices as $tid => $set ) {
			$t = $tid === $pid ? $p : wc_get_product( $tid );
			if ( isset( $set['regular_price'] ) ) {
				$t->set_regular_price( $set['regular_price'] );
			}
			if ( isset( $set['sale_price'] ) ) {
				$t->set_sale_price( $set['sale_price'] );
				// Sin oferta se van sus fechas; y una oferta nueva no nace vencida por las fechas de la anterior.
				$to = $t->get_date_on_sale_to( 'edit' );
				if ( '' === $set['sale_price'] || ( $to && $to->getTimestamp() < time() ) ) {
					$t->set_date_on_sale_from( '' );
					$t->set_date_on_sale_to( '' );
				}
			}
			if ( $tid !== $pid ) {
				$t->save();
			}
		}
		if ( null !== $name ) {
			$p->set_name( $name );
		}
		if ( null !== $images ) {
			$p->set_image_id( $images[0] ?? 0 );
			$p->set_gallery_image_ids( array_slice( $images, 1 ) );
		}
		if ( true === $published ) {
			$p->set_status( 'publish' );
		} elseif ( false === $published && 'publish' === $p->get_status( 'edit' ) ) {
			dox_pos_set_hidden( $p );
		}
		$p->save();
		$lost = false;
		foreach ( $stock as $s ) {
			list( $tid, $qty, $was ) = $s;
			dox_pos_pool_forget();
			$t = wc_get_product( $tid );
			// Se mueve la diferencia con lo que la app veía: una venta que entre justo ahora no se pisa.
			if ( $qty !== $was ) {
				wc_update_product_stock( $t, abs( $qty - $was ), $qty > $was ? 'increase' : 'decrease' );
				$lost = $lost || dox_pos_stock_lost( $tid );
			}
		}
	} catch ( Throwable $e ) {
		/* translators: %s: reason */
		return new WP_Error( 'dox_pos_no_se_pudo', sprintf( __( 'WooCommerce would not save the product: %s', 'dox-pos' ), $e->getMessage() ) );
	} finally {
		dox_pos_stock_context_end( $ctx );
	}
	dox_pos_pool_forget();
	foreach ( $images ?? array() as $iid ) {
		delete_post_meta( $iid, '_dox_pos_pending' ); // Ya es del producto: la limpieza diaria no la borra.
		if ( (int) get_post_field( 'post_parent', $iid ) !== $pid ) {
			wp_update_post(
				array(
					'ID'          => $iid,
					'post_parent' => $pid,
				)
			);
		}
	}
	if ( $variable && $prices ) {
		WC_Product_Variable::sync( $pid );
	}
	wc_delete_product_transients( $pid );
	// La ficha que se devuelve se lee de nuevo: las tallas que comparten el total guardan el dato del producto en caché.
	foreach ( array_merge( array( $pid ), $vids ) as $cid ) {
		clean_post_cache( $cid );
		wc_delete_product_transients( $cid );
		wp_cache_delete( 'product-' . $cid, 'products' );
	}
	do_action( 'dox_pos_product_saved', $pid, $data, false ); // Los añadidos (el Pro: las traducciones, los precios por zona) guardan lo suyo.
	do_action( 'litespeed_purge_post', $pid );
	if ( $lost ) { // Lo demás quedó guardado; las unidades no, y hay que saberlo.
		return new WP_Error( 'dox_pos_ocupado', __( 'This product’s stock is being updated on another device. Try again in a moment.', 'dox-pos' ) );
	}
	return dox_pos_product_card( $pid );
}

/* ------------------------------------------------ La cotización completa */

/**
 * Lo que a sale/quote le falta para que la app no calcule: abono, saldo, lo que queda de cada línea y
 * todo lo que impediría guardar. Recibe el mismo cuerpo que POST orders y no guarda nada. Las reglas son
 * las de dox_pos_create_order_locked(): si allá cambia una, cambia aquí.
 *
 * @param array $data Cuerpo de la venta.
 * @param array $q    Lo de dox_pos_sale_quote().
 * @return array
 */
function dox_pos_app_quote( $data, $q ) {
	$errors = array();
	$fail   = function ( $code, $message, $line = null ) use ( &$errors ) {
		$e = array( 'code' => $code, 'message' => $message );
		if ( null !== $line ) {
			$e['line'] = $line;
		}
		$errors[] = $e;
	};
	$report  = function ( $problem, $line = null ) use ( $fail ) {
		if ( is_wp_error( $problem ) ) {
			$fail( $problem->get_error_code(), $problem->get_error_message(), $line );
		}
	};
	$dec     = dox_pos_decimals();
	$hold    = ! empty( $data['hold'] );
	$counter = dox_pos_sale_is_counter( $data );
	$cust    = is_array( $data['customer'] ?? null ) ? $data['customer'] : array();
	$phone   = trim( sanitize_text_field( (string) ( $cust['phone'] ?? '' ) ) );

	// Las líneas. La misma talla en dos líneas se comprueba con la suma.
	$lines = array();
	$good  = array();
	$total = array();
	foreach ( (array) ( $data['lines'] ?? array() ) as $l ) {
		if ( is_array( $l ) ) {
			$total[ (int) ( $l['id'] ?? 0 ) ] = ( $total[ (int) ( $l['id'] ?? 0 ) ] ?? 0 ) + max( 0, (int) ( $l['qty'] ?? 0 ) );
		}
	}
	$seen = array();
	foreach ( array_values( (array) ( $data['lines'] ?? array() ) ) as $i => $l ) {
		if ( ! is_array( $l ) ) {
			continue;
		}
		$id  = (int) ( $l['id'] ?? 0 );
		$qty = (int) ( $l['qty'] ?? 0 );
		$p   = wc_get_product( $id );
		if ( $qty < 1 ) {
			continue;
		}
		if ( ! $p ) {
			$fail( 'dox_pos_no_existe', __( 'That product does not exist.', 'dox-pos' ), $i );
			continue;
		}
		if ( dox_pos_product_hidden( $p ) ) {
			$lines[] = array( 'index' => $i, 'id' => $id, 'qty' => $qty, 'name' => '', 'price' => 0.0, 'total' => 0.0, 'available' => 0 );
			$fail( 'dox_pos_no_disponible', __( 'This product is no longer for sale.', 'dox-pos' ), $i );
			continue;
		}
		$parent = $p->is_type( 'variation' ) ? wc_get_product( $p->get_parent_id() ) : $p;
		$price  = dox_pos_product_price( $p );
		$left   = null;
		if ( ! $p->is_in_stock() ) {
			$left = 0;
		} elseif ( $p->managing_stock() && ! $p->backorders_allowed() ) {
			list( $free_n ) = dox_pos_stock_free( $p );
			$real           = dox_pos_real_available_qty( $p );
			$left           = max( 0, null === $real ? $free_n : min( $free_n, $real ) );
		}
		$lines[] = array(
			'index'     => $i,
			'id'        => $id,
			'qty'       => $qty,
			'name'      => dox_pos_item_name( $p ),
			'price'     => $price,
			'total'     => round( $price * $qty, $dec ),
			'available' => $left,
		);
		if ( ! $parent || 'publish' !== $parent->get_status() ) {
			/* translators: %s: product */
			$fail( 'dox_pos_no_disponible', sprintf( __( '%s is no longer for sale.', 'dox-pos' ), dox_pos_item_name( $p ) ), $i );
			continue;
		}
		if ( $p->is_type( array( 'variable', 'variable-subscription', 'grouped' ) ) ) {
			/* translators: %s: product */
			$fail( 'dox_pos_sin_talla', sprintf( __( 'Choose the option of %s that is being sold.', 'dox-pos' ), dox_pos_item_name( $p ) ), $i );
			continue;
		}
		if ( empty( $seen[ $id ] ) ) {
			$report( dox_pos_stock_problem( $p, $total[ $id ] ), $i );
			$seen[ $id ] = true;
		}
		$good[] = array( 'product' => $p, 'qty' => $qty, 'real' => (int) ( $l['real'] ?? 0 ) );
	}
	$free = array();
	foreach ( array_values( (array) ( $data['free'] ?? array() ) ) as $i => $f ) {
		if ( ! is_array( $f ) ) {
			continue;
		}
		$fname  = sanitize_text_field( (string) ( $f['name'] ?? '' ) );
		$fprice = dox_pos_parse_money( $f['price'] ?? '' );
		if ( '' === $fname || null === $fprice || $fprice <= 0 ) {
			continue;
		}
		$n      = max( 1, min( 999, (int) ( $f['qty'] ?? 1 ) ) );
		$free[] = array( 'index' => $i, 'name' => $fname, 'price' => round( $fprice, $dec ), 'qty' => $n, 'total' => round( round( $fprice, $dec ) * $n, $dec ) );
	}
	$topup = 0.0;
	if ( is_array( $data['deposit'] ?? null ) ) {
		$damt  = dox_pos_parse_money( $data['deposit']['amount'] ?? '' );
		$topup = null !== $damt && $damt > 0 ? round( $damt, $dec ) : 0.0;
	}
	if ( ! $good && ! $free && ! $topup && ! $errors ) {
		$fail( 'dox_pos_sin_lineas', __( 'The order has no products.', 'dox-pos' ) );
	}
	$report( dox_pos_shared_stock_problem( $good ) );

	$discount = max( 0, (float) ( $data['discount'] ?? 0 ) );
	$subtotal = array_sum( array_column( $lines, 'total' ) ) + array_sum( array_column( $free, 'total' ) );
	if ( max( $subtotal, $topup ) > DOX_POS_MAX_AMOUNT ) {
		$fail( 'dox_pos_importe', __( 'That amount is too high.', 'dox-pos' ) );
	}
	$report( dox_pos_discount_problem( $discount, $subtotal ) );
	if ( ! $counter && dox_pos_is_counter_only() ) {
		$fail( 'dox_pos_solo_mostrador', __( 'Your user only has access to the Counter.', 'dox-pos' ) );
	}
	if ( $counter && ! dox_pos_counter_open_shift() ) {
		$fail( 'dox_pos_caja_cerrada', __( 'Open the till before charging.', 'dox-pos' ) );
	}

	$methods = $counter ? dox_pos_counter_payments() : dox_pos_payment_methods();
	$pay_key = sanitize_key( $data['payment'] ?? 'transferencia' );
	$pay     = $methods[ $pay_key ] ?? $methods[ dox_pos_default_payment() ] ?? reset( $methods );

	// El abono al apartar.
	$abono = 0.0;
	if ( $hold && is_array( $data['hold_deposit'] ?? null ) ) {
		$amt = dox_pos_parse_money( $data['hold_deposit']['amount'] ?? '' );
		if ( null !== $amt && $amt > 0 ) {
			$abono = round( $amt, $dec );
			$paid  = dox_pos_payment_methods();
			if ( empty( $paid[ sanitize_key( (string) ( $data['hold_deposit']['payment'] ?? '' ) ) ]['paid'] ) ) {
				$fail( 'dox_pos_abono', __( 'A deposit is money that comes in now: choose the payment method it came in.', 'dox-pos' ) );
			}
		}
	}
	if ( $hold && '' === $phone ) {
		$fail( 'dox_pos_telefono', __( 'A layaway needs the customer’s phone number.', 'dox-pos' ) );
	} elseif ( $abono > 0 && '' === dox_pos_credit_key( $phone ) ) {
		$fail( 'dox_pos_telefono', __( 'A deposit on a layaway needs the customer’s phone number.', 'dox-pos' ) );
	}
	$report( dox_pos_email_problem( trim( (string) ( $cust['email'] ?? '' ) ) ) );
	$tid_cfg = dox_pos_tax_id_settings();
	if ( $tid_cfg['enabled'] && $tid_cfg['required'] && '' === trim( sanitize_text_field( (string) ( $cust['tax_id'] ?? '' ) ) ) && ! $topup && ! $hold && ! ( ! empty( $data['terminal'] ) && has_filter( 'dox_pos_counter_charge' ) ) ) {
		/* translators: %s: tax ID / national ID field label */
		$fail( 'dox_pos_tax_id', sprintf( __( 'Write the customer’s %s.', 'dox-pos' ), $tid_cfg['label'] ) );
	}

	// El saldo a favor.
	$want = dox_pos_parse_money( $data['credit'] ?? 0 );
	$want = null === $want ? 0.0 : max( 0.0, round( $want, $dec ) );
	$all  = ! empty( $data['credit_all'] );
	$key  = dox_pos_credit_key( $phone );
	if ( ( $topup || $want > 0 || $all ) && '' === $key ) {
		$fail( 'dox_pos_telefono', __( 'Store credit is kept by phone number: write the customer’s phone.', 'dox-pos' ) );
	}
	if ( $topup && ( $hold || ( ! $counter && empty( $pay['paid'] ) ) ) ) {
		$fail( 'dox_pos_abono', __( 'A deposit is money that comes in now: record it as paid, with the payment method it came in.', 'dox-pos' ) );
	}
	$grand  = round( (float) $q['total'] + $topup, $dec );
	$credit = 0.0;
	if ( ( $want > 0 || $all ) && '' !== $key ) {
		$balance = dox_pos_credit_balance( $key );
		$room    = max( 0.0, round( $grand - $topup, $dec ) );
		if ( ( ! $all && $balance + 0.00001 < $want ) || ( $all && $want > 0 && $balance + 0.00001 < min( $want, $room ) ) ) {
			/* translators: %s: balance */
			$msg = sprintf( __( 'The customer’s store credit is %s now. Check the amount.', 'dox-pos' ), dox_pos_money( $balance ) );
			$fail( 'dox_pos_saldo', apply_filters( 'dox_pos_credit_short_message', $msg, $key, $balance ) );
		}
		$credit = round( max( 0.0, min( $all ? $balance : $want, $balance, $room ) ), $dec ); // Nunca más del que tiene.
	}
	$covered = $credit > 0 && $grand - $credit <= 0.00001; // Pagada entera con saldo.
	$owed = max( 0.0, round( $grand - $credit, $dec ) );
	if ( ! $counter && ! $hold && $owed > 0 && ! empty( $data['payments'] ) && is_array( $data['payments'] ) ) {
		$split = dox_pos_sale_split( $data['payments'], $owed ); // El pago repartido de Vender, antes de mirar si está cobrada (igual que al registrar).
		$report( $split );
		$pay = array( 'paid' => true );
	}

	if ( ! empty( $data['backdate'] ) ) {
		$backdate = dox_pos_backdate_check( $data['backdate'] );
		$report( $backdate );
		if ( ! is_wp_error( $backdate ) && ( $hold || $counter || $topup || ( ! $covered && empty( $pay['paid'] ) ) ) ) {
			$fail( 'dox_pos_otro_dia_tipo', __( 'A sale from another day has to be a sale already paid, from Sell, with no deposit to store credit.', 'dox-pos' ) );
		}
	}
	$report( apply_filters( 'dox_pos_order_problem', null, $good, $data ) );
	if ( $counter && ! $covered ) {
		$report( dox_pos_counter_split( (array) ( $data['payments'] ?? array() ), $pay_key, round( $grand - $credit, $dec ), isset( $data['tendered'] ) ? (float) wc_format_decimal( $data['tendered'] ) : null ) );
	}

	if ( $abono > 0 ) {
		$report( dox_pos_deposit_amount_problem( $abono, $owed, dox_pos_currency() ) ); // La regla del abono a un apartado.
	}
	$now  = $hold ? min( $abono, $owed ) : ( ( $counter || ! empty( $pay['paid'] ) ) ? $owed : 0.0 );
	return array_merge(
		$q,
		array(
			'total'   => $grand,
			'deposit' => $abono,
			'credit'  => $credit,
			'pay_now' => $now,
			'balance' => max( 0.0, round( $owed - $now, $dec ) ),
			'lines'   => $lines,
			'free'    => $free,
			'errors'  => $errors,
			'ok'      => ! $errors,
		)
	);
}

/* -------------------------------------------------------------- Los informes */

/**
 * Las fechas de un informe y las del periodo con que se compara, con las mismas reglas del Panel: la semana empieza
 * el lunes, y lo que va de semana o de mes se compara con los mismos días de antes, no con el periodo entero.
 *
 * @param mixed       $period today, week, month, last_month o custom (con from y to).
 * @param mixed       $from   AAAA-MM-DD.
 * @param mixed       $to     AAAA-MM-DD.
 * @param string|null $today  Hoy en la tienda (las pruebas pasan otro).
 * @return array{period:string,from:string,to:string,prev_from:string,prev_to:string}
 */
function dox_pos_app_report_dates( $period, $from = '', $to = '', $today = null ) {
	$today = $today ? $today : wp_date( 'Y-m-d' );
	$t0    = new DateTime( $today . ' 12:00:00', wp_timezone() ); // Al mediodía: sumar días no tropieza con cambios de hora.
	$day   = fn( $date, $move ) => ( clone $date )->modify( $move )->format( 'Y-m-d' );
	switch ( $period ) {
		case 'week':
			$back = (int) $t0->format( 'N' ) - 1;
			$out  = array( $day( $t0, "-$back days" ), $today, $day( $t0, '-' . ( $back + 7 ) . ' days' ), $day( $t0, '-7 days' ) );
			break;
		case 'month':
			$last = ( clone $t0 )->modify( 'first day of last month' );
			$same = min( (int) $t0->format( 'j' ), (int) $last->format( 't' ) );
			$out  = array( $t0->format( 'Y-m-01' ), $today, $last->format( 'Y-m-d' ), $last->format( 'Y-m-' ) . sprintf( '%02d', $same ) );
			break;
		case 'last_month':
			$last = ( clone $t0 )->modify( 'first day of last month' );
			$prev = ( clone $last )->modify( 'first day of last month' );
			$out  = array( $last->format( 'Y-m-01' ), $last->format( 'Y-m-t' ), $prev->format( 'Y-m-01' ), $prev->format( 'Y-m-t' ) );
			break;
		case 'custom':
			$range = dox_pos_history_range( is_string( $from ) ? $from : '', is_string( $to ) ? $to : '' );
			$start = new DateTime( $range['from'] . ' 12:00:00', wp_timezone() );
			$days  = (int) $start->diff( new DateTime( $range['to'] . ' 12:00:00', wp_timezone() ) )->days + 1;
			$out   = array( $range['from'], $range['to'], $day( $start, "-$days days" ), $day( $start, '-1 day' ) );
			break;
		default:
			$period = 'today';
			$out    = array( $today, $today, $day( $t0, '-1 day' ), $day( $t0, '-1 day' ) );
	}
	return array(
		'period'    => $period,
		'from'      => $out[0],
		'to'        => $out[1],
		'prev_from' => $out[2],
		'prev_to'   => $out[3],
	);
}

/**
 * Lo vendido entre dos días, sin repartos ni ganancia: basta para comparar y no carga de más en tiendas con muchos
 * pedidos. Con $clock, solo lo vendido hasta esa hora de cada día.
 *
 * @param string $from  AAAA-MM-DD.
 * @param string $to    AAAA-MM-DD.
 * @param string $clock HH:MM:SS, o vacío para el día entero.
 * @return array{sold:float,orders:int}
 */
function dox_pos_app_sold_until( $from, $to, $clock = '' ) {
	// Días enteros ya pasados casi no cambian, y releer un año de pedidos cada vez que se abre la pantalla pesa.
	$key = 'dox_pos_sold_' . md5( implode( '|', array( $from, $to, dox_pos_report_currency() ?: dox_pos_currency(), dox_pos_show_web_orders() ? 1 : 0, (int) get_option( 'dox_pos_dash_ver', 0 ) ) ) );
	$was = '' === $clock ? get_transient( $key ) : false;
	if ( is_array( $was ) ) {
		return $was;
	}
	$sum = array(
		'sold'   => 0.0,
		'orders' => 0,
	);
	dox_pos_history_each_order(
		dox_pos_history_order_ids( dox_pos_history_range( $from, $to ), 0, DOX_POS_SOLD ),
		function ( $o ) use ( $clock, &$sum ) {
			$at = '' === $clock ? null : dox_pos_order_sale_date( $o );
			if ( '' === $clock || ( $at && $at->date_i18n( 'H:i:s' ) <= $clock ) ) {
				$sum['sold'] += round( (float) $o->get_total() - (float) $o->get_total_refunded(), 2 );
				++$sum['orders'];
			}
		}
	);
	$sum['sold'] = round( $sum['sold'], 2 );
	if ( '' === $clock ) {
		set_transient( $key, $sum, 10 * MINUTE_IN_SECONDS );
	}
	return $sum;
}

/**
 * Los informes de la app en una sola petición, sin la lista de pedidos: totales, comparación, gráfica, ganancia y los
 * repartos. Las cifras son las de dox_pos_history_sales(), las mismas del Historial de la caja.
 *
 * @param mixed $period Ver dox_pos_app_report_dates().
 * @param mixed $from   AAAA-MM-DD.
 * @param mixed $to     AAAA-MM-DD.
 * @return array
 */
function dox_pos_app_reports( $period, $from = '', $to = '' ) {
	dox_pos_big_job();
	$dates    = dox_pos_app_report_dates( $period, $from, $to );
	$sales    = dox_pos_history_sales( $dates['from'], $dates['to'], 0, 0, false );
	$totals   = $sales['totals'];
	$currency = strtoupper( dox_pos_report_currency() ? dox_pos_report_currency() : dox_pos_currency() );
	// Como en el Inicio, hoy va contra ayer a esta misma hora. Lo demás, contra días enteros.
	$before = dox_pos_app_sold_until( $dates['prev_from'], $dates['prev_to'], 'today' === $dates['period'] ? wp_date( 'H:i:s' ) : '' );

	// La gráfica: cada día, o cada mes si son muchos. Lo que no vendió va en cero, para no saltarse huecos.
	$tz      = wp_timezone();
	$at      = new DateTime( $dates['from'] . ' 12:00:00', $tz );
	$end     = new DateTime( $dates['to'] . ' 12:00:00', $tz );
	$monthly = (int) $at->diff( $end )->days + 1 > DOX_POS_APP_REPORT_DAYS;
	$series  = array();
	for ( ; $at <= $end; $at->modify( '+1 day' ) ) {
		$key            = $at->format( $monthly ? 'Y-m-01' : 'Y-m-d' );
		$series[ $key ] = array(
			'date'   => $key,
			'sold'   => 0.0,
			'orders' => 0,
		);
	}
	foreach ( $sales['by_day'] as $row ) {
		$key = $monthly ? substr( $row['name'], 0, 7 ) . '-01' : $row['name'];
		if ( isset( $series[ $key ] ) ) {
			$series[ $key ]['sold']    = round( $series[ $key ]['sold'] + $row['total'], 2 );
			$series[ $key ]['orders'] += $row['n'];
		}
	}

	$split = fn( $rows ) => array_map(
		fn( $row ) => array(
			'name'   => (string) $row['name'],
			'sold'   => $row['total'],
			'orders' => (int) $row['n'],
		),
		$rows
	);
	$top   = array();
	foreach ( dox_pos_top_in_range( dox_pos_history_range( $dates['from'], $dates['to'] ), DOX_POS_APP_REPORT_TOP * 2 ) as $row ) {
		$product = wc_get_product( $row['id'] );
		if ( ! $product || 'trash' === $product->get_status() ) {
			continue;
		}
		$top[] = array(
			'id'    => (int) $row['id'],
			'name'  => $product->get_name(),
			'image' => $product->get_image_id() ? (string) wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) : '',
			'units' => (int) $row['units'],
			'sold'  => round( (float) $row['total'], 2 ),
		);
		if ( count( $top ) >= DOX_POS_APP_REPORT_TOP ) {
			break;
		}
	}

	return array(
		'period'    => $dates['period'],
		'from'      => $dates['from'],
		'to'        => $dates['to'],
		'today'     => wp_date( 'Y-m-d' ),
		'currency'  => $currency,
		'decimals'  => dox_pos_decimals( $currency ),
		'totals'    => array(
			'sold'     => $totals['sold'],
			'orders'   => $totals['orders'],
			'units'    => $totals['units'],
			'avg'      => $totals['avg'],
			'shipping' => $totals['shipping'],
			'refunded' => $totals['refunded'],
		),
		'previous'  => array(
			'from'     => $dates['prev_from'],
			'to'       => $dates['prev_to'],
			'sold'     => $before['sold'],
			'orders'   => $before['orders'],
			'sold_pct' => $before['sold'] > 0 ? round( ( $totals['sold'] - $before['sold'] ) / $before['sold'] * 100, 1 ) : null,
		),
		// null: esta persona no ve costos. Las ventas sin costo se cuentan aparte, no suman ganancia.
		'profit'    => $sales['costs'] ? array(
			'amount'       => $totals['profit'],
			'margin'       => $totals['margin'],
			'with_cost'    => $totals['profit_n'],
			'without_cost' => $totals['no_cost_n'],
			'losses'       => $sales['losses'] ? $totals['losses_total'] : 0.0,
		) : null,
		'unit'      => $monthly ? 'month' : 'day',
		'series'    => array_values( $series ),
		'top'       => $top,
		'payments'  => $split( $sales['by_payment'] ),
		'channels'  => $split( $sales['by_channel'] ),
		'sellers'   => $split( $sales['by_seller'] ),
	);
}
