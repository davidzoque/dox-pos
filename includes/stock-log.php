<?php
/**
 * El kardex: cada cambio de existencias deja una fila en su propia tabla, con cuántas había,
 * cuántas quedan, el motivo (venta #, apartado #, entrada #, anulación, edición, WooCommerce...),
 * quién lo hizo y el costo por unidad en ese momento (el de compra en una entrada). WooCommerce no guarda esto: solo deja una nota en el pedido cuando descuenta,
 * y de un cambio a mano en un producto no queda rastro.
 *
 * Se captura con los avisos que WooCommerce lanza al cambiar existencias
 * (woocommerce_product_set_stock y woocommerce_variation_set_stock), así que registra también
 * lo que se haga por fuera de la caja. El motivo lo pone el propio plugin cuando es él quien
 * mueve las existencias (dox_pos_stock_context) y, si no, se deduce del pedido que está
 * cambiando de estado o de dónde viene la petición (wp-admin, importación, API).
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function dox_pos_stock_log_table() {
	global $wpdb;
	return $wpdb->prefix . 'dox_pos_stock_log';
}

/* =====================================================================
 * El motivo: lo dice el plugin cuando es él quien mueve las existencias
 * ===================================================================== */

/**
 * Abre un contexto: todo cambio de existencias hasta dox_pos_stock_context_end() se apunta
 * con este motivo. Devuelve el contexto anterior, para restaurarlo.
 *
 * @param string $reason sale | hold | web | cancel | failed | release | refund | entry | entry_undo | writeoff | create | edit | trash | untrash | admin | import | api | cli | other.
 * @param int    $ref_id El pedido o la entrada, si lo hay.
 * @param string $note   Un detalle corto (el proveedor, la factura).
 * @param array  $costs  Solo una entrada: el costo de compra por unidad de cada producto o talla (id => costo).
 * @return array|null
 */
function dox_pos_stock_context( $reason, $ref_id = 0, $note = '', $costs = array() ) {
	$prev = $GLOBALS['dox_pos_stock_ctx'] ?? null;
	$GLOBALS['dox_pos_stock_ctx'] = array( 'reason' => (string) $reason, 'ref_id' => (int) $ref_id, 'note' => (string) $note, 'ids' => array(), 'costs' => (array) $costs );
	return $prev;
}

/**
 * Cierra el contexto y devuelve los ids de las filas que se apuntaron mientras estuvo abierto
 * (una entrada de mercancía los usa para ponerles su número, que no se sabe hasta guardarla).
 *
 * @param array|null $prev Lo que devolvió dox_pos_stock_context().
 * @return int[]
 */
function dox_pos_stock_context_end( $prev = null ) {
	$ids = $GLOBALS['dox_pos_stock_ctx']['ids'] ?? array();
	$GLOBALS['dox_pos_stock_ctx'] = $prev;
	return $ids;
}

/**
 * Pone el pedido o la entrada a unas filas ya apuntadas.
 *
 * @param int[] $ids    Filas.
 * @param int   $ref_id Pedido o entrada.
 */
