<?php
/**
 * Entradas de mercancía: suman al inventario y quedan en su propia tabla.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function dox_pos_entries_table() {
	global $wpdb;
	return $wpdb->prefix . 'dox_pos_entries';
}

/**
 * Registra una entrada y suma las unidades.
 *
 * @param array $data lines [ [id, qty, cost] ], supplier, invoice, date, note, ref, force. El costo
 *                    (por unidad, lo que se pagó) es opcional y solo lo manda quien administra.
 * @return array|WP_Error La entrada, ya formateada.
 */
function dox_pos_create_entry( $data ) {
	global $wpdb;
	$invalid = dox_pos_rows_problem( $data, 'lines', array( 'id', 'qty', 'cost', 'real' ) );
	if ( $invalid ) {
		return $invalid;
	}
	foreach ( array( 'ref', 'supplier', 'invoice', 'note', 'date' ) as $k ) {
		if ( isset( $data[ $k ] ) && ! is_scalar( $data[ $k ] ) ) {
			return dox_pos_app_bad_value( $k );
		}
	}
	$ref      = sanitize_text_field( (string) ( $data['ref'] ?? '' ) );
	$ref_lock = '' !== $ref ? 'dox_pos_entry_ref_' . md5( $ref ) : '';
	if ( '' !== $ref_lock && ! (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $ref_lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return new WP_Error( 'dox_pos_ocupado', __( 'This stock entry is already being recorded. Wait a moment and check Inventory.', 'dox-pos' ) );
	}
	$pool_locks = array();
	try {
		// Si la misma entrada ya llegó (la cola sin señal reintenta), se devuelve la que existe.
		if ( '' !== $ref ) {
			$dup = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE ref = %s', dox_pos_entries_table(), $ref ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $dup ) {
				return dox_pos_get_entry( (int) $dup );
			}
		}
		// La misma factura desde dos teléfonos entraría doble. Si ya hay una entrada vigente con
		// ese número se avisa (cuándo, de quién, por quién, cuántas unidades) y solo entra si la
		// caja insiste con force, después de preguntar.
		$invoice = sanitize_text_field( $data['invoice'] ?? '' );
		if ( '' !== $invoice && empty( $data['force'] ) ) {
			$prev = dox_pos_entry_by_invoice( $invoice );
			if ( $prev ) {
				return new WP_Error(
					'dox_pos_factura_repetida',
					sprintf(
						/* translators: 1: invoice, 2: date and time, 3: from Supplier or empty, 4: by User or empty, 5: with N units */
						__( 'Invoice %1$s was already recorded on %2$s%3$s%4$s, %5$s.', 'dox-pos' ),
						$prev['invoice'],
						$prev['date'],
						/* translators: %s: supplier */
						$prev['supplier'] ? sprintf( __( ', from %s', 'dox-pos' ), $prev['supplier'] ) : '',
						/* translators: %s: who recorded it */
						$prev['user'] ? sprintf( __( ', by %s', 'dox-pos' ), $prev['user'] ) : '',
						/* translators: %d: units */
						sprintf( _n( 'with %d unit', 'with %d units', $prev['units'], 'dox-pos' ), $prev['units'] )
					),
					array( 'entry' => $prev )
				);
			}
		}
		$see      = dox_pos_can_see_costs(); // El costo de la compra solo lo manda quien administra; el rol Caja registra sin costos.
		$base_dec = max( 2, dox_pos_decimals( function_exists( 'dox_pos_base_currency' ) ? dox_pos_base_currency() : '' ) );
		$lines    = array();
		foreach ( (array) ( $data['lines'] ?? array() ) as $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$p   = wc_get_product( (int) ( $l['id'] ?? 0 ) );
			$qty = (int) ( $l['qty'] ?? 0 );
			if ( ! $p || $qty < 1 ) {
				continue;
			}
			// Antes de cualquier mensaje que diga su nombre.
			if ( dox_pos_product_hidden( $p ) ) {
				return new WP_Error( 'dox_pos_no_existe', __( 'That product does not exist.', 'dox-pos' ) );
			}
			$parent = $p->is_type( 'variation' ) ? wc_get_product( $p->get_parent_id() ) : $p;
			if ( 'trash' === $p->get_status() || ( $parent && 'trash' === $parent->get_status() ) ) {
				return new WP_Error( 'dox_pos_papelera', __( 'That product is in the trash. Restore it first.', 'dox-pos' ) );
			}
			// Sin control de existencias no hay a qué sumar: la entrada quedaría apuntada sin mover nada.
			if ( ! $p->managing_stock() ) {
				return new WP_Error( 'dox_pos_sin_control', sprintf( /* translators: %s: product */ __( '%s does not track stock: turn it on in the product first.', 'dox-pos' ), dox_pos_item_name( $p ) ) );
			}
			$cost = $see && isset( $l['cost'] ) && '' !== $l['cost'] ? dox_pos_parse_money( $l['cost'] ) : null;
			$cost = null === $cost || $cost <= 0 ? null : round( $cost, $base_dec );
			// Con qué etiqueta llegó, si la talla está en un grupo que lleva prendas por talla real (includes/real-sizes.php).
			$lines[] = array( 'product' => $p, 'qty' => $qty, 'cost' => $cost, 'real' => dox_pos_real_entry_target( $p, (int) ( $l['real'] ?? 0 ) ) );
		}
		if ( ! $lines ) {
			return new WP_Error( 'dox_pos_sin_lineas', __( 'There is nothing to record.', 'dox-pos' ) );
		}
		// La fecha de la factura, si viene, tiene que existir (el 31 de febrero no entra).
		$date = (string) ( $data['date'] ?? '' );
		if ( '' !== $date ) {
			if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $dm ) || ! checkdate( (int) $dm[2], (int) $dm[3], (int) $dm[1] ) ) {
				return new WP_Error( 'dox_pos_fecha', __( 'That date does not exist.', 'dox-pos' ) );
			}
		}
		// Candado de bolsas/padres compartidos antes de iniciar la transacción para serializar con ventas simultáneas.
		$pool_locks = function_exists( 'dox_pos_pool_lock_names' ) ? dox_pos_pool_lock_names( array_column( $lines, 'product' ) ) : array();
		if ( $pool_locks && ! dox_pos_pool_lock_acquire( $pool_locks, 10 ) ) {
			$pool_locks = array();
			return new WP_Error( 'dox_pos_ocupado', __( 'That stock is being updated on another device. Try again in a moment.', 'dox-pos' ) );
		}
		// Un choque con otra petición en cualquier tabla puede hacer que la base deshaga la transacción entera: se empieza de nuevo.
		$start = microtime( true );
		for ( $try = 1; ; $try++ ) {
			$entry = dox_pos_entry_write( $lines, $data, $invoice, $date, $ref, $base_dec );
			if ( null !== $entry ) {
				return $entry;
			}
			if ( $try >= 3 || microtime( true ) - $start >= 10 ) {
				return new WP_Error( 'dox_pos_no_guardada', __( 'The stock entry could not be saved. Nothing was changed.', 'dox-pos' ) );
			}
			usleep( wp_rand( 20000, 60000 ) * $try );
		}
	} finally {
		if ( $pool_locks ) {
			dox_pos_pool_lock_release( $pool_locks );
		}
		if ( '' !== $ref_lock ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $ref_lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}
}

