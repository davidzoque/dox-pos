<?php
/**
 * Avisos de venta (el "cachín") en los teléfonos conectados. La tienda no habla con Apple ni con Google ni ve el
 * token de ningún teléfono: le pide a api.doxstudio.com que avise a los teléfonos que dice por su uuid (el id
 * público de la llave), con el número del pedido, el importe y la moneda. Nada de datos del cliente.
 *
 * Existe solo con la conexión de teléfonos encendida (includes/app.php) y no llama a nadie ni escribe en la cola
 * mientras ninguna persona haya encendido los avisos en su teléfono. El cambio de estado solo se apunta; la cola se
 * escribe y se envía al terminar la petición, después de responder: una venta nunca espera ni falla por un aviso.
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const DOX_POS_PUSH_DB       = '1';
const DOX_POS_PUSH_SEND     = 'dox_pos_push_send'; // La tarea de Action Scheduler que reintenta.
const DOX_POS_PUSH_FRESH    = HOUR_IN_SECONDS;     // Un pago más viejo que esto ya no es noticia.
const DOX_POS_PUSH_LIFE     = DAY_IN_SECONDS;      // Un aviso que no salió en este tiempo se descarta.
const DOX_POS_PUSH_CAP      = 5;                   // Avisos de pedidos sin pagar (los crea cualquiera desde la web)...
const DOX_POS_PUSH_WINDOW   = 10 * MINUTE_IN_SECONDS; // ...cada este rato.

/**
 * La dirección del intermediario. La constante solo sirve para probar en local.
 *
 * @return string
 */
function dox_pos_push_relay() {
	return untrailingslashit( defined( 'DOX_POS_PUSH_RELAY' ) ? DOX_POS_PUSH_RELAY : 'https://api.doxstudio.com/wp-json/dox-push/v1' );
}

/**
 * La dirección de la tienda como la conoce el intermediario. El ajuste y no home_url(): un plugin de idiomas la
 * cambia según la visita.
 *
 * @return string
 */
function dox_pos_push_home() {
	return untrailingslashit( (string) get_option( 'home' ) );
}

/**
 * Apunta un fallo en el registro. Nunca con secretos, boletos ni llaves.
 *
 * @param string $text Qué pasó.
 */
function dox_pos_push_log( $text ) {
	error_log( 'Dox POS push: ' . $text ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
}

/**
 * Las opciones que se miran en cada petición van en autoload y se leen de ahí, sin consultas aunque no existan.
 *
 * @param string $name dox_pos_push_on (hay algún teléfono con avisos) o dox_pos_push_next (cuándo toca reintentar).
 * @return int
 */
function dox_pos_push_flag( $name ) {
	$all = wp_load_alloptions();
	return (int) ( $all[ $name ] ?? 0 );
}

function dox_pos_push_devices_table() {
	global $wpdb;
	return $wpdb->prefix . 'dox_pos_push_devices';
}

function dox_pos_push_queue_table() {
	global $wpdb;
	return $wpdb->prefix . 'dox_pos_push_queue';
}

/**
 * Las tablas se crean la primera vez que un teléfono pide los avisos: una tienda que no los usa no las tiene.
 *
 * @return bool Quedaron hechas.
 */
function dox_pos_push_install() {
	global $wpdb;
	if ( DOX_POS_PUSH_DB === (string) get_option( 'dox_pos_push_db', '0' ) ) {
		return true;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();
	$devices = dox_pos_push_devices_table();
	$queue   = dox_pos_push_queue_table();
	dbDelta(
		"CREATE TABLE {$devices} (
			app_uuid char(36) NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			scope varchar(20) NOT NULL DEFAULT 'all',
			min_amount decimal(15,2) NOT NULL DEFAULT 0,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (app_uuid)
		) {$charset};"
	);
	dbDelta(
		"CREATE TABLE {$queue} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_id varchar(100) NOT NULL,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			type varchar(20) NOT NULL,
			capped tinyint(1) NOT NULL DEFAULT 0,
			device char(36) NOT NULL DEFAULT '',
			attempts int(11) NOT NULL DEFAULT 0,
			next_at bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at bigint(20) unsigned NOT NULL DEFAULT 0,
			sent_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY event_id (event_id),
			KEY pending (sent_at,next_at)
		) {$charset};"
	);
	foreach ( array( $devices, $queue ) as $table ) {
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return false;
		}
	}
	update_option( 'dox_pos_push_db', DOX_POS_PUSH_DB, false );
	return true;
}

/* ------------------------------------------------ Quién puede recibirlos */

/**
 * ¿Le tocan avisos a esta persona? Con la caja y los pedidos: el cajero de mostrador no.
 *
 * @param WP_User $user La persona.
 * @return bool
 */