function dox_pos_stock_log_set_ref( $ids, $ref_id ) {
	global $wpdb;
	$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	if ( ! $ids || ! (int) $ref_id ) {
		return;
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ref_id = %d WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', dox_pos_stock_log_table(), (int) $ref_id, ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- El sniff no cuenta los argumentos desempaquetados.
}

/**
 * Apunta en el kardex un hecho que no mueve unidades (un producto a la papelera o de vuelta): una fila con las
 * mismas unidades antes y después y cambio 0, para que quede quién y cuándo sin tocar el total. Nunca lanza errores.
 *
 * @param string          $reason  trash | untrash.
 * @param WC_Product      $product Producto, o la variación que lleva las unidades.
 * @param int|null        $units   Las unidades que lleva (null: no lleva existencias).
 * @param string          $note    Un detalle corto.
 */
function dox_pos_stock_log_event( $reason, $product, $units, $note = '' ) {
	try {
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$user = dox_pos_actor();
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			dox_pos_stock_log_table(),
			array(
				'created_at'   => current_time( 'mysql' ),
				'product_id'   => $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id(),
				'variation_id' => $product->is_type( 'variation' ) ? (int) $product->get_id() : 0,
				'sku'          => (string) $product->get_sku( 'edit' ),
				'name'         => dox_pos_item_name( $product ),
				'qty_before'   => null === $units ? null : (int) $units,
				'qty_after'    => null === $units ? null : (int) $units,
				'delta'        => 0,
				'reason'       => (string) $reason,
				'ref_id'       => 0,
				'user_id'      => (int) $user->ID,
				'user_name'    => $user->ID ? (string) $user->display_name : '',
				'note'         => mb_substr( (string) $note, 0, 255 ),
			),
			array( '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%d', '%d', '%s', '%s' )
		);
	} catch ( Throwable $e ) {
		error_log( 'Dox POS kardex: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

/* =====================================================================
 * El pedido que está cambiando de estado: WooCommerce descuenta o devuelve en ese momento
 * ===================================================================== */

// Descuenta al pagar, al pasar a procesando, completado o en espera; devuelve al cancelar, al volver a
// pendiente y, desde WooCommerce 11.0, al pasar a fallido un pedido que ya había descontado.
foreach ( array( 'woocommerce_payment_complete', 'woocommerce_order_status_processing', 'woocommerce_order_status_completed', 'woocommerce_order_status_on-hold' ) as $dox_pos_hook ) {
	add_action( $dox_pos_hook, 'dox_pos_stock_order_reduce', 9 );
	add_action( $dox_pos_hook, 'dox_pos_stock_order_done', 11 );
}
foreach ( array( 'woocommerce_order_status_cancelled', 'woocommerce_order_status_pending', 'woocommerce_order_status_refunded', 'woocommerce_order_status_failed' ) as $dox_pos_hook ) {
	add_action( $dox_pos_hook, 'dox_pos_stock_order_restore', 9 );
	add_action( $dox_pos_hook, 'dox_pos_stock_order_done', 11 );
}

function dox_pos_stock_order_reduce( $order_id ) {
	dox_pos_stock_order_context( $order_id, false );
}

function dox_pos_stock_order_restore( $order_id ) {
	dox_pos_stock_order_context( $order_id, true );
}

/**
 * Apunta qué pedido está cambiando de estado, salvo que el plugin ya haya dicho el motivo
 * (un apartado vencido, por ejemplo).
 *
 * @param int  $order_id Pedido.
 * @param bool $restore  Si devuelve existencias (cancelado) en vez de descontarlas.
 */
function dox_pos_stock_order_context( $order_id, $restore ) {
	if ( ! empty( $GLOBALS['dox_pos_stock_ctx']['reason'] ) ) {
		return;
	}
	$order = wc_get_order( (int) $order_id );
	if ( ! $order instanceof WC_Order ) {
		return;
	}
	$caja = DOX_POS_VIA === $order->get_created_via();
	if ( $restore ) {
		$reason = $order->has_status( 'refunded' ) ? 'refund' : ( $order->has_status( 'failed' ) ? 'failed' : 'cancel' );
	} elseif ( $caja ) {
		$reason = $order->has_status( 'on-hold' ) ? 'hold' : 'sale';
	} else {
		$reason = in_array( dox_pos_order_origin( $order ), array( 'web', 'otro' ), true ) ? 'web' : 'sale';
	}
	$GLOBALS['dox_pos_stock_order'] = array( 'reason' => $reason, 'ref_id' => (int) $order_id, 'note' => '' );
}

function dox_pos_stock_order_done() {
	unset( $GLOBALS['dox_pos_stock_order'] );
}

/* =====================================================================
 * La captura: antes y después de cada cambio
 * ===================================================================== */

// WooCommerce avisa antes y después de cada cambio. Ojo: en el aviso de antes el objeto ya puede
// llevar el valor nuevo (al guardar un producto lo lanza justo antes de escribir el meta), así que las
// existencias viejas se leen de lo que el objeto tenía cargado de la base (get_data), no de la propiedad.
add_action( 'woocommerce_product_before_set_stock', 'dox_pos_stock_remember' );
add_action( 'woocommerce_variation_before_set_stock', 'dox_pos_stock_remember' );
// Por si un WooCommerce viejo no avisa antes al guardar: se lee igual antes de escribir.
add_action( 'woocommerce_before_product_object_save', 'dox_pos_stock_remember_save' );
add_action( 'woocommerce_before_product_variation_object_save', 'dox_pos_stock_remember_save' );
add_action( 'woocommerce_product_set_stock', 'dox_pos_stock_changed' );
add_action( 'woocommerce_variation_set_stock', 'dox_pos_stock_changed' );

function dox_pos_stock_remember( $product ) {
	if ( $product instanceof WC_Product && $product->get_id() && ! array_key_exists( $product->get_id(), $GLOBALS['dox_pos_stock_before'] ?? array() ) ) {
		$data = $product->get_data(); // Lo cargado de la base, sin los cambios pendientes.
		$GLOBALS['dox_pos_stock_before'][ $product->get_id() ] = $data['stock_quantity'] ?? null;
	}
}

function dox_pos_stock_remember_save( $product ) {
	if ( ! $product instanceof WC_Product || ! $product->get_id() ) {
		return;
	}
	if ( ! array_key_exists( 'stock_quantity', $product->get_changes() ) ) {
		return;
	}
	if ( array_key_exists( $product->get_id(), $GLOBALS['dox_pos_stock_before'] ?? array() ) ) {
		return; // Ya lo apuntó el aviso de antes.
	}
	$data = $product->get_data(); // Lo cargado de la base, sin los cambios pendientes.
	$GLOBALS['dox_pos_stock_before'][ $product->get_id() ] = $data['stock_quantity'] ?? null;
}

/**
 * Las existencias cambiaron: se apunta la fila. Nunca lanza errores; el kardex no frena una venta.
 *
 * @param WC_Product $product Producto o variación, ya con las existencias nuevas.
 */
function dox_pos_stock_changed( $product ) {
	try {
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		$id = (int) $product->get_id();
		if ( ! $id ) {
			return;
		}
		if ( dox_pos_stock_quiet() ) { // Se están igualando las tallas de una bolsa, o moviendo tallas de sitio: no es un movimiento.
			unset( $GLOBALS['dox_pos_stock_before'][ $id ] );
			return;
		}
		if ( dox_pos_stock_lost( $id ) ) { // La base rechazó el cambio: no hubo movimiento.
			unset( $GLOBALS['dox_pos_stock_before'][ $id ] );
			return;
		}
		if ( $product->is_type( 'variation' ) && 'parent' === $product->get_manage_stock() ) {
			return; // Sale del total del producto: no tiene existencias propias que apuntar (las del producto se apuntan aparte).
		}
		$after    = $product->get_stock_quantity();
		$known    = array_key_exists( $id, $GLOBALS['dox_pos_stock_before'] ?? array() );
		$before   = $known ? $GLOBALS['dox_pos_stock_before'][ $id ] : null;
		$creating = false;
		unset( $GLOBALS['dox_pos_stock_before'][ $id ] );
		if ( ! $known || null === $before ) {
			// ¿Se acaba de crear en esta misma petición? Entonces antes había 0. Sin dato de antes y sin
			// ser nuevo, no se apunta (sería repetir un aviso ya apuntado); si es conocido pero nulo, es
			// un producto que no llevaba existencias y empieza a llevarlas: queda con "antes" en blanco.
			$post = get_post( $id );
			$born = $post ? (int) get_post_time( 'U', true, $post ) : 0;
			$ahora = isset( $_SERVER['REQUEST_TIME'] ) ? absint( wp_unslash( $_SERVER['REQUEST_TIME'] ) ) : time();
			if ( $born && $born >= $ahora - 60 ) {
				$before   = 0;
				$creating = true;
			} elseif ( ! $known ) {
				return;
			}
		}
		if ( null === $after ) {
			return; // Un producto que no lleva existencias (el padre de un variable, por ejemplo): nada que apuntar.
		}
		$b = null === $before ? null : (int) $before;
		$a = (int) $after;
		if ( $b === $a ) {
			return;
		}
		// En una tienda en varios idiomas cada ficha traducida lleva sus existencias, y lo que la tienda use
		// para igualarlas vuelve a avisar en la otra: el movimiento se apunta una vez, en la ficha principal.
		// Solo si de verdad las comparten (la principal está en el antes o en el después); si cada ficha lleva
		// las suyas, el movimiento es de la traducción y se apunta en ella, como siempre.
		$main = dox_pos_lang_main_id( $id );
		if ( $main !== $id ) {
			$other = wc_get_product( $main );
			$ms    = $other ? $other->get_stock_quantity() : null;
			if ( null !== $ms && ( (int) $ms === $b || (int) $ms === $a ) ) {
				$product = $other;
				$id      = $main;
			}
		}
		$key = $b . '>' . $a;
		if ( ( $GLOBALS['dox_pos_stock_last'][ $id ] ?? '' ) === $key ) {
			return; // El mismo cambio avisado dos veces (o por la otra traducción).
		}
		$GLOBALS['dox_pos_stock_last'][ $id ] = $key;
		$ctx  = dox_pos_stock_guess_context( $creating );
		$user = dox_pos_actor();
		// El costo por unidad en este momento: si el contexto trajo un valor explícito (incluyendo 0/null para "sin valor" en una baja), se respeta sin caer al costo del producto.
		$ctx_costs = is_array( $ctx['costs'] ?? null ) ? $ctx['costs'] : array();
		if ( array_key_exists( $id, $ctx_costs ) ) {
			$raw_u = $ctx_costs[ $id ];
			$unit  = null !== $raw_u && (float) $raw_u > 0 ? (float) $raw_u : null;
		} else {
			$unit = dox_pos_product_cost( $product );
		}
		global $wpdb;
		$wpdb->insert(
			dox_pos_stock_log_table(),
			array(
				'created_at'   => current_time( 'mysql' ),
				'product_id'   => $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : $id,
				'variation_id' => $product->is_type( 'variation' ) ? $id : 0,
				'sku'          => (string) $product->get_sku( 'edit' ),
				'name'         => dox_pos_item_name( $product ),
				'qty_before'   => $b,
				'qty_after'    => $a,
				'delta'        => (int) $a - (int) $b,
				'unit_cost'    => null === $unit ? null : round( (float) $unit, 2 ),
				'reason'       => $ctx['reason'],
				'ref_id'       => (int) $ctx['ref_id'],
				'user_id'      => (int) $user->ID,
				'user_name'    => $user->ID ? (string) $user->display_name : '',
				'note'         => mb_substr( (string) $ctx['note'], 0, 255 ),
			),
			array( '%s', '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%f', '%s', '%d', '%d', '%s', '%s' )
		);
		if ( $wpdb->insert_id && isset( $GLOBALS['dox_pos_stock_ctx']['ids'] ) ) {
			$GLOBALS['dox_pos_stock_ctx']['ids'][] = (int) $wpdb->insert_id;
		}
	} catch ( Throwable $e ) {
		// El kardex nunca frena una venta: el error queda en el registro de PHP y la venta sigue.
		error_log( 'Dox POS kardex: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
}

/**
 * El motivo cuando el plugin no lo dijo: el pedido que cambia de estado, y si no, de dónde viene la petición.
 *
 * @param bool $creating El producto se acaba de crear.
 * @return array{reason:string,ref_id:int,note:string}
 */
function dox_pos_stock_guess_context( $creating ) {
	$ctx = $GLOBALS['dox_pos_stock_ctx'] ?? null;
	if ( is_array( $ctx ) && ! empty( $ctx['reason'] ) ) {
		return $ctx;
	}
	$o = $GLOBALS['dox_pos_stock_order'] ?? null;
	if ( is_array( $o ) ) {
		return $o;
	}
	$note = $creating ? __( 'Newly created product', 'dox-pos' ) : '';
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		return array( 'reason' => 'cli', 'ref_id' => 0, 'note' => $note );
	}
	if ( wp_doing_ajax() ) {
		$action = sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo para saber de dónde viene.
		if ( 'woocommerce_do_ajax_product_import' === $action ) {
			return array( 'reason' => 'import', 'ref_id' => 0, 'note' => $note );
		}
		if ( 'woocommerce_refund_line_items' === $action ) {
			return array( 'reason' => 'refund', 'ref_id' => isset( $_REQUEST['order_id'] ) ? absint( wp_unslash( $_REQUEST['order_id'] ) ) : 0, 'note' => '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return array( 'reason' => 'api', 'ref_id' => 0, 'note' => $note );
	}
	if ( wp_doing_cron() || did_action( 'action_scheduler_before_execute' ) > did_action( 'action_scheduler_after_execute' ) ) {
		return array( 'reason' => 'other', 'ref_id' => 0, 'note' => __( 'Scheduled task', 'dox-pos' ) );
	}
	if ( is_admin() ) {
		return array( 'reason' => 'admin', 'ref_id' => 0, 'note' => $note );
	}
	return array( 'reason' => 'other', 'ref_id' => 0, 'note' => $note );
}

/**
 * El nombre completo de una variación o producto, para el kardex y las listas.
 * Vive aquí (siempre cargado) porque el kardex corre también en ventas web y webhooks.
 *
 * @param WC_Product $p Producto.
 * @return string
 */
function dox_pos_item_name( $p ) {
	if ( ! $p->is_type( 'variation' ) ) {
		return $p->get_name();
	}
	$parent = wc_get_product( $p->get_parent_id() );
	$v      = dox_pos_format_variation( $p ); // talla primero, después color, como en el buscador
	return ( $parent ? $parent->get_name() : $p->get_name() ) . ' · ' . $v['label'];
}

/* =====================================================================
 * Cómo se leen los motivos
 * ===================================================================== */

/**
 * El texto de un motivo: "Venta #123", "Entrada #4", "Editado en la caja".
 *
 * @param string $reason El código.
 * @param int    $ref    Pedido o entrada.
 * @return string
 */
function dox_pos_stock_reason_label( $reason, $ref = 0 ) {
	$n = (int) $ref ? ' #' . (int) $ref : '';
	switch ( $reason ) {
		case 'sale':
			// Con contexto: el mismo texto se usa en la caja como par singular/plural ("1 venta", "4 ventas").
			return _x( 'Sale', 'stock movement reason', 'dox-pos' ) . $n;
		case 'hold':
			return __( 'Layaway', 'dox-pos' ) . $n;
		case 'web':
			return __( 'Online order', 'dox-pos' ) . $n;
		case 'cancel':
			return __( 'Cancelled', 'dox-pos' ) . $n;
		case 'failed':
			return __( 'Payment failed', 'dox-pos' ) . $n;
		case 'release':
			return __( 'Layaway', 'dox-pos' ) . $n . ' ' . __( 'released', 'dox-pos' );
		case 'refund':
			return __( 'Refund', 'dox-pos' ) . $n;
		case 'entry':
			return __( 'Stock entry', 'dox-pos' ) . $n;
		case 'writeoff':
			return __( 'Written off', 'dox-pos' );
		case 'entry_undo':
			return __( 'Stock entry', 'dox-pos' ) . $n . ' ' . __( 'voided', 'dox-pos' );
		case 'create':
			return __( 'Created in the register', 'dox-pos' );
		case 'edit':
			return __( 'Edited in the register', 'dox-pos' );
		case 'trash':
			return __( 'Moved to trash', 'dox-pos' );
		case 'untrash':
			return __( 'Restored from trash', 'dox-pos' );
		case 'admin':
			return __( 'Changed in WooCommerce', 'dox-pos' );
		case 'import':
			return __( 'Import', 'dox-pos' );
		case 'api':
			return __( 'Via the API', 'dox-pos' );
		case 'cli':
			return __( 'Via the command line', 'dox-pos' );
		default:
			return __( 'Other', 'dox-pos' );
	}
}

/**
 * Los motivos agrupados como los filtra la pantalla.
 *
 * @return array<string,string[]>
 */
function dox_pos_stock_kinds() {
	return array(
		'ventas'    => array( 'sale', 'hold', 'web' ),
		'entradas'  => array( 'entry', 'entry_undo' ),
		'devueltos' => array( 'cancel', 'failed', 'release', 'refund' ),
		'bajas'     => array( 'writeoff' ),
		'ajustes'   => array( 'create', 'edit', 'trash', 'untrash', 'admin', 'import', 'api', 'cli', 'other' ),
	);
}

/**
 * Añade una nota al último movimiento de una talla (o del producto, si la talla hereda su total), apuntado hace
 * un momento: qué prenda real salió o volvió (includes/real-sizes.php).
 *
 * @param int    $variation_id La talla.
 * @param string $note         Lo que se añade.
 */
function dox_pos_stock_log_note_last( $variation_id, $note ) {
	$v = wc_get_product( (int) $variation_id );
	if ( ! $v || '' === (string) $note ) {
		return;
	}
	global $wpdb;
	$table = dox_pos_stock_log_table();
	$since = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 120 ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- created_at se guarda en hora local.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, note FROM {$table} WHERE ( variation_id = %d OR ( product_id = %d AND variation_id = 0 ) ) AND created_at >= %s ORDER BY id DESC LIMIT 1", (int) $variation_id, (int) $v->get_parent_id(), $since ) );
	if ( ! $row ) {
		return;
	}
	$wpdb->update( $table, array( 'note' => mb_substr( trim( $row->note . ' · ' . $note, ' ·' ), 0, 255 ) ), array( 'id' => (int) $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}