/**
 * Un intento de guardar una entrada, con los candados puestos: suma las unidades y apunta la fila, o no deja nada.
 *
 * @param array  $lines    Las líneas ya revisadas: product, qty, cost, real.
 * @param array  $data     Lo que mandó la caja (dox_pos_create_entry).
 * @param string $invoice  La factura, ya limpia.
 * @param string $date     Su fecha, o ''.
 * @param string $ref      La referencia del envío, o ''.
 * @param int    $base_dec Los decimales del costo.
 * @return array|WP_Error|null La entrada. Null si la base deshizo la transacción y se puede repetir.
 */
function dox_pos_entry_write( $lines, $data, $invoice, $date, $ref, $base_dec ) {
	global $wpdb;
	$saved = array();
	$units = 0;
	$total = 0.0; // Lo que costó la mercancía que trae costo.
	$ctx   = dox_pos_stock_context( 'entry', 0, trim( sanitize_text_field( $data['supplier'] ?? '' ) . ' ' . $invoice ), array() ); // El kardex: "Entrada #N" (el costo se fija por línea justo antes de mover el stock).
	// Las unidades y la fila de la entrada van en una sola transacción: si la fila no se guarda, las unidades vuelven.
	wc_transaction_query( 'start' );
	// Si la base rechaza un cambio o deshace la transacción, no se guarda nada (includes/stock-retry.php).
	$GLOBALS['dox_pos_stock_tx'] = array( 'lost' => false, 'own' => dox_pos_db_in_transaction() );
	$entry_id                    = 0;
	$changed                     = array();
	add_filter( 'query', 'dox_pos_stock_tx_guard', PHP_INT_MAX );
	try {
		foreach ( $lines as $idx => $l ) {
			// Recargamos el producto fresco en cada línea: si dos tallas comparten bolsa o padre en la misma entrada,
			// la segunda debe leer el stock ya actualizado por la primera (evita qty_before/delta falsos en el kardex).
			$pid = (int) $l['product']->get_id();
			clean_post_cache( $pid );
			if ( $l['product']->is_type( 'variation' ) && $l['product']->get_parent_id() ) {
				clean_post_cache( (int) $l['product']->get_parent_id() );
			}
			dox_pos_pool_forget();
			$p                        = wc_get_product( $pid ) ?: $l['product'];
			$lines[ $idx ]['product'] = $p;
			$before                   = $p->managing_stock() ? (int) $p->get_stock_quantity() : null;
			$was                      = dox_pos_product_cost( $p ); // El costo que tenía antes de promediar, para el registro.
			// Propagamos el costo de esta línea al id de la variación, al gestor de stock (padre compartido) y al id principal del idioma.
			$managed = (int) $p->get_stock_managed_by_id();
			$main_id = function_exists( 'dox_pos_lang_main_id' ) ? (int) dox_pos_lang_main_id( $managed ) : $managed;
			if ( isset( $GLOBALS['dox_pos_stock_ctx'] ) && is_array( $GLOBALS['dox_pos_stock_ctx'] ) ) {
				if ( null !== $l['cost'] ) {
					$GLOBALS['dox_pos_stock_ctx']['costs'][ $pid ]     = $l['cost'];
					$GLOBALS['dox_pos_stock_ctx']['costs'][ $managed ] = $l['cost'];
					$GLOBALS['dox_pos_stock_ctx']['costs'][ $main_id ] = $l['cost'];
				} else {
					unset( $GLOBALS['dox_pos_stock_ctx']['costs'][ $pid ], $GLOBALS['dox_pos_stock_ctx']['costs'][ $managed ], $GLOBALS['dox_pos_stock_ctx']['costs'][ $main_id ] );
				}
			}
			$after = wc_update_product_stock( $p, $l['qty'], 'increase' );
			if ( $GLOBALS['dox_pos_stock_tx']['lost'] ) {
				break; // Tras un interbloqueo ya no hay transacción: nada más se escribe.
			}
			if ( $l['real'] && dox_pos_real_adjust( $l['real'], $l['qty'] ) ) {
				$note_pid = function_exists( 'dox_pos_lang_main_id' ) ? (int) dox_pos_lang_main_id( (int) $p->get_id() ) : (int) $p->get_id();
				/* translators: %s: actual size of the pieces that arrived */
				dox_pos_stock_log_note_last( $note_pid, sprintf( __( 'Piece: %s', 'dox-pos' ), dox_pos_real_size_label( wc_get_product( $l['real'] ) ) ) );
			} else {
				$l['real'] = 0; // Grupo sin repartir: no se apunta etiqueta (al anular no hay qué restar).
			}
			$saved[] = array(
				'id'          => $p->get_id(),
				'sku'         => $p->get_sku( 'edit' ),
				'name'        => dox_pos_item_name( $p ),
				'qty'         => $l['qty'],
				'before'      => $before,
				'after'       => null === $after ? null : (int) $after,
				'cost'        => $l['cost'],
				'cost_before' => $was,
				'real'        => $l['real'], // La talla real a la que sumó (0: ninguna).
			);
			$units += $l['qty'];
			if ( null !== $l['cost'] ) {
				$total += $l['qty'] * $l['cost'];
			}
		}
		// Con las unidades ya sumadas, el costo promedio de cada producto que trajo costo.
		$changed = $GLOBALS['dox_pos_stock_tx']['lost'] ? array() : dox_pos_costs_after_entry( $lines );
		$ok      = ! $GLOBALS['dox_pos_stock_tx']['lost'] && $wpdb->insert(
			dox_pos_entries_table(),
			array(
				'created_at' => current_time( 'mysql' ),
				'user_id'    => dox_pos_actor_id(),
				'supplier'   => sanitize_text_field( $data['supplier'] ?? '' ),
				'invoice'    => $invoice,
				'entry_date' => '' !== $date ? $date : null,
				'note'       => sanitize_textarea_field( $data['note'] ?? '' ),
				'items'      => wp_json_encode( $saved ),
				'units'      => $units,
				'cost'       => $total > 0 ? round( $total, $base_dec ) : null,
				'status'     => 'ok',
				'ref'        => '' !== $ref ? $ref : null,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%f', '%s', '%s' )
		);
		$entry_id = $ok ? (int) $wpdb->insert_id : 0;
	} catch ( Throwable $e ) {
		if ( ! $GLOBALS['dox_pos_stock_tx']['lost'] ) {
			throw $e;
		}
		$entry_id = 0; // Algo no pudo guardar lo suyo porque ya no había transacción: se deshace igual.
	} finally {
		remove_filter( 'query', 'dox_pos_stock_tx_guard', PHP_INT_MAX );
		$tx = $GLOBALS['dox_pos_stock_tx'];
		unset( $GLOBALS['dox_pos_stock_tx'] );
	}
	if ( ! $entry_id ) {
		$undone = $tx['own'] && ! dox_pos_db_in_transaction(); // La deshizo la base: vale la pena repetirla.
		wc_transaction_query( 'rollback' );
		dox_pos_stock_context_end( $ctx );
		$touched = dox_pos_entry_forget( $lines ); // Lo que se leyó de la base durante la transacción ya no vale.
		if ( $undone ) {
			return null;
		}
		if ( $tx['lost'] ) {
			dox_pos_stock_recheck_status( $touched );
		}
		return new WP_Error( 'dox_pos_no_guardada', __( 'The stock entry could not be saved. Nothing was changed.', 'dox-pos' ) );
	}
	wc_transaction_query( 'commit' );
	dox_pos_stock_log_set_ref( dox_pos_stock_context_end( $ctx ), $entry_id );
	$entry                 = dox_pos_get_entry( $entry_id );
	$entry['cost_changes'] = $changed; // Los productos cuyo costo promedio cambió con esta compra.
	return $entry;
}

/**
 * Olvida lo recordado de todo lo que pudo mover una entrada: cada línea, quien lleva sus existencias, su producto y
 * las demás tallas de su bolsa.
 *
 * @param array $lines Las líneas de la entrada, con su producto.
 * @return int[] Los ids, primero las tallas y después los productos.
 */
function dox_pos_entry_forget( $lines ) {
	unset( $GLOBALS['dox_pos_stock_last'], $GLOBALS['dox_pos_stock_before'] ); // Lo que apuntó el kardex se deshizo: al repetir la entrada se apunta otra vez.
	dox_pos_pool_forget();
	if ( function_exists( 'dox_pos_real_forget' ) ) {
		dox_pos_real_forget();
	}
	$ids     = array();
	$parents = array();
	foreach ( $lines as $l ) {
		$p     = $l['product'];
		$ids[] = (int) $p->get_id();
		if ( ! empty( $l['real'] ) ) {
			$ids[] = (int) $l['real'];
		}
		if ( $p->is_type( 'variation' ) ) {
			$parents[] = (int) $p->get_parent_id(); // El que lleva las existencias, si la talla no lleva las suyas.
			$pool      = dox_pos_pool_key( $p );
			if ( '' !== $pool ) {
				$ids = array_merge( $ids, dox_pos_pool_members( $p->get_parent_id(), $pool ) );
			}
		}
	}
	$ids = array_values( array_unique( array_filter( array_merge( $ids, $parents ) ) ) );
	foreach ( $ids as $id ) {
		clean_post_cache( $id );
		wc_delete_product_transients( $id );
	}
	return $ids;
}

/**
 * Anula una entrada: resta lo que sumó.
 *
 * @param int $id ID de la entrada.
 * @return array|WP_Error
 */
function dox_pos_cancel_entry( $id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', dox_pos_entries_table(), $id ), ARRAY_A );
	if ( ! $row ) {
		return new WP_Error( 'dox_pos_no_existe', __( 'That stock entry does not exist.', 'dox-pos' ) );
	}
	if ( 'ok' !== $row['status'] ) {
		return new WP_Error( 'dox_pos_ya_anulada', __( 'That stock entry was already voided.', 'dox-pos' ) );
	}
	// Quien solo vende deshace lo suyo de hoy (se equivocó al registrar); una entrada de otro día o de otra persona la anula quien administra.
	if ( ! dox_pos_actor_can( 'manage_woocommerce' ) && ( dox_pos_actor_id() !== (int) $row['user_id'] || current_time( 'Y-m-d' ) !== substr( (string) $row['created_at'], 0, 10 ) ) ) {
		return new WP_Error( 'dox_pos_permiso', __( 'Only administrators and shop managers can void an entry from another day or from another person.', 'dox-pos' ) );
	}
	$items      = (array) json_decode( (string) $row['items'], true );
	$is_demo    = dox_pos_is_demo_ref( $row['ref'] ?? '' );
	$cost_plan  = array();
	$pool_locks = array();
	if ( ! $is_demo ) {
		$prods = array();
		foreach ( $items as $l ) {
			$p = wc_get_product( (int) ( $l['id'] ?? 0 ) );
			if ( $p ) {
				$prods[] = $p;
			}
		}
		$pool_locks = function_exists( 'dox_pos_pool_lock_names' ) ? dox_pos_pool_lock_names( $prods ) : array();
		if ( $pool_locks && ! dox_pos_pool_lock_acquire( $pool_locks, 10 ) ) {
			return new WP_Error( 'dox_pos_ocupado', __( 'That stock is being updated on another device. Try again in a moment.', 'dox-pos' ) );
		}
	}
	try {
		if ( ! $is_demo ) {
			dox_pos_pool_forget();
			if ( function_exists( 'dox_pos_real_forget' ) ) {
				dox_pos_real_forget();
			}
			// Comprobamos antes de anular que el inventario actual alcanza para revertir toda la entrada
			// (evita existencias negativas y descuadres en bolsas con tallas reales cuando ya se vendió parte del lote).
			$need = array();
			foreach ( $items as $l ) {
				$qty = (int) ( $l['qty'] ?? 0 );
				if ( $qty < 1 ) {
					continue;
				}
				$pid = (int) ( $l['id'] ?? 0 );
				clean_post_cache( $pid );
				$p = wc_get_product( $pid );
				if ( ! $p || ! $p->managing_stock() ) {
					continue;
				}
				$pool = dox_pos_pool_key( $p );
				if ( '' !== $pool ) {
					$hk   = 'pool:' . (int) $p->get_parent_id() . ':' . $pool;
					$have = dox_pos_pool_stock( (int) $p->get_parent_id(), $pool );
					$name = dox_pos_pool_title( $p );
				} else {
					$hid = (int) $p->get_stock_managed_by_id();
					clean_post_cache( $hid );
					$holder = $hid === (int) $p->get_id() ? $p : wc_get_product( $hid );
					$hk     = 'prod:' . $hid;
					$have   = $holder ? (int) $holder->get_stock_quantity() : 0;
					$name   = $holder ? dox_pos_item_name( $holder ) : dox_pos_item_name( $p );
				}
				if ( ! isset( $need[ $hk ] ) ) {
					$need[ $hk ] = array( 'qty' => 0, 'have' => $have, 'name' => $name );
				}
				$need[ $hk ]['qty'] += $qty;
				$need[ $hk ]['hidden'] = ! empty( $need[ $hk ]['hidden'] ) || dox_pos_product_hidden( $p );
			}
			foreach ( $need as $g ) {
				if ( $g['have'] < $g['qty'] ) {
					if ( $g['hidden'] ) {
						return new WP_Error( 'dox_pos_stock_insuficiente', __( 'This entry cannot be voided: some units were already sold or moved.', 'dox-pos' ) );
					}
					/* translators: 1: product, 2: current stock, 3: units added by the entry */
					return new WP_Error( 'dox_pos_stock_insuficiente', sprintf( __( 'This entry cannot be voided: %1$s now has %2$d in stock and the entry added %3$d (some units were already sold or moved).', 'dox-pos' ), $g['name'], max( 0, $g['have'] ), $g['qty'] ) );
				}
			}
			// Calculamos el costo promedio a restaurar ANTES de restar existencias.
			$cost_plan = function_exists( 'dox_pos_costs_undo_entry_plan' ) ? dox_pos_costs_undo_entry_plan( $items ) : array();
		}
		// Marcado atómico antes de descontar inventario: dos clics simultáneos no pueden restar dos veces.
		$changed = $wpdb->update( dox_pos_entries_table(), array( 'status' => 'anulada' ), array( 'id' => $id, 'status' => 'ok' ), array( '%s' ), array( '%d', '%s' ) );
		if ( ! $changed ) {
			return new WP_Error( 'dox_pos_ya_anulada', __( 'That stock entry was already voided.', 'dox-pos' ) );
		}
		// Una entrada de demostración (las crea Dox POS Pro) nunca sumó nada, así que tampoco resta.
		if ( ! $is_demo ) {
			$ctx = dox_pos_stock_context( 'entry_undo', $id );
			try {
				foreach ( $items as $l ) {
					$pid = (int) ( $l['id'] ?? 0 );
					clean_post_cache( $pid );
					dox_pos_pool_forget();
					if ( function_exists( 'dox_pos_real_forget' ) ) {
						dox_pos_real_forget();
					}
					$p   = wc_get_product( $pid );
					$qty = (int) ( $l['qty'] ?? 0 );
					if ( $p && $qty > 0 ) {
						wc_update_product_stock( $p, $qty, 'decrease' );
						if ( ! empty( $l['real'] ) && dox_pos_real_split( $p ) ) {
							$rid = (int) $l['real'];
							clean_post_cache( $rid );
							$r    = wc_get_product( $rid );
							$have = $r ? max( 0, (int) dox_pos_real_qty_raw( $r ) ) : 0;
							$take = min( $have, $qty );
							if ( $take > 0 ) {
								dox_pos_real_adjust( $rid, -$take );
							}
							$rem = $qty - $take;
							// Si parte de esa etiqueta ya se vendió pero quedan piezas de otras etiquetas en la misma bolsa
							// (incluso más allá de real_near), descontamos el resto para no dejar la bolsa en mismatch.
							if ( $rem > 0 ) {
								$alt_plan = function_exists( 'dox_pos_real_writeoff_plan' ) ? dox_pos_real_writeoff_plan( $p, $rem, 0 ) : dox_pos_real_plan( $p, $rem, 0 );
								foreach ( $alt_plan as $alt_id => $alt_n ) {
									dox_pos_real_adjust( (int) $alt_id, -(int) $alt_n );
								}
							}
						}
					}
				}
			} finally {
				dox_pos_stock_context_end( $ctx );
			}
			if ( $cost_plan && function_exists( 'dox_pos_costs_undo_entry_apply' ) ) {
				dox_pos_costs_undo_entry_apply( $cost_plan );
			}
		}
		return dox_pos_get_entry( $id );
	} finally {
		if ( $pool_locks ) {
			dox_pos_pool_lock_release( $pool_locks );
		}
	}
}

function dox_pos_get_entry( $id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', dox_pos_entries_table(), $id ), ARRAY_A );
	return $row ? dox_pos_format_entry( $row ) : null;
}

/**
 * La última entrada vigente (no anulada) con esa factura o remisión, si la hay.
 * Sin distinguir mayúsculas: "f-1023" y "F-1023" son la misma.
 *
 * @param string $invoice Número tal como se escribió.
 * @return array|null Formateada.
 */
function dox_pos_entry_by_invoice( $invoice ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'ok' AND LOWER( invoice ) = LOWER( %s ) ORDER BY id DESC LIMIT 1", dox_pos_entries_table(), trim( (string) $invoice ) ), ARRAY_A );
	return $row ? dox_pos_format_entry( $row ) : null;
}

/**
 * Las últimas entradas.
 *
 * @param int $limit Cuántas.
 * @return array
 */
function dox_pos_list_entries( $limit = 40 ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', dox_pos_entries_table(), $limit ), ARRAY_A );
	return array_map( 'dox_pos_format_entry', $rows ?: array() );
}

/**
 * La foto y el producto padre de una lista de tallas o productos, resuelto de una vez para toda
 * la lista: tres consultas en vez de una por línea, que con cuarenta entradas serían cientos.
 *
 * @param int[] $ids Productos o variaciones.
 * @return array<int,array{pid:int,image:string,status:string,parent_status:string}>
 */
function dox_pos_items_media( $ids ) {
	global $wpdb;
	$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
	$out = array();
	if ( ! $ids ) {
		return $out;
	}
	$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_parent, p.post_status, par.post_status AS parent_status, pm.meta_value AS thumb, pp.meta_value AS parent_thumb FROM {$wpdb->posts} p LEFT JOIN {$wpdb->posts} par ON par.ID = p.post_parent LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_thumbnail_id' LEFT JOIN {$wpdb->postmeta} pp ON pp.post_id = p.post_parent AND pp.meta_key = '_thumbnail_id' WHERE p.ID IN ({$marks})", ...$ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- El sniff no ve los marcadores dentro de la variable ni cuenta los argumentos desempaquetados.
	$thumbs = array();
	foreach ( (array) $rows as $r ) {
		$t = (int) ( $r['thumb'] ? $r['thumb'] : $r['parent_thumb'] );
		$out[ (int) $r['ID'] ] = array( 'pid' => (int) $r['post_parent'] ? (int) $r['post_parent'] : (int) $r['ID'], 'thumb' => $t, 'image' => '', 'status' => (string) $r['post_status'], 'parent_status' => (int) $r['post_parent'] ? (string) $r['parent_status'] : 'publish' );
		if ( $t ) {
			$thumbs[] = $t;
		}
	}
	if ( $thumbs ) {
		_prime_post_caches( array_values( array_unique( $thumbs ) ), false, true ); // Las fotos y sus tamaños, de una vez.
		foreach ( $out as $id => $d ) {
			if ( $d['thumb'] ) {
				$url = wp_get_attachment_image_url( $d['thumb'], 'woocommerce_thumbnail' );
				$out[ $id ]['image'] = $url ? $url : '';
			}
			unset( $out[ $id ]['thumb'] );
		}
	}
	return $out;
}

function dox_pos_format_entry( $row ) {
	$lines = dox_pos_entry_lines( (array) json_decode( $row['items'], true ) );
	$user  = $row['user_id'] ? get_userdata( (int) $row['user_id'] ) : null;
	return array(
		'id'       => (int) $row['id'],
		'date'     => mysql2date( 'd/m H:i', $row['created_at'] ),
		'day'      => $row['entry_date'] ? mysql2date( 'd/m/Y', $row['entry_date'] ) : '',
		'supplier' => $row['supplier'],
		'invoice'  => $row['invoice'],
		'note'     => $row['note'],
		'units'    => (int) $row['units'],
		'cost'     => dox_pos_can_see_costs() && isset( $row['cost'] ) && null !== $row['cost'] && '' !== $row['cost'] ? (float) $row['cost'] : null, // Lo que costó la mercancía, si se apuntó.
		'status'   => $row['status'],
		'user'     => $user ? $user->display_name : '',
		'items'    => implode( ' + ', array_map( fn( $l ) => $l['name'] . ' ×' . $l['qty'], $lines ) ),
		// Y las mismas líneas una por una, con su foto y su ficha, para poder tocarlas en la caja.
		'lines'    => $lines,
	);
}

/**
 * Las líneas de una entrada tal como las pinta la caja. Si un producto se ocultó, la entrada se sigue leyendo,
 * pero a quien no puede verlo no se le dice cuál era (dox_pos_status_hidden).
 *
 * @param array $lines Lo guardado en la entrada.
 * @return array
 */
function dox_pos_entry_lines( $lines ) {
	$media = dox_pos_items_media( wp_list_pluck( (array) $lines, 'id' ) );
	$out   = array();
	foreach ( (array) $lines as $l ) {
		$id    = (int) ( $l['id'] ?? 0 );
		$m     = $media[ $id ] ?? array( 'pid' => $id, 'image' => '' );
		// Uno borrado del todo no sale en la consulta: queda lo que se apuntó.
		if ( isset( $m['status'] ) && dox_pos_status_hidden( $m['status'], $m['parent_status'] ) ) {
			$l = array( 'name' => __( 'Unpublished product', 'dox-pos' ), 'qty' => $l['qty'] ?? 0 );
			$m = array( 'pid' => $m['pid'], 'image' => '' );
		}
		$out[] = array(
			'id'    => $id,
			'pid'   => (int) $m['pid'],
			'name'  => (string) ( $l['name'] ?? '' ),
			'sku'   => (string) ( $l['sku'] ?? '' ),
			'qty'   => (int) ( $l['qty'] ?? 0 ),
			'image' => (string) $m['image'],
		);
	}
	return $out;
}

/**
 * Datos de etiquetas de código de barras (por variación o producto simple) para una entrada de mercancía.
 * Usa el precio vigente en la moneda activa y la referencia propia de cada variación (o la del padre si no tiene).
 *
 * @param int $id ID de la entrada.
 * @return array|WP_Error
 */
function dox_pos_entry_labels( $id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status, items FROM %i WHERE id = %d', dox_pos_entries_table(), (int) $id ), ARRAY_A );
	if ( ! $row ) {
		return new WP_Error( 'dox_pos_no_existe', __( 'That stock entry does not exist.', 'dox-pos' ), array( 'status' => 404 ) );
	}
	if ( 'ok' !== $row['status'] ) {
		return new WP_Error( 'dox_pos_ya_anulada', __( 'That stock entry was voided.', 'dox-pos' ), array( 'status' => 400 ) );
	}
	$lines = (array) json_decode( (string) $row['items'], true );
	$items = array();
	foreach ( $lines as $l ) {
		if ( ! is_array( $l ) ) {
			continue;
		}
		$vid = (int) ( $l['id'] ?? 0 );
		$qty = max( 1, (int) ( $l['qty'] ?? 0 ) );
		if ( ! $vid ) {
			continue;
		}
		if ( isset( $items[ $vid ] ) ) {
			$items[ $vid ]['qty'] += $qty;
			continue;
		}
		$p = wc_get_product( $vid );
		if ( ! $p || 'trash' === $p->get_status() || dox_pos_product_hidden( $p ) ) {
			continue;
		}
		if ( $p->is_type( 'variation' ) ) {
			$parent = wc_get_product( $p->get_parent_id() );
			if ( ! $parent || 'trash' === $parent->get_status() ) {
				continue;
			}
			$fv            = dox_pos_format_variation( $p, false, $parent );
			$items[ $vid ] = array(
				'id'         => $vid,
				'pid'        => (int) $parent->get_id(),
				'name'       => $parent->get_name(),
				'variant'    => (string) $fv['label'],
				'sku'        => (string) $fv['sku'],
				'parent_sku' => (string) $parent->get_sku( 'edit' ),
				'price'      => (float) $fv['price'],
				'stock'      => null === $fv['stock'] ? 0 : max( 0, (int) $fv['stock'] ),
				'qty'        => $qty,
			);
		} else {
			$sku           = (string) $p->get_sku( 'edit' );
			$items[ $vid ] = array(
				'id'         => $vid,
				'pid'        => $vid,
				'name'       => $p->get_name(),
				'variant'    => '',
				'sku'        => $sku,
				'parent_sku' => $sku,
				'price'      => dox_pos_product_price( $p, 'list' ),
				'stock'      => $p->managing_stock() ? max( 0, (int) $p->get_stock_quantity() ) : 0,
				'qty'        => $qty,
			);
		}
	}
	return array(
		'entry_id' => (int) $row['id'],
		'items'    => array_values( $items ),
	);
}