function dox_pos_push_allowed( $user ) {
	return $user instanceof WP_User && user_can( $user, DOX_POS_CAP ) && ! dox_pos_is_counter_only( $user );
}

/**
 * Cómo está hoy la llave de un teléfono: 'ok', 'paused' (hoy no entra, pero puede volver) o 'gone' (ya no vuelve).
 *
 * @param string $uuid El teléfono.
 * @return string
 */
function dox_pos_push_key_state( $uuid ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', dox_pos_app_phones_table(), $uuid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $wpdb->last_error ) {
		return 'paused'; // Un fallo de la base no borra nada.
	}
	if ( ! $row || null !== $row['revoked_at'] || get_current_blog_id() !== (int) $row['blog_id'] || ( $row['last_used_at'] ?? $row['created_at'] ) < dox_pos_app_idle_cutoff() ) {
		return 'gone';
	}
	$user = get_userdata( (int) $row['user_id'] );
	if ( ! $user || ! hash_equals( $row['pass_mark'], dox_pos_app_pass_mark( $user ) ) || ! user_can( $user, DOX_POS_CAP ) ) {
		return $wpdb->last_error ? 'paused' : 'gone';
	}
	$ok = dox_pos_push_allowed( $user )
		&& ( ! is_multisite() || is_user_member_of_blog( $user->ID ) )
		&& dox_pos_app_maker_ok( $row, $user )
		&& dox_pos_app_access( $user, $uuid );
	return $ok ? 'ok' : 'paused';
}

/**
 * ¿Tiene este teléfono los avisos encendidos?
 *
 * @param string $uuid El teléfono.
 * @return bool
 */
function dox_pos_push_is_on( $uuid ) {
	global $wpdb;
	if ( '' === $uuid || DOX_POS_PUSH_DB !== (string) get_option( 'dox_pos_push_db', '0' ) ) {
		return false;
	}
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE app_uuid = %s AND enabled = 1', dox_pos_push_devices_table(), $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Apunta si queda algún teléfono con avisos. Sin ninguno, lo pendiente de avisar ya no tiene a quién.
 */
function dox_pos_push_recount() {
	global $wpdb;
	$on = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE enabled = 1', dox_pos_push_devices_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	update_option( 'dox_pos_push_on', $on ? 1 : 0, true );
	if ( ! $on ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE type <> 'drop'", dox_pos_push_queue_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

/**
 * Deja de avisar a un teléfono. Con $tell, el intermediario borra además su token: queda en la cola y sale después de
 * responder.
 *
 * @param string $uuid El teléfono.
 * @param bool   $tell Falso cuando fue el intermediario quien dijo que no lo conoce.
 */
function dox_pos_push_forget( $uuid, $tell = true ) {
	global $wpdb;
	if ( ! $wpdb->delete( dox_pos_push_devices_table(), array( 'app_uuid' => $uuid ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return;
	}
	$store = get_option( 'dox_pos_push_store' );
	if ( $tell && ! empty( $store['id'] ) ) {
		dox_pos_push_insert( $store['id'] . ':drop:' . $uuid, 0, 'drop', $uuid );
	}
	dox_pos_push_recount();
}

/**
 * Los teléfonos cuya llave ya no vuelve a valer (desconectados, sin permiso, contraseña nueva) salen de los avisos.
 */
function dox_pos_push_sweep() {
	global $wpdb;
	$uuids = $wpdb->get_col( $wpdb->prepare( 'SELECT app_uuid FROM %i', dox_pos_push_devices_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( (array) $uuids as $uuid ) {
		if ( 'gone' === dox_pos_push_key_state( $uuid ) ) {
			dox_pos_push_forget( $uuid );
		}
	}
}

// app.php avisa cuando corta teléfonos; se mira al terminar, ya escrito todo.
add_action( 'dox_pos_app_phones_changed', 'dox_pos_push_phones_changed' );
function dox_pos_push_phones_changed() {
	if ( dox_pos_push_flag( 'dox_pos_push_on' ) ) {
		$GLOBALS['dox_pos_push_sweep'][ get_current_blog_id() ] = true;
	}
}

/* ------------------------------------------------------- Qué dispara el aviso */

// El gancho solo anota: ni consultas ni llamadas en medio de la venta.
add_action( 'woocommerce_order_status_changed', 'dox_pos_push_note', 10, 3 );
function dox_pos_push_note( $order_id, $from, $to ) {
	try {
		if ( ! dox_pos_push_flag( 'dox_pos_push_on' ) || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) ) {
			return;
		}
		$sold = in_array( $to, DOX_POS_SOLD, true ) && ! in_array( $from, DOX_POS_SOLD, true );
		$held = 'on-hold' === $to && ! in_array( $from, DOX_POS_SOLD, true );
		if ( ! $sold && ! $held ) {
			return;
		}
		$key  = get_current_blog_id() . ':' . (int) $order_id;
		$seen = $GLOBALS['dox_pos_push_seen'][ $key ] ?? array(
			'blog'  => get_current_blog_id(),
			'order' => (int) $order_id,
			'sold'  => false,
			'held'  => false,
			'phone' => '',
		);
		$seen['sold'] = $seen['sold'] || $sold;
		$seen['held'] = $seen['held'] || $held;
		// El teléfono que hace la venta ya suena solo. Se apunta ahora: al terminar la petición ya no está.
		if ( dox_pos_app_phone() ) {
			$seen['phone'] = (string) $GLOBALS['dox_pos_app_phone']['id'];
		}
		$GLOBALS['dox_pos_push_seen'][ $key ] = $seen;
	} catch ( Throwable $e ) {
		dox_pos_push_log( $e->getMessage() );
	}
}

/**
 * Con el pedido ya guardado del todo (sus marcas se pueden escribir después del cambio de estado), decide si suena,
 * cómo, y lo deja en la cola.
 *
 * @param array $seen Lo que apuntó dox_pos_push_note().
 */
function dox_pos_push_decide( $seen ) {
	global $wpdb;
	$store = get_option( 'dox_pos_push_store' );
	$order = wc_get_order( $seen['order'] );
	if ( empty( $store['id'] ) || ! $order instanceof WC_Order || 'shop_order' !== $order->get_type()
		|| $order->get_meta( '_dox_pos_demo' ) || $order->get_meta( '_dox_pos_layaway_of' ) ) {
		return; // Una demostración o un abono no son una venta.
	}
	$web  = 'web' === dox_pos_order_origin( $order );
	$paid = $order->get_date_paid();
	$type = '';
	if ( $seen['sold'] && in_array( $order->get_status(), DOX_POS_SOLD, true ) ) {
		// Cuenta la fecha de pago y no la de creación: un apartado viejo que se paga hoy suena hoy.
		if ( $paid && $paid->getTimestamp() < time() - DOX_POS_PUSH_FRESH ) {
			return;
		}
		$type = 'cod' === $order->get_payment_method() && ! $order->has_status( 'completed' ) ? 'cod' : 'paid';
	} elseif ( $seen['held'] && $web && $order->has_status( 'on-hold' ) && ! $paid ) {
		$type = 'unpaid';
	}
	if ( '' === $type ) {
		return;
	}
	$event = $store['id'] . ':' . $order->get_id() . ':' . $type;
	// Sin nadie más a quien avisar (solo está el teléfono que vendió) no hay nada que enviar.
	$others = $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE enabled = 1 AND app_uuid <> %s LIMIT 1', dox_pos_push_devices_table(), $seen['phone'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( ! $others ) {
		return;
	}
	$capped = 'unpaid' === $type || ( 'cod' === $type && $web );
	if ( ! $capped ) {
		dox_pos_push_insert( $event, $order->get_id(), $type, $seen['phone'] );
		return;
	}
	// El tope: con candado, para que dos pedidos a la vez no cuenten lo mismo.
	$lock = 'dox_pos_push_cap_' . md5( $wpdb->prefix . DB_NAME );
	$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$table = dox_pos_push_queue_table();
	$since = time() - DOX_POS_PUSH_WINDOW;
	if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE capped = 1 AND created_at > %d', $table, $since ) ) < DOX_POS_PUSH_CAP ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		dox_pos_push_insert( $event, $order->get_id(), $type, $seen['phone'], 1 );
	} elseif ( ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE type = 'many_unpaid' AND created_at > %d LIMIT 1", $table, $since ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		dox_pos_push_insert( $store['id'] . ':many:' . time(), 0, 'many_unpaid', '' );
	}
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Una fila en la cola. event_id es único: el mismo pedido y tipo entra una sola vez, lleguen cuantos cambios lleguen.
 *
 * @param string $event_id El id del aviso.
 * @param int    $order_id El pedido, o 0.
 * @param string $type     paid, cod, unpaid, many_unpaid o drop (borrar un teléfono en el intermediario).
 * @param string $device   El teléfono que vendió (no se le avisa) o, en drop, el que se borra.
 * @param int    $capped   Cuenta para el tope de pedidos sin pagar.
 */
function dox_pos_push_insert( $event_id, $order_id, $type, $device, $capped = 0 ) {
	global $wpdb;
	$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			'INSERT IGNORE INTO %i (event_id, order_id, type, capped, device, next_at, created_at) VALUES (%s, %d, %s, %d, %s, %d, %d)',
			dox_pos_push_queue_table(),
			$event_id,
			$order_id,
			$type,
			$capped,
			$device,
			time(),
			time()
		)
	);
	$GLOBALS['dox_pos_push_due'][ get_current_blog_id() ] = true;
}

/* ------------------------------------------------------------------ El envío */

/**
 * Al terminar la petición: escribe la cola y la envía sin que nadie espere.
 */
add_action( 'shutdown', 'dox_pos_push_shutdown', PHP_INT_MAX );
function dox_pos_push_shutdown() {
	try {
		$seen  = $GLOBALS['dox_pos_push_seen'] ?? array();
		$sweep = $GLOBALS['dox_pos_push_sweep'] ?? array();
		unset( $GLOBALS['dox_pos_push_seen'], $GLOBALS['dox_pos_push_sweep'] );
		$next  = dox_pos_push_flag( 'dox_pos_push_next' );
		$retry = $next && $next <= time();
		if ( ! $seen && ! $sweep && ! $retry && empty( $GLOBALS['dox_pos_push_due'] ) ) {
			return;
		}
		if ( ! dox_pos_app_enabled() ) {
			return;
		}
		foreach ( array_keys( $sweep ) as $blog ) {
			dox_pos_push_on_blog( $blog, 'dox_pos_push_sweep' );
		}
		foreach ( $seen as $one ) {
			dox_pos_push_on_blog( $one['blog'], fn() => dox_pos_push_decide( $one ) );
		}
		$blogs = array_keys( $GLOBALS['dox_pos_push_due'] ?? array() );
		unset( $GLOBALS['dox_pos_push_due'] );
		if ( $retry ) {
			$blogs[] = get_current_blog_id();
		}
		if ( ! $blogs ) {
			return;
		}
		$finish = function_exists( 'fastcgi_finish_request' ) ? 'fastcgi_finish_request' : ( function_exists( 'litespeed_finish_request' ) ? 'litespeed_finish_request' : '' );
		// Sin forma de cerrar la respuesta lo manda Action Scheduler; en una tarea o por consola no hay nadie esperando.
		if ( ! $finish && ! wp_doing_cron() && 'cli' !== PHP_SAPI ) {
			foreach ( array_unique( $blogs ) as $blog ) {
				dox_pos_push_on_blog( $blog, fn() => dox_pos_push_schedule( time() ) );
			}
			return;
		}
		if ( $finish ) {
			$finish();
		}
		foreach ( array_unique( $blogs ) as $blog ) {
			dox_pos_push_on_blog( $blog, 'dox_pos_push_flush' );
		}
	} catch ( Throwable $e ) {
		dox_pos_push_log( $e->getMessage() );
	}
}

/**
 * Hace algo en el sitio de la red donde pasó.
 */
function dox_pos_push_on_blog( $blog, $do ) {
	$switched = is_multisite() && get_current_blog_id() !== (int) $blog && switch_to_blog( (int) $blog );
	try {
		$do();
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * Deja la tarea de reintento para la hora dada (una sola: la más temprana).
 *
 * @param int $when Cuándo.
 */
function dox_pos_push_schedule( $when ) {
	if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_next_scheduled_action' ) ) {
		return;
	}
	$next = as_next_scheduled_action( DOX_POS_PUSH_SEND, array(), 'dox-pos' );
	if ( true === $next ) {
		$next = false; // La que está corriendo ahora no cuenta.
	}
	if ( false === $next || $next > $when ) {
		if ( false !== $next ) {
			as_unschedule_all_actions( DOX_POS_PUSH_SEND, array(), 'dox-pos' );
		}
		as_schedule_single_action( $when, DOX_POS_PUSH_SEND, array(), 'dox-pos' );
	}
}

add_action( DOX_POS_PUSH_SEND, 'dox_pos_push_flush' );
/**
 * Envía lo que está pendiente y ya toca.
 */
function dox_pos_push_flush() {
	global $wpdb;
	if ( ! dox_pos_app_enabled() || DOX_POS_PUSH_DB !== (string) get_option( 'dox_pos_push_db', '0' ) ) {
		return;
	}
	try {
		$table = dox_pos_push_queue_table();
		$now   = time();
		// Lo viejo se descarta; lo enviado se guarda unos días para no repetirlo.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE (sent_at = 0 AND created_at < %d) OR (sent_at > 0 AND sent_at < %d)', $table, $now - DOX_POS_PUSH_LIFE, $now - WEEK_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE sent_at = 0 AND next_at <= %d ORDER BY id LIMIT 20', $table, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$down = false;
		foreach ( (array) $rows as $row ) {
			$wait = $row->attempts < 1 ? MINUTE_IN_SECONDS : ( $row->attempts < 2 ? 5 * MINUTE_IN_SECONDS : 30 * MINUTE_IN_SECONDS );
			// Se toma la fila antes de enviarla: dos peticiones a la vez no mandan lo mismo.
			if ( 1 !== (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_at = %d, attempts = attempts + 1 WHERE id = %d AND sent_at = 0 AND next_at <= %d', $table, time() + $wait, $row->id, $now ) ) || $down ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				continue;
			}
			$result = 'drop' === $row->type ? dox_pos_push_drop( $row->device ) : dox_pos_push_event( $row );
			if ( 'done' === $result ) {
				$wpdb->update( $table, array( 'sent_at' => time() ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} elseif ( 'discard' === $result ) {
				$wpdb->delete( $table, array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} elseif ( 'soon' === $result ) {
				$wpdb->update( $table, array( 'next_at' => time() + 30 ), array( 'id' => $row->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} elseif ( 'down' === $result ) {
				$down = true; // No contesta: las demás no esperan otros tres segundos cada una.
			}
		}
		$next = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(next_at) FROM %i WHERE sent_at = 0', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'dox_pos_push_next', $next, true );
		if ( $next ) {
			dox_pos_push_schedule( max( $next, time() + 30 ) );
		}
	} catch ( Throwable $e ) {
		dox_pos_push_log( $e->getMessage() );
	}
}

/**
 * Los teléfonos a los que hoy se les puede avisar. Se comprueba cada llave justo antes de enviar.
 *
 * @param string $skip   El que vendió.
 * @param int    $before Solo los que ya tenían los avisos encendidos cuando pasó.
 * @return string[]
 */
function dox_pos_push_recipients( $skip, $before ) {
	global $wpdb;
	$uuids = $wpdb->get_col( $wpdb->prepare( 'SELECT app_uuid FROM %i WHERE enabled = 1 AND app_uuid <> %s AND created_at <= %d', dox_pos_push_devices_table(), $skip, $before ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$out   = array();
	foreach ( (array) $uuids as $uuid ) {
		$state = dox_pos_push_key_state( $uuid );
		if ( 'ok' === $state ) {
			$out[] = $uuid;
		} elseif ( 'gone' === $state ) {
			dox_pos_push_forget( $uuid );
		}
	}
	return $out;
}

/**
 * Manda el aviso de una fila.
 *
 * @param object $row La fila.
 * @return string done, discard, soon (volver a preguntar ya), retry o down (no contesta).
 */
function dox_pos_push_event( $row ) {
	$devices = dox_pos_push_recipients( $row->device, (int) $row->created_at );
	if ( ! $devices ) {
		return 'discard';
	}
	$body = array(
		'event_id'   => $row->event_id,
		'type'       => $row->type,
		'store_name' => wp_specialchars_decode( dox_pos_brand_name(), ENT_QUOTES ),
		'devices'    => $devices,
	);
	if ( $row->order_id ) {
		$order = wc_get_order( (int) $row->order_id );
		if ( ! $order instanceof WC_Order || $order->has_status( array( 'cancelled', 'refunded', 'trash' ) ) ) {
			return 'discard'; // Ya no hay venta que celebrar.
		}
		$body += array(
			'order_id'     => $order->get_id(),
			'order_number' => (string) $order->get_order_number(),
			'amount'       => (float) $order->get_total(),
			'currency'     => $order->get_currency(),
		);
	}
	$res = dox_pos_push_call( 'POST', '/events', $body, 3 );
	dox_pos_push_unknown( $res );
	if ( 200 === $res['code'] && 'sent' === ( $res['body']['state'] ?? '' ) ) {
		return 'done';
	}
	if ( 409 === $res['code'] ) {
		$state = $res['body']['state'] ?? '';
		return 'sent' === $state ? 'done' : ( 'queued' === $state ? 'soon' : 'retry' );
	}
	return dox_pos_push_failed( $res );
}

/**
 * Borra un teléfono en el intermediario.
 *
 * @param string $uuid El teléfono.
 * @return string
 */
function dox_pos_push_drop( $uuid ) {
	if ( dox_pos_push_is_on( $uuid ) ) {
		return 'discard'; // Lo volvieron a encender: el token nuevo no se borra.
	}
	$res = dox_pos_push_call( 'DELETE', '/devices/' . $uuid, array( 'uuid' => $uuid ), 3 );
	return 200 === $res['code'] || 404 === $res['code'] ? 'done' : dox_pos_push_failed( $res );
}

/**
 * Qué hacer con una respuesta que no fue buena.
 */
function dox_pos_push_failed( $res ) {
	if ( 0 === $res['code'] ) {
		return 'down';
	}
	if ( 401 === $res['code'] ) {
		// El intermediario ya no reconoce a la tienda: el siguiente boleto la vuelve a dar de alta.
		if ( 'dox_push_time' !== ( $res['body']['code'] ?? '' ) ) {
			$store = get_option( 'dox_pos_push_store' );
			if ( is_array( $store ) ) {
				update_option( 'dox_pos_push_store', array_merge( $store, array( 'stale' => 1 ) ), false );
			}
		}
		return 'retry';
	}
	dox_pos_push_log( 'relay answered ' . $res['code'] . ' ' . ( $res['body']['code'] ?? '' ) );
	return 429 === $res['code'] || $res['code'] >= 500 ? 'retry' : 'discard';
}

/**
 * Los teléfonos que el intermediario ya no conoce (Apple o Google rechazaron su token).
 */
function dox_pos_push_unknown( $res ) {
	foreach ( (array) ( $res['body']['unknown_devices'] ?? array() ) as $uuid ) {
		if ( is_string( $uuid ) ) {
			dox_pos_push_forget( $uuid, false );
		}
	}
}

/**
 * Una llamada firmada al intermediario: HMAC del sello de tiempo y el cuerpo con el secreto de la tienda.
 *
 * @return array{code:int,body:array} code 0 = no contestó.
 */
function dox_pos_push_call( $method, $path, $body, $timeout ) {
	$store = get_option( 'dox_pos_push_store' );
	// Una copia de la tienda (pruebas, migración) conserva el secreto: no puede avisar a los teléfonos de la original.
	if ( empty( $store['secret'] ) || dox_pos_push_home() !== $store['url'] ) {
		return array(
			'code' => 403,
			'body' => array(),
		);
	}
	$json = wp_json_encode( $body );
	$time = (string) time();
	return dox_pos_push_request(
		$method,
		$path,
		$json,
		$timeout,
		array(
			'X-Dox-Store'     => $store['id'],
			'X-Dox-Timestamp' => $time,
			'X-Dox-Signature' => hash_hmac( 'sha256', $time . '.' . $json, $store['secret'] ),
		)
	);
}

function dox_pos_push_request( $method, $path, $json, $timeout, $headers = array() ) {
	$res = wp_remote_request(
		dox_pos_push_relay() . $path,
		array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => array( 'Content-Type' => 'application/json' ) + $headers,
			'body'        => $json,
		)
	);
	if ( is_wp_error( $res ) ) {
		dox_pos_push_log( $res->get_error_message() );
		return array(
			'code' => 0,
			'body' => array(),
		);
	}
	$body = json_decode( wp_remote_retrieve_body( $res ), true );
	return array(
		'code' => (int) wp_remote_retrieve_response_code( $res ),
		'body' => is_array( $body ) ? $body : array(),
	);
}

/* ---------------------------------------------------------- El alta de la tienda */

/**
 * El secreto de la tienda. Si no lo tiene (o ya no sirve) se da de alta: el intermediario no lo responde, se lo
 * entrega a la dirección de la tienda, y esta solo lo recibe si fue ella quien empezó.
 *
 * @return array|null id, secret y url.
 */
function dox_pos_push_store() {
	global $wpdb;
	$lock = 'dox_pos_push_enroll_' . md5( $wpdb->prefix . DB_NAME );
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null;
	}
	try {
		wp_cache_delete( 'dox_pos_push_store', 'options' );
		$store = get_option( 'dox_pos_push_store' );
		$good  = ! empty( $store['secret'] ) && empty( $store['stale'] ) && dox_pos_push_home() === $store['url'];
		// Sin ningún teléfono encendido se renueva: es gratis y arregla un alta que el intermediario haya perdido.
		if ( $good && dox_pos_push_flag( 'dox_pos_push_on' ) ) {
			return $store;
		}
		$request  = bin2hex( random_bytes( 16 ) );
		$verifier = bin2hex( random_bytes( 32 ) );
		set_transient( 'dox_pos_push_req_' . $request, $verifier, 10 * MINUTE_IN_SECONDS );
		$res = dox_pos_push_request(
			'POST',
			'/stores',
			wp_json_encode(
				array(
					'store_url'     => dox_pos_push_home(),
					'request_id'    => $request,
					'verifier_hash' => hash( 'sha256', $verifier ),
				)
			),
			12
		);
		delete_transient( 'dox_pos_push_req_' . $request );
		// Lo dejó la otra petición (push/enroll), que corrió aparte mientras esta esperaba.
		$got = get_transient( 'dox_pos_push_got_' . $request );
		delete_transient( 'dox_pos_push_got_' . $request );
		if ( 200 !== $res['code'] || ! is_array( $got ) ) {
			return $good ? $store : null;
		}
		$store = $got + array( 'url' => dox_pos_push_home() );
		update_option( 'dox_pos_push_store', $store, false ); // Sin autoload: el secreto no va en cada visita.
		return $store;
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

/* ------------------------------------------------------------------- API REST */

// Se engancha a la par de las rutas de la app, así que solo existen con la conexión encendida.
add_action( 'rest_api_init', 'dox_pos_push_routes' );
function dox_pos_push_routes() {
	if ( ! dox_pos_app_enabled() ) {
		return;
	}
	$ns = 'dox-pos/v1';
	// Pública: la llama el intermediario. Solo vale mientras la tienda espera justo esa respuesta.
	register_rest_route(
		$ns,
		'/push/enroll',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'dox_pos_rest_push_enroll',
			'permission_callback' => '__return_true',
		)
	);
	foreach ( array(
		'/app/push/ticket' => 'dox_pos_rest_push_ticket',
		'/app/push'        => 'dox_pos_rest_push_set',
		'/app/push/test'   => 'dox_pos_rest_push_test',
	) as $route => $callback ) {
		register_rest_route(
			$ns,
			$route,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => $callback,
				'permission_callback' => 'dox_pos_rest_permission',
			)
		);
	}
}

function dox_pos_rest_push_enroll( WP_REST_Request $request ) {
	$b       = (array) $request->get_json_params();
	$id      = is_string( $b['request_id'] ?? null ) && preg_match( '/^[0-9a-f]{32}$/', $b['request_id'] ) ? $b['request_id'] : '';
	$store   = is_string( $b['store_id'] ?? null ) && preg_match( '/^st_[0-9a-f]{16,32}$/', $b['store_id'] ) ? $b['store_id'] : '';
	$secret  = is_string( $b['secret'] ?? null ) && preg_match( '/^[0-9a-f]{64}$/', $b['secret'] ) ? $b['secret'] : '';
	$pending = $id ? get_transient( 'dox_pos_push_req_' . $id ) : false;
	// Borrarlo antes de responder: la petición sirve una sola vez.
	if ( ! $pending || ! $store || ! $secret || ! delete_transient( 'dox_pos_push_req_' . $id ) ) {
		return new WP_Error( 'dox_pos_push_enroll', __( 'This store did not ask for that.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	set_transient(
		'dox_pos_push_got_' . $id,
		array(
			'id'     => $store,
			'secret' => $secret,
		),
		MINUTE_IN_SECONDS
	);
	return rest_ensure_response( array( 'verifier' => $pending ) );
}

/**
 * El teléfono de la petición, si le tocan avisos. El uuid sale de la llave, nunca del cuerpo.
 *
 * @return string|WP_Error
 */
function dox_pos_push_phone() {
	if ( ! dox_pos_app_phone() ) {
		return new WP_Error( 'dox_pos_push_phone', __( 'Sale alerts are turned on from the phone app.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	if ( ! dox_pos_push_allowed( wp_get_current_user() ) ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Your user cannot get sale alerts: it needs access to the orders.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	return (string) $GLOBALS['dox_pos_app_phone']['id'];
}

/**
 * Lo que dice app/me de este teléfono.
 *
 * @return array{available:bool,enabled:bool}
 */
function dox_pos_push_me() {
	$available = dox_pos_push_allowed( wp_get_current_user() );
	return array(
		'available' => $available,
		'enabled'   => $available && dox_pos_app_phone() && dox_pos_push_is_on( (string) $GLOBALS['dox_pos_app_phone']['id'] ),
	);
}

function dox_pos_push_unavailable() {
	return new WP_Error( 'dox_pos_push_unavailable', __( 'Sale alerts could not be set up right now. Try again in a few minutes.', 'dox-pos' ), array( 'status' => 503 ) );
}

function dox_pos_rest_push_ticket() {
	$uuid = dox_pos_push_phone();
	if ( is_wp_error( $uuid ) ) {
		return $uuid;
	}
	$store = dox_pos_push_install() ? dox_pos_push_store() : null;
	if ( ! $store ) {
		return dox_pos_push_unavailable();
	}
	$payload = rtrim( strtr( base64_encode( wp_json_encode( array( 's' => $store['id'], 'u' => $uuid, 'e' => time() + 5 * MINUTE_IN_SECONDS ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- El boleto firmado, no ofusca nada.
	return rest_ensure_response(
		array(
			'ticket'  => $payload . '.' . hash_hmac( 'sha256', $payload, $store['secret'] ),
			'relay'   => dox_pos_push_relay(),
			'expires' => 5 * MINUTE_IN_SECONDS,
		)
	);
}

function dox_pos_rest_push_set( WP_REST_Request $request ) {
	global $wpdb;
	$enabled = ( (array) $request->get_json_params() )['enabled'] ?? null;
	if ( ! is_bool( $enabled ) ) {
		return new WP_Error( 'dox_pos_push_value', __( 'Say whether sale alerts are on or off.', 'dox-pos' ), array( 'status' => 400 ) );
	}
	// Apagar no pide permiso de pedidos: quien lo perdió también puede apagarlos.
	if ( ! $enabled ) {
		if ( dox_pos_app_phone() && DOX_POS_PUSH_DB === (string) get_option( 'dox_pos_push_db', '0' ) ) {
			dox_pos_push_forget( (string) $GLOBALS['dox_pos_app_phone']['id'] );
		}
		return rest_ensure_response( array( 'enabled' => false ) );
	}
	$uuid = dox_pos_push_phone();
	if ( is_wp_error( $uuid ) ) {
		return $uuid;
	}
	$store = get_option( 'dox_pos_push_store' );
	if ( empty( $store['secret'] ) || ! dox_pos_push_install() ) {
		return dox_pos_push_unavailable();
	}
	$table = dox_pos_push_devices_table();
	$done  = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (app_uuid, user_id, created_at) VALUES (%s, %d, %d) ON DUPLICATE KEY UPDATE enabled = 1', $table, $uuid, get_current_user_id(), time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( false === $done ) {
		return dox_pos_app_db_error();
	}
	$wpdb->delete( dox_pos_push_queue_table(), array( 'event_id' => $store['id'] . ':drop:' . $uuid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	dox_pos_push_recount();
	return rest_ensure_response( array( 'enabled' => true ) );
}

function dox_pos_rest_push_test() {
	$uuid = dox_pos_push_phone();
	if ( is_wp_error( $uuid ) ) {
		return $uuid;
	}
	if ( ! dox_pos_push_is_on( $uuid ) ) {
		return new WP_Error( 'dox_pos_push_off', __( 'Turn on sale alerts on this phone first.', 'dox-pos' ), array( 'status' => 400 ) );
	}
	$key  = 'dox_pos_push_test_' . $uuid;
	$used = array_filter( (array) get_transient( $key ), fn( $t ) => (int) $t > time() - MINUTE_IN_SECONDS );
	if ( count( $used ) >= 5 ) {
		return new WP_Error( 'dox_pos_push_limit', __( 'Too many test alerts. Wait a minute and try again.', 'dox-pos' ), array( 'status' => 429 ) );
	}
	$used[] = time();
	set_transient( $key, $used, MINUTE_IN_SECONDS );
	$store = get_option( 'dox_pos_push_store' );
	$res   = dox_pos_push_call(
		'POST',
		'/events',
		array(
			'event_id'   => ( $store['id'] ?? '' ) . ':test:' . bin2hex( random_bytes( 8 ) ),
			'type'       => 'test',
			'store_name' => wp_specialchars_decode( dox_pos_brand_name(), ENT_QUOTES ),
			'devices'    => array( $uuid ),
		),
		10
	);
	dox_pos_push_unknown( $res );
	if ( in_array( $uuid, (array) ( $res['body']['unknown_devices'] ?? array() ), true ) ) {
		return new WP_Error( 'dox_pos_push_device', __( 'This phone is no longer registered for sale alerts. Turn them off and on again.', 'dox-pos' ), array( 'status' => 400 ) );
	}
	if ( 200 !== $res['code'] || 'sent' !== ( $res['body']['state'] ?? '' ) || empty( $res['body']['accepted'] ) ) {
		dox_pos_push_failed( $res );
		return new WP_Error( 'dox_pos_push_unavailable', __( 'The test alert could not be sent. Try again in a moment.', 'dox-pos' ), array( 'status' => 503 ) );
	}
	return rest_ensure_response( array( 'sent' => true ) );
}

/* ------------------------------------------------------------------- Limpieza */

/**
 * Al desactivar o desinstalar: el intermediario borra los teléfonos de este sitio y la tienda, la cola y la tarea.
 * El secreto se queda hasta desinstalar. Sirve también desde uninstall.php, sin el resto del plugin.
 *
 * @param bool $all También las tablas, el secreto y las opciones.
 */
function dox_pos_push_clean( $all = false ) {
	global $wpdb;
	try {
		if ( DOX_POS_PUSH_DB === (string) get_option( 'dox_pos_push_db', '0' ) ) {
			$table = dox_pos_push_devices_table();
			$uuids = array_merge(
				(array) $wpdb->get_col( $wpdb->prepare( 'SELECT app_uuid FROM %i', $table ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				(array) $wpdb->get_col( $wpdb->prepare( "SELECT device FROM %i WHERE type = 'drop' AND sent_at = 0", dox_pos_push_queue_table() ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			);
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', dox_pos_push_queue_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( $uuids as $uuid ) {
				if ( 0 === dox_pos_push_call( 'DELETE', '/devices/' . $uuid, array( 'uuid' => $uuid ), 3 )['code'] ) {
					break; // No contesta: sin filas aquí, tampoco se le va a mandar nada.
				}
			}
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( DOX_POS_PUSH_SEND );
		}
		delete_option( 'dox_pos_push_on' );
		delete_option( 'dox_pos_push_next' );
		if ( $all ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', dox_pos_push_devices_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', dox_pos_push_queue_table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			delete_option( 'dox_pos_push_db' );
			delete_option( 'dox_pos_push_store' );
		}
	} catch ( Throwable $e ) {
		dox_pos_push_log( $e->getMessage() );
	}
}
