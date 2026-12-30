<?php
/**
 * La app del teléfono (Dox POS para iPhone y Android): cómo se conecta a la tienda.
 *
 * La app habla con la misma API REST que la caja (/wp-json/dox-pos/v1/), pero desde fuera del
 * navegador no tiene la cookie de la sesión. Entra con una llave propia de Dox POS, una por teléfono,
 * que manda en la cabecera X-Dox-App-Key. No son las contraseñas de aplicación de WordPress: Wordfence
 * las apaga de fábrica, hay servidores que se comen la cabecera Authorization y, sin el plugin,
 * seguirían abriendo todo WordPress. Esta llave solo la entiende Dox POS y solo abre sus rutas.
 * Nadie la escribe ni la copia: se consigue canjeando un código de un solo uso.
 *
 * Dos caminos, y los dos acaban en el mismo canje (POST /app/claim):
 *
 * 1. Desde la app ("Escribe la dirección de tu tienda"): la app abre la caja en el navegador con
 *    ?app=connect, un state y un code_challenge (PKCE, como OAuth para apps nativas). La persona entra
 *    como siempre, con contraseña o con código por correo, y pulsa "Conectar este teléfono". La caja
 *    vuelve a la app (doxpos://connected) con el código, que solo vale junto al verificador que la
 *    app guardó: si otra app del teléfono se queda con el enlace, no le sirve. La sesión que la persona
 *    abrió en ese navegador para conectar la app se cierra al canjear el código; una que ya estaba abierta, no.
 * 2. Con un QR: la caja abierta en el computador enseña un código que la app escanea. Con el PIN del Pro
 *    la caja es compartida y no crea códigos: su QR solo lleva la dirección de la tienda (camino 1).
 *
 * No pasa por wp-admin a propósito: Hide My WP y otros cambian su dirección, y quien entra a la caja
 * con un código por correo (Dox Care) quizá no sepa su contraseña de WordPress.
 *
 * Los permisos de un teléfono son los de su usuario, nunca más. La llave es del sitio donde se creó (en
 * una red, cada sitio tiene las suyas) y deja de valer si se desconecta, si el usuario pierde el permiso
 * de la caja o deja el sitio, o si cambia su contraseña. Un código para otra persona solo lo crea quien
 * gestiona la tienda y ya tiene todo lo que ella puede hacer, y el de quien gestiona la tienda, solo un
 * administrador. Ese teléfono depende además de quien lo conectó: si pierde el permiso queda en pausa, y
 * si cambia su contraseña deja de valer.
 *
 * El código y el secreto de la llave: 32 bytes al azar, guardados solo como hash. El código caduca
 * (2 minutos el QR, 10 el de la app) y se gasta con un UPDATE atómico (dos canjes a la vez: solo uno
 * afecta la fila), y muere antes si se cierra la sesión que lo creó o cambia la contraseña de quien lo
 * creó o de a quien conecta.
 *
 * Un teléfono puede marcarse como caja compartida (POST app/shared). Con la marca no vuelve a actuar como su usuario:
 * cada petición es del cajero que puso su PIN en él y, sin uno, solo pasa lo de una caja bloqueada
 * (dox_pos_app_till_enter). Si el PIN no se puede pedir, por lo que sea, queda bloqueado del todo: la marca sola
 * basta para cerrar. Un cajero que pueda más que el usuario del teléfono no entra.
 *
 * La app la usa una persona por tienda, con un teléfono: el titular (dox_pos_app_holder). Lo elige un
 * administrador en la ventana del teléfono; sin elegir, es el administrador que lo conectó primero. Se
 * comprueba al dar el código, al canjearlo y en cada petición. Un añadido puede dejar entrar a más gente con
 * el filtro dox_pos_app_access; cuando deja de hacerlo, vuelve a decidir el titular.
 *
 * De fábrica está encendido desde la 0.77.0: ver dox_pos_app_enabled().
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DOX_POS_APP_SCHEME', 'doxpos' );
define( 'DOX_POS_APP_TTL', 10 * MINUTE_IN_SECONDS ); // El código que nace en la pantalla "Conectar este teléfono" (con PKCE).
define( 'DOX_POS_APP_QR_TTL', 2 * MINUTE_IN_SECONDS ); // El del QR: se ve en una pantalla, dura poco.
define( 'DOX_POS_APP_IDLE_DAYS', 90 ); // Un teléfono sin usar este tiempo se desconecta solo.
define( 'DOX_POS_APP_DB', '6' ); // Versión de las tablas de la app (códigos y teléfonos).
define( 'DOX_POS_APP_NOTICE', 'dox_pos_app_notice' ); // La acción que manda el correo de un teléfono nuevo.

/**
 * El interruptor de la conexión de teléfonos. Encendido de fábrica desde la 0.77.0 y sin ajuste a la vista: se
 * apaga con define( 'DOX_POS_APP_ENABLED', false ) en wp-config.php o con el filtro dox_pos_app_enabled (antes de init).
 * Apagado no hay botón, rutas, pantalla, cabecera, tablas ni correos; las llaves guardadas no abren nada.
 *
 * @return bool
 */
function dox_pos_app_enabled() {
	return (bool) apply_filters( 'dox_pos_app_enabled', ! defined( 'DOX_POS_APP_ENABLED' ) || DOX_POS_APP_ENABLED );
}

// Todo lo que la conexión engancha, solo si está encendida. Lo de cortar teléfonos (contraseña, rol) no
// pasa por aquí: tiene que funcionar también con ella apagada.
add_action( 'init', 'dox_pos_app_boot', 5 );
function dox_pos_app_boot() {
	if ( ! dox_pos_app_enabled() ) {
		return;
	}
	add_action( DOX_POS_APP_NOTICE, 'dox_pos_app_notify', 10, 4 );
	add_action( 'rest_api_init', 'dox_pos_app_routes' );
	add_action( 'rest_api_init', 'dox_pos_app_api_routes' );
	add_filter( 'rest_authentication_errors', 'dox_pos_app_authenticate', PHP_INT_MIN );
	// Al terminar la petición de la caja: cabeceras sin caché y, si entró con llave, se acaba su sesión.
	add_filter( 'rest_post_dispatch', 'dox_pos_app_close', PHP_INT_MAX, 3 );
	// La llave no abre rutas de fuera de la caja: va lo primero y se repite antes de ejecutar la ruta.
	add_filter( 'rest_pre_dispatch', 'dox_pos_app_fence', PHP_INT_MIN, 3 );
	add_filter( 'rest_request_before_callbacks', 'dox_pos_app_fence', PHP_INT_MAX, 3 );
	// El PIN del Pro no es para el teléfono conectado.
	add_filter( 'dox_pos_counter_pin_active', 'dox_pos_app_pin_active', 20 );
	add_filter( 'rest_pre_dispatch', 'dox_pos_app_lift_pin', 20, 3 );
	// La sesión que se abre con una petición de la app pendiente queda marcada.
	add_filter( 'attach_session_information', 'dox_pos_app_mark_session' );
}

/**
 * La tabla de los códigos.
 *
 * @return string
 */
function dox_pos_app_table() {
	global $wpdb;
	return $wpdb->prefix . 'dox_pos_app_codes';
}

/**
 * La tabla de los teléfonos conectados.
 *
 * @return string
 */
function dox_pos_app_phones_table() {
	global $wpdb;
	return $wpdb->prefix . 'dox_pos_app_phones';
}

/**
 * ¿La llave puede viajar por esta petición? Solo con HTTPS, salvo en un sitio de desarrollo local.
 * is_ssl() es lo que WordPress ya sabe del servidor; detrás de un proxy lo tiene que resolver el sitio.
 *
 * @return bool
 */
function dox_pos_app_secure() {
	return is_ssl() || 'local' === wp_get_environment_type();
}

/**
 * ¿Puede conectarse la app en este sitio, y con este usuario? Devuelve ok o el motivo con un texto
 * que dice qué hacer, porque es lo primero que la app le enseña a la persona.
 *
 * @param WP_User|null $user El usuario, o null para mirar solo el sitio.
 * @return array{ok:bool,reason:string,message:string}
 */
function dox_pos_app_status( $user = null ) {
	if ( ! function_exists( 'get_woocommerce_currency' ) ) {
		return array(
			'ok'      => false,
			'reason'  => 'woocommerce',
			'message' => __( 'The register needs WooCommerce to be active.', 'dox-pos' ),
		);
	}
	if ( ! dox_pos_app_secure() ) {
		return array(
			'ok'      => false,
			'reason'  => 'https',
			'message' => __( 'The phone app needs your site on HTTPS (the padlock in the address bar). Ask your hosting to turn on the SSL certificate. If the site is behind Cloudflare or another proxy, WordPress also has to be told that the visit is secure.', 'dox-pos' ),
		);
	}
	if ( $user instanceof WP_User && is_multisite() && ! is_user_member_of_blog( $user->ID ) ) {
		return array(
			'ok'      => false,
			'reason'  => 'user',
			'message' => __( 'This user is not part of this site. Add them to the site first.', 'dox-pos' ),
		);
	}
	return array(
		'ok'      => true,
		'reason'  => '',
		'message' => '',
	);
}

/**
 * Lo que la app necesita saber de la tienda para conectarse y para pintarse.
 *
 * @return array
 */
function dox_pos_app_site_info() {
	return array(
		'name'     => dox_pos_brand_name(),
		'url'      => home_url( '/' ),
		'pos_url'  => dox_pos_url(),
		'connect'  => add_query_arg( 'app', 'connect', dox_pos_url() ),
		'logo'     => dox_pos_logo_url(),
		'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
		'version'  => DOX_POS_VERSION,
		'locale'   => get_locale(),
	);
}

/**
 * Crea un código de un solo uso para un usuario. Devuelve el código en claro (la tabla guarda su hash).
 * Los pendientes de la misma sesión dejan de valer: solo sirve el último que se enseñó en ella. Los de
 * otra caja abierta con la misma cuenta siguen.
 *
 * @param int    $user_id   Quién va a entrar en la app.
 * @param string $challenge El code_challenge de la app (PKCE), o vacío para el QR.
 * @param int    $actor_id  El actor de la caja; 0 = la cuenta de la sesión.
 * @param string $request   La petición de la app que lo pide (camino PKCE): da un solo código.
 * @return string|WP_Error
 */
function dox_pos_app_new_code( $user_id, $challenge = '', $actor_id = 0, $request = '' ) {
	global $wpdb;
	$table   = dox_pos_app_table();
	$now     = time();
	$creator = get_current_user_id();
	$actor   = $actor_id ? (int) $actor_id : $creator;
	// Limpieza de paso: los que caducaron hace más de un día ya no explican nada.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %s', $table, gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE revoked_at < %s', dox_pos_app_phones_table(), gmdate( 'Y-m-d H:i:s', $now - MONTH_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	dox_pos_app_expire();
	dox_pos_app_void_codes( $creator );
	$code  = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64url del código, no ofusca nada.
	$marks = array();
	foreach ( array( (int) $user_id, $creator, $actor ) as $id ) {
		$u       = get_userdata( $id );
		$marks[] = $u ? dox_pos_app_pass_mark( $u ) : '';
	}
	$made = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$table,
		array(
			'code_hash'    => hash( 'sha256', $code ),
			'user_id'      => (int) $user_id,
			'created_by'   => $creator,
			'actor_id'     => $actor,
			'user_mark'    => $marks[0],
			'creator_mark' => $marks[1],
			'actor_mark'   => $marks[2],
			'session_hash' => dox_pos_app_session_hash(),
			'request'      => $request ? $request : null,
			'challenge'    => (string) $challenge,
			'created_at'   => gmdate( 'Y-m-d H:i:s', $now ),
			'expires_at'   => gmdate( 'Y-m-d H:i:s', $now + ( '' === (string) $challenge ? DOX_POS_APP_QR_TTL : DOX_POS_APP_TTL ) ),
		)
	);
	if ( ! $made ) {
		return dox_pos_app_db_error();
	}
	return $code;
}

/**
 * La base de datos falló o falta una tabla. 503 y no 401: la app no debe borrar su conexión por esto.
 *
 * @return WP_Error
 */
function dox_pos_app_db_error() {
	return new WP_Error( 'dox_pos_app_db', __( 'The store could not reach its database. Try again in a moment.', 'dox-pos' ), array( 'status' => 503 ) );
}

/**
 * El código no sirve: caducó, ya se usó o quien lo creó no puede crearlo.
 *
 * @return WP_Error
 */
function dox_pos_app_code_error() {
	return new WP_Error( 'dox_pos_app_code', __( 'This code is no longer valid. Make a new one in the register.', 'dox-pos' ), array( 'status' => 400 ) );
}

/**
 * La huella de la sesión abierta en este navegador, para no anular los códigos de otra caja.
 *
 * @return string
 */
function dox_pos_app_session_hash() {
	return hash( 'sha256', (string) wp_get_session_token() );
}

/**
 * ¿Sigue abierta esa sesión? Cerrarla (o "cerrar todas las sesiones") anula los códigos que creó.
 *
 * @param int    $user_id El usuario de la sesión.
 * @param string $hash    Su huella, como la guarda WordPress (SHA-256 del token).
 * @return bool
 */
function dox_pos_app_session_alive( $user_id, $hash ) {
	$manager = WP_Session_Tokens::get_instance( $user_id );
	// get_session() es protegido y es la única forma de preguntar por la huella sin tener el token.
	$get = Closure::bind( fn( $verifier ) => $this->get_session( $verifier ), $manager, WP_Session_Tokens::class );
	return (bool) $get( $hash );
}

/**
 * Cierra la sesión del navegador que se abrió para esta petición de la app: el teléfono ya tiene su llave y esa
 * sesión se quedaría abierta sin que nadie la use. Solo si lleva la marca de una petición de la app
 * (dox_pos_app_mark_session): la de esta o la de otra que quedó a medias en el mismo navegador. Una sin marca,
 * que ya estaba abierta, no se toca nunca.
 *
 * @param int    $user_id El usuario de la sesión.
 * @param string $hash    Su huella, como la guarda WordPress.
 * @param string $request La petición que dio el código, o vacío si salió de un QR.
 */
function dox_pos_app_close_session( $user_id, $hash, $request ) {
	if ( '' === $request ) {
		return;
	}
	$manager = WP_Session_Tokens::get_instance( $user_id );
	// Las sesiones van todas en un solo dato y se guarda la lista entera: se lee otra vez justo antes, para no
	// borrar una que se abrió mientras tanto.
	wp_cache_delete( $user_id, 'user_meta' );
	// Como en dox_pos_app_session_alive(): sin el token, solo se llega por la huella.
	$close = Closure::bind(
		function ( $verifier ) {
			$session = $this->get_session( $verifier );
			if ( $session && ! empty( $session['dox_pos_app'] ) ) {
				$this->update_session( $verifier, null );
			}
		},
		$manager,
		WP_Session_Tokens::class
	);
	$close( $hash );
}

/**
 * Anula los códigos sin usar que creó esta sesión. Se marcan como gastados y no se borran: así una
 * petición de la app no vuelve a dar otro.
 *
 * @param int  $creator La cuenta de la sesión que los creó.
 * @param bool $qr_only Solo los del QR (al cerrar la ventana no se corta una conexión de la app a medias).
 */
function dox_pos_app_void_codes( $creator, $qr_only = false ) {
	global $wpdb;
	$sql = 'UPDATE %i SET used_at = %s WHERE created_by = %d AND session_hash = %s AND used_at IS NULL' . ( $qr_only ? " AND challenge = ''" : '' );
	$wpdb->query( $wpdb->prepare( $sql, dox_pos_app_table(), gmdate( 'Y-m-d H:i:s' ), (int) $creator, dox_pos_app_session_hash() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
}

/**
 * El texto que lleva el QR, con su versión. No es un enlace a propósito: la cámara del sistema no tiene a
 * quién entregárselo (otra app podría registrar doxpos://) y solo lo entiende el escáner de la app.
 *
 *     DOXPOS|1|code|<dirección en base64url>|<código>
 *     DOXPOS|1|site|<dirección en base64url>
 *
 * @param string $code El código, o vacío para llevar solo la dirección de la tienda.
 * @return string
 */
function dox_pos_app_qr_text( $code = '' ) {
	$site = rtrim( strtr( base64_encode( home_url( '/' ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64url de la dirección, no ofusca nada.
	$text = 'DOXPOS|1|' . ( $code ? 'code|' . $site . '|' . $code : 'site|' . $site );
	return (string) apply_filters( 'dox_pos_app_qr_text', $text, $code );
}

/**
 * Canjea un código por la llave de un teléfono nuevo. La llave solo se entrega aquí, una vez: la tabla
 * guarda el hash de su secreto.
 *
 * @param string $code     El código.
 * @param string $verifier El code_verifier de la app (solo si el código se pidió con challenge).
 * @param string $device   El nombre del teléfono, para reconocerlo en la lista.
 * @return array|WP_Error
 */
function dox_pos_app_claim( $code, $verifier, $device ) {
	global $wpdb;
	$bad    = dox_pos_app_code_error();
	$status = dox_pos_app_status(); // Antes de gastar el código: sin HTTPS no se entrega ninguna llave.
	if ( ! $status['ok'] ) {
		return new WP_Error( 'dox_pos_app_' . $status['reason'], $status['message'], array( 'status' => 400 ) );
	}
	if ( ! is_string( $code ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $code ) ) {
		return $bad;
	}
	$table = dox_pos_app_table();
	$hash  = hash( 'sha256', $code );
	$now   = gmdate( 'Y-m-d H:i:s' );
	$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE code_hash = %s', $table, $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $wpdb->last_error ) {
		return dox_pos_app_db_error();
	}
	if ( ! $row || null !== $row['used_at'] || $row['expires_at'] < $now ) {
		return $bad;
	}
	// El del QR no vale si entretanto la caja pasó a pedir PIN.
	if ( '' === $row['challenge'] && apply_filters( 'dox_pos_counter_pin_active', false ) ) {
		return $bad;
	}
	if ( '' !== $row['challenge'] ) {
		$calc = is_string( $verifier ) && preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier ) ? rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		if ( '' === $calc || ! hash_equals( $row['challenge'], $calc ) ) {
			return $bad;
		}
	}
	// De uno en uno: dos canjes a la vez no pueden dejar dos teléfonos. Sin candado no se gasta el código.
	if ( ! dox_pos_app_lock() ) {
		return dox_pos_app_db_error();
	}
	try {
		return dox_pos_app_redeem( $row, $device );
	} finally {
		dox_pos_app_unlock();
	}
}

/**
 * La segunda mitad del canje, con el candado puesto: gasta el código, comprueba a todos y crea el teléfono.
 *
 * @param array  $row    La fila del código, ya comprobada.
 * @param string $device El nombre del teléfono.
 * @return array|WP_Error
 */
function dox_pos_app_redeem( $row, $device ) {
	global $wpdb;
	$bad   = dox_pos_app_code_error();
	$table = dox_pos_app_table();
	$hash  = $row['code_hash'];
	$now   = gmdate( 'Y-m-d H:i:s' );
	// Se gasta antes de crear nada: si dos peticiones llegan a la vez, solo una cambia la fila.
	$spent = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = %s WHERE code_hash = %s AND used_at IS NULL AND expires_at >= %s', $table, $now, $hash, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( false === $spent ) {
		return dox_pos_app_db_error();
	}
	if ( 1 !== (int) $spent ) {
		return $bad;
	}
	$user = get_userdata( (int) $row['user_id'] );
	if ( ! $user || ! user_can( $user, DOX_POS_CAP ) ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Your user does not have access to the register.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	// Cambió una contraseña (la de a quien conecta o la de quien lo creó) o se cerró la sesión que lo creó:
	// el código ya no vale, haya sido donde haya sido (otro sitio de la red, el plugin apagado).
	// Sin marcas (una tabla que no se dejó actualizar) tampoco vale.
	if ( ! hash_equals( (string) ( $row['user_mark'] ?? '' ), dox_pos_app_pass_mark( $user ) ) || ! dox_pos_app_session_alive( (int) $row['created_by'], (string) ( $row['session_hash'] ?? '' ) ) ) {
		return $bad;
	}
	// Quien creó el código tiene que poder crearlo todavía (la sesión y el actor).
	foreach ( array(
		'creator_mark' => (int) $row['created_by'],
		'actor_mark'   => (int) $row['actor_id'],
	) as $mark => $maker_id ) {
		$maker = get_userdata( $maker_id );
		if ( ! $maker || ! hash_equals( (string) ( $row[ $mark ] ?? '' ), dox_pos_app_pass_mark( $maker ) ) || ! user_can( $maker, DOX_POS_CAP ) || ! dox_pos_app_can_connect( $maker, $user ) ) {
			return $bad;
		}
	}
	if ( (int) $row['actor_id'] !== $user->ID && ! user_can( (int) $row['actor_id'], 'manage_woocommerce' ) ) {
		return $bad;
	}
	$status = dox_pos_app_status( $user );
	if ( ! $status['ok'] ) {
		return new WP_Error( 'dox_pos_app_' . $status['reason'], $status['message'], array( 'status' => 400 ) );
	}
	dox_pos_app_holder( true ); // Con el candado puesto manda lo que dice la base, no la caché.
	if ( ! dox_pos_app_can_take( $user ) ) {
		return dox_pos_app_access_error();
	}
	$device = trim( preg_replace( '/[^\p{L}\p{N} ._\'’()-]/u', '', is_string( $device ) ? $device : '' ) );
	$device = '' !== $device ? mb_substr( $device, 0, 60 ) : __( 'Phone', 'dox-pos' );
	$id     = wp_generate_uuid4();
	$secret = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64url del secreto, no ofusca nada.
	$made   = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		dox_pos_app_phones_table(),
		array(
			'id'           => $id,
			'user_id'      => $user->ID,
			'blog_id'      => get_current_blog_id(),
			'secret_hash'  => hash( 'sha256', $secret ),
			'pass_mark'    => dox_pos_app_pass_mark( $user ),
			'name'         => $device,
			'created_by'   => (int) $row['created_by'],
			'creator_mark' => (string) $row['creator_mark'], // Ya comprobada arriba: la contraseña de quien lo dio.
			'created_at'   => $now,
		)
	);
	if ( ! $made ) {
		return dox_pos_app_db_error();
	}
	if ( ! dox_pos_app_taken( $user, $id ) ) {
		$wpdb->delete( dox_pos_app_phones_table(), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return dox_pos_app_db_error();
	}
	dox_pos_app_close_session( (int) $row['created_by'], (string) $row['session_hash'], (string) ( $row['request'] ?? '' ) );
	dox_pos_app_queue_notice( $user->ID, (int) $row['created_by'], $device );
	return array(
		'user'    => $user->user_login,
		'user_id' => $user->ID, // El que va en la ruta con la que el teléfono se desconecta: así puede hacerlo aunque nunca llegue a app/me.
		'key'     => $id . '.' . $secret,
		'uuid'    => $id,
		'name'    => $user->display_name,
		'site'    => dox_pos_app_site_info(),
	);
}

/**
 * La marca de la contraseña con la que se conectó un teléfono: si la del usuario cambia (por donde sea,
 * también con el plugin apagado), la marca deja de coincidir y la llave ya no vale.
 *
 * @param WP_User $user El usuario.
 * @return string
 */
function dox_pos_app_pass_mark( $user ) {
	return hash( 'sha256', (string) $user->user_pass );
}

/**
 * Quien conectó el teléfono, si todavía existe y no ha cambiado su contraseña. Sin ella la llave no vuelve a valer.
 *
 * @param array $row La fila del teléfono.
 * @return WP_User|null
 */
function dox_pos_app_maker( $row ) {
	$maker = $row['created_by'] ? get_userdata( (int) $row['created_by'] ) : false;
	return $maker && hash_equals( (string) ( $row['creator_mark'] ?? '' ), dox_pos_app_pass_mark( $maker ) ) ? $maker : null;
}

/**
 * ¿Sigue valiendo lo que puso quien conectó el teléfono? Si fue otra persona, la llave depende de ella: tiene
 * que existir, no haber cambiado su contraseña, seguir en la caja y poder conectarlo todavía (gestionar la
 * tienda y cubrir a su dueño). Sin quién (0) no vale. La usan la llave y la lista de teléfonos.
 *
 * @param array   $row  La fila del teléfono.
 * @param WP_User $user Su dueño.
 * @return bool
 */
function dox_pos_app_maker_ok( $row, $user ) {
	if ( (int) $row['created_by'] === $user->ID ) {
		return true;
	}
	$maker = dox_pos_app_maker( $row );
	return $maker && user_can( $maker, DOX_POS_CAP ) && dox_pos_app_can_connect( $maker, $user );
}

/**
 * Deja revocados en la tabla los teléfonos vencidos por falta de uso: así no reviven si después se alarga
 * el plazo o se quita.
 */
function dox_pos_app_expire() {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE revoked_at IS NULL AND COALESCE(last_used_at, created_at) < %s', dox_pos_app_phones_table(), gmdate( 'Y-m-d H:i:s' ), dox_pos_app_idle_cutoff() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $wpdb->rows_affected ) {
		do_action( 'dox_pos_app_phones_changed' );
	}
}

/**
 * Los teléfonos conectados de un usuario en este sitio.
 *
 * @param int $user_id El usuario.
 * @return array
 */
function dox_pos_app_devices( $user_id ) {
	global $wpdb;
	$user = get_userdata( $user_id );
	$out  = array();
	// Sin los que ya no valen. Los que solo perdieron un permiso (el de su dueño o el de quien lo conectó) siguen a la
	// vista, en pausa, para poder desconectarlos: vuelven a valer si se devuelve.
	if ( ! $user ) {
		return $out;
	}
	dox_pos_app_expire();
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, created_by, creator_mark, created_at, last_used_at FROM %i WHERE user_id = %d AND pass_mark = %s AND revoked_at IS NULL ORDER BY created_at', dox_pos_app_phones_table(), $user_id, dox_pos_app_pass_mark( $user ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$can  = user_can( $user, DOX_POS_CAP );
	foreach ( (array) $rows as $row ) {
		$ok = dox_pos_app_maker_ok( $row, $user );
		if ( ! $ok && ! dox_pos_app_maker( $row ) ) {
			continue;
		}
		$other = (int) $row['created_by'] !== (int) $user_id;
		$by    = $other ? get_userdata( (int) $row['created_by'] ) : null;
		$out[] = array(
			'uuid'      => $row['id'],
			'name'      => $row['name'],
			'by'        => $by ? $by->display_name : ( $other ? __( 'a deleted user', 'dox-pos' ) : '' ), // Quién lo conectó, si no fue su propio usuario.
			'created'   => (int) strtotime( $row['created_at'] . ' UTC' ),
			'last_used' => $row['last_used_at'] ? (int) strtotime( $row['last_used_at'] . ' UTC' ) : null,
			'paused'    => ! $ok || ! $can, // Hoy no entra, pero sigue conectado.
		);
	}
	return $out;
}

/* ------------------------------------- Quién usa la app: una persona, un teléfono */

/**
 * Un turno para cambiar quién usa la app. Se puede pedir dentro de otro: solo lo suelta el de fuera.
 *
 * @return bool
 */
function dox_pos_app_lock() {
	global $wpdb;
	$depth = (int) ( $GLOBALS['dox_pos_app_lock'] ?? 0 );
	if ( ! $depth && '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', dox_pos_app_lock_name() ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false;
	}
	$GLOBALS['dox_pos_app_lock'] = $depth + 1;
	return true;
}

function dox_pos_app_unlock() {
	global $wpdb;
	$GLOBALS['dox_pos_app_lock'] = max( 0, (int) ( $GLOBALS['dox_pos_app_lock'] ?? 0 ) - 1 );
	if ( ! $GLOBALS['dox_pos_app_lock'] ) {
		$wpdb->query( $wpdb->prepare( 'DO RELEASE_LOCK( %s )', dox_pos_app_lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

// Uno por tienda: los candados de MySQL son de todo el servidor.
function dox_pos_app_lock_name() {
	global $wpdb;
	return 'dox_pos_app_' . md5( DB_NAME . $wpdb->prefix );
}

/**
 * ¿Un añadido deja entrar a esta persona? Solo cuenta un true; con cualquier otra cosa decide el titular.
 *
 * @param WP_User $user La persona.
 * @return bool
 */
function dox_pos_app_granted( $user ) {
	return true === apply_filters( 'dox_pos_app_access', null, $user );
}

/**
 * El titular: quién usa la app en esta tienda y con qué teléfono. user 0 = libre (nadie, o alguien que ya no
 * existe o perdió la caja). Si nunca se eligió, es el administrador que conectó su teléfono primero.
 *
 * @param bool $fresh Leerlo de la base y no de la caché.
 * @return array{user:int,phone:string}
 */
function dox_pos_app_holder( $fresh = false ) {
	if ( $fresh ) {
		dox_pos_app_forget_holder();
	}
	$saved = get_option( 'dox_pos_app_holder', null );
	if ( ! is_array( $saved ) ) {
		$saved = dox_pos_app_first_holder();
	}
	$user = get_userdata( (int) ( $saved['user'] ?? 0 ) );
	if ( ! $user || ! user_can( $user, DOX_POS_CAP ) || ( is_multisite() && ! is_user_member_of_blog( $user->ID ) ) ) {
		return array(
			'user'  => 0,
			'phone' => '',
		);
	}
	return array(
		'user'  => $user->ID,
		'phone' => (string) ( $saved['phone'] ?? '' ),
	);
}

// Quita al titular de la caché, también de la lista de opciones que no existen.
function dox_pos_app_forget_holder() {
	wp_cache_delete( 'dox_pos_app_holder', 'options' );
	$none = wp_cache_get( 'notoptions', 'options' );
	if ( is_array( $none ) && isset( $none['dox_pos_app_holder'] ) ) {
		unset( $none['dox_pos_app_holder'] );
		wp_cache_set( 'notoptions', $none, 'options' );
	}
}

/**
 * Guarda al titular. Siempre con el candado puesto.
 *
 * @param int    $user_id La persona.
 * @param string $phone   Su teléfono, o vacío si todavía no hay.
 * @return bool
 */
function dox_pos_app_save_holder( $user_id, $phone = '' ) {
	$holder = array(
		'user'  => (int) $user_id,
		'phone' => (string) $phone,
	);
	dox_pos_app_forget_holder();
	update_option( 'dox_pos_app_holder', $holder, false );
	dox_pos_app_forget_holder();
	return get_option( 'dox_pos_app_holder' ) === $holder; // Leído de la base: update_option() también da false si no cambió nada.
}

/**
 * Nadie ha elegido todavía: el administrador con un teléfono conectado que lo conectó primero. Se guarda una
 * vez. Si no hay ninguno no se guarda nada y queda libre.
 *
 * @return array{user:int,phone:string}
 */
function dox_pos_app_first_holder() {
	global $wpdb;
	$found = array(
		'user'  => 0,
		'phone' => '',
	);
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE revoked_at IS NULL AND COALESCE(last_used_at, created_at) >= %s ORDER BY created_at, id', dox_pos_app_phones_table(), dox_pos_app_idle_cutoff() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( (array) $rows as $row ) {
		$user = get_userdata( (int) $row['user_id'] );
		if ( $user && user_can( $user, 'manage_options' ) && user_can( $user, DOX_POS_CAP ) && hash_equals( $row['pass_mark'], dox_pos_app_pass_mark( $user ) ) && dox_pos_app_maker_ok( $row, $user ) ) {
			$found['user'] = $user->ID;
			break;
		}
	}
	if ( ! $found['user'] || ! dox_pos_app_lock() ) {
		return $found; // Sin candado vale igual para esta petición: la siguiente lo guarda.
	}
	dox_pos_app_forget_holder();
	$saved = get_option( 'dox_pos_app_holder', null );
	if ( is_array( $saved ) ) {
		$found = $saved; // Otra petición llegó antes.
	} else {
		dox_pos_app_save_holder( $found['user'] );
	}
	dox_pos_app_unlock();
	return $found;
}

/**
 * El teléfono con el que entra el titular. Si el guardado ya no está conectado, vale el que usó más
 * recientemente de los que le queden.
 *
 * @param array $holder Lo de dox_pos_app_holder().
 * @return string
 */
function dox_pos_app_holder_phone( $holder ) {
	$last  = -1;
	$phone = '';
	foreach ( dox_pos_app_devices( $holder['user'] ) as $d ) {
		if ( $d['uuid'] === $holder['phone'] ) {
			return $holder['phone'];
		}
		$used = max( (int) $d['last_used'], $d['created'] );
		if ( ! $d['paused'] && $used > $last ) {
			$last  = $used;
			$phone = $d['uuid'];
		}
	}
	if ( '' !== $phone && dox_pos_app_lock() ) {
		if ( dox_pos_app_holder( true ) === $holder ) {
			dox_pos_app_save_holder( $holder['user'], $phone );
		}
		dox_pos_app_unlock();
	}
	return $phone;
}

/**
 * ¿Puede esta persona usar la app, y con este teléfono?
 *
 * @param WP_User $user  La persona.
 * @param string  $phone El teléfono, o vacío para mirar solo a la persona.
 * @return bool
 */
function dox_pos_app_access( $user, $phone = '' ) {
	if ( dox_pos_app_granted( $user ) ) {
		return true;
	}
	$holder = dox_pos_app_holder();
	return $holder['user'] === $user->ID && ( '' === $phone || $phone === $holder['phone'] || $phone === dox_pos_app_holder_phone( $holder ) );
}

/**
 * ¿Puede esta persona conectar un teléfono? El titular o, si no hay, un administrador.
 *
 * @param WP_User $user La persona.
 * @return bool
 */
function dox_pos_app_can_take( $user ) {
	if ( dox_pos_app_granted( $user ) ) {
		return true;
	}
	$holder = dox_pos_app_holder();
	return $holder['user'] === $user->ID || ( ! $holder['user'] && user_can( $user, 'manage_options' ) );
}

/**
 * Se conectó un teléfono. Es el del titular, y los que tuviera antes se desconectan. A quien deja entrar un
 * añadido no se le desconecta nada, y solo se apunta si ya era el titular.
 *
 * @param WP_User $user  La persona.
 * @param string  $phone El teléfono nuevo.
 * @return bool
 */
function dox_pos_app_taken( $user, $phone ) {
	global $wpdb;
	if ( dox_pos_app_granted( $user ) ) {
		$saved = get_option( 'dox_pos_app_holder', null );
		return ! is_array( $saved ) || (int) ( $saved['user'] ?? 0 ) !== $user->ID || dox_pos_app_save_holder( $user->ID, $phone );
	}
	if ( ! dox_pos_app_save_holder( $user->ID, $phone ) ) {
		return false;
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE user_id = %d AND id <> %s AND revoked_at IS NULL', dox_pos_app_phones_table(), gmdate( 'Y-m-d H:i:s' ), $user->ID, $phone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	do_action( 'dox_pos_app_phones_changed' );
	return true;
}

/**
 * Cambia quién usa la app. Los teléfonos y los códigos pendientes de la persona anterior dejan de valer.
 *
 * @param int $user_id La persona nueva.
 * @return true|WP_Error
 */
function dox_pos_app_set_holder( $user_id ) {
	if ( ! dox_pos_app_lock() ) {
		return dox_pos_app_db_error();
	}
	$old  = dox_pos_app_holder( true );
	$done = $old['user'] === (int) $user_id || dox_pos_app_save_holder( $user_id );
	$prev = $done && $old['user'] && $old['user'] !== (int) $user_id ? get_userdata( $old['user'] ) : null;
	if ( $prev && ! dox_pos_app_granted( $prev ) ) {
		dox_pos_app_revoke( $prev->ID );
	}
	dox_pos_app_unlock();
	return $done ? true : dox_pos_app_db_error();
}

/**
 * Esta persona no usa la app en esta tienda. 403 y no 401: la app conserva su llave, porque puede volver a valer.
 *
 * @return WP_Error
 */
function dox_pos_app_access_error() {
	return new WP_Error( 'dox_pos_app_access', __( 'This store has not turned on app access for you. Talk to whoever manages it.', 'dox-pos' ), array( 'status' => 403 ) );
}

/**
 * Deja el correo para después de responder: el servidor de correo puede tardar y el teléfono está
 * esperando. Con PHP-FPM o LiteSpeed se cierra la respuesta y se manda; si no, lo manda Action Scheduler.
 *
 * @param int    $user_id    De quién es el teléfono.
 * @param int    $creator_id La cuenta que creó el código.
 * @param string $device     El nombre del teléfono.
 */
function dox_pos_app_queue_notice( $user_id, $creator_id, $device ) {
	$args   = array( (int) $user_id, (int) $creator_id, (string) $device, time() );
	$finish = function_exists( 'fastcgi_finish_request' ) ? 'fastcgi_finish_request' : ( function_exists( 'litespeed_finish_request' ) ? 'litespeed_finish_request' : '' );
	if ( $finish ) {
		add_action(
			'shutdown',
			function () use ( $finish, $args ) {
				$finish();
				dox_pos_app_notify( ...$args );
			},
			PHP_INT_MAX
		);
	} elseif ( ! function_exists( 'as_enqueue_async_action' ) || ! as_enqueue_async_action( DOX_POS_APP_NOTICE, $args, 'dox-pos' ) ) {
		wp_schedule_single_event( time(), DOX_POS_APP_NOTICE, $args );
	}
}

/**
 * Avisa por correo de que se conectó un teléfono: a su usuario y, si es otra persona, a quien creó el
 * código. Texto plano y sin claves ni códigos. Un correo que falle no puede romper nada.
 *
 * @param int    $user_id    De quién es el teléfono.
 * @param int    $creator_id La cuenta que creó el código.
 * @param string $device     El nombre del teléfono.
 * @param int    $when       Cuándo se conectó.
 */
function dox_pos_app_notify( $user_id, $creator_id, $device, $when ) {
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return;
	}
	$by    = (int) $creator_id !== (int) $user_id ? get_userdata( $creator_id ) : null;
	$plain = fn() => 'text/plain';
	add_filter( 'wp_mail_content_type', $plain, PHP_INT_MAX );
	ob_start(); // Un plugin de correo que imprima avisos no tiene dónde.
	dox_pos_mail_locale_start(); // Cada aviso en el idioma de quien lo recibe o de la tienda, no en el del teléfono nuevo.
	try {
		foreach ( array_unique( array( (int) $user->ID, (int) $creator_id ) ) as $id ) {
			$to = get_userdata( $id );
			if ( ! $to || ! $to->user_email ) {
				continue;
			}
			$switched = switch_to_user_locale( $id );
			$store    = wp_specialchars_decode( dox_pos_brand_name(), ENT_QUOTES );
			$lines    = array(
				/* translators: %s: the shop's name */
				sprintf( __( 'A phone was connected to the register of %s.', 'dox-pos' ), $store ),
				'',
				/* translators: %s: the phone's name */
				sprintf( __( 'Phone: %s', 'dox-pos' ), $device ),
				/* translators: %s: the user's name */
				sprintf( __( 'User: %s', 'dox-pos' ), $user->display_name ),
				/* translators: %s: date and time */
				sprintf( __( 'Date: %s', 'dox-pos' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $when ) ),
				'',
				__( 'To disconnect it, open the register, tap the phone button at the top and choose Disconnect. If you cannot see it there, ask whoever manages the shop.', 'dox-pos' ),
				dox_pos_url(),
			);
			if ( $by ) {
				/* translators: %s: the name of the person who connected the phone */
				array_splice( $lines, 4, 0, sprintf( __( 'Connected by: %s', 'dox-pos' ), $by->display_name ) );
			}
			/* translators: %s: the shop's name */
			wp_mail( $to->user_email, sprintf( __( '[%s] A phone was connected to the register', 'dox-pos' ), $store ), implode( "\n", $lines ) );
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	} catch ( \Throwable $e ) {
		error_log( 'Dox POS: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
	dox_pos_mail_locale_end();
	ob_end_clean();
	remove_filter( 'wp_mail_content_type', $plain, PHP_INT_MAX );
}

/**
 * Desconecta todos los teléfonos de un usuario en este sitio y anula sus códigos pendientes.
 *
 * @param int  $user_id El usuario.
 * @param bool $given   También los que él conectó para otras personas.
 */
function dox_pos_app_revoke( $user_id, $given = false ) {
	global $wpdb;
	if ( ! get_option( 'dox_pos_app_db' ) ) { // Nunca se encendió: no hay nada que cortar.
		return; // Este sitio no tiene las tablas.
	}
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE ( user_id = %d OR created_by = %d ) AND revoked_at IS NULL', dox_pos_app_phones_table(), gmdate( 'Y-m-d H:i:s' ), $user_id, $given ? $user_id : 0 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET used_at = %s WHERE used_at IS NULL AND (user_id = %d OR created_by = %d OR actor_id = %d)', dox_pos_app_table(), gmdate( 'Y-m-d H:i:s' ), $user_id, $user_id, $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	do_action( 'dox_pos_app_phones_changed' );
}

/**
 * Todos los sitios de la red (o el único): quien conecta teléfonos ajenos no tiene que ser miembro del sitio.
 *
 * @return int[]
 */
function dox_pos_app_sites() {
	return is_multisite() ? array_map( 'intval', get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) ) : array( get_current_blog_id() );
}

// Borrar a un usuario corta sus teléfonos y los que dio. En una red, quitarlo de un sitio (el usuario sigue
// existiendo) corta los de ese sitio; borrarlo del todo, los de todos.
add_action( 'deleted_user', 'dox_pos_app_user_deleted' );
function dox_pos_app_user_deleted( $user_id ) {
	foreach ( get_userdata( $user_id ) ? array( get_current_blog_id() ) : dox_pos_app_sites() as $site ) {
		dox_pos_app_user_removed( $user_id, $site );
	}
}

add_action( 'remove_user_from_blog', 'dox_pos_app_user_removed', 10, 2 );
function dox_pos_app_user_removed( $user_id, $blog_id ) {
	$switched = is_multisite() && get_current_blog_id() !== (int) $blog_id && switch_to_blog( (int) $blog_id );
	dox_pos_app_revoke( (int) $user_id, true );
	if ( $switched ) {
		restore_current_blog();
	}
}

// Contraseña nueva (cambiada o restablecida): se cortan sus teléfonos y los que dio. WordPress también la
// vuelve a guardar al entrar cuando mejora su forma de cifrarla: es la misma, y los teléfonos siguen.
add_action( 'wp_set_password', 'dox_pos_app_password_set', 10, 3 );
function dox_pos_app_password_set( $password, $user_id, $old_user_data = null ) {
	global $wpdb;
	if ( ! is_multisite() && ! get_option( 'dox_pos_app_db' ) ) {
		return; // Nunca se encendió (en una red se mira sitio por sitio, más abajo).
	}
	$same = $old_user_data && ! empty( $old_user_data->user_pass ) && wp_check_password( $password, $old_user_data->user_pass, $user_id );
	$user = $same ? get_userdata( $user_id ) : null;
	if ( ! $same ) {
		dox_pos_app_revoke( $user_id, true );
		return;
	}
	// Solo un superadministrador conecta teléfonos en sitios de la red a los que no pertenece.
	$sites = is_multisite() && ! is_super_admin( $user_id ) ? array_keys( get_blogs_of_user( $user_id ) ) : dox_pos_app_sites();
	foreach ( $sites as $site ) {
		$switched = is_multisite() && switch_to_blog( $site );
		if ( $user && get_option( 'dox_pos_app_db' ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET pass_mark = %s WHERE user_id = %d AND pass_mark = %s AND revoked_at IS NULL', dox_pos_app_phones_table(), dox_pos_app_pass_mark( $user ), $user_id, dox_pos_app_pass_mark( $old_user_data ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET creator_mark = %s WHERE created_by = %d AND creator_mark = %s AND revoked_at IS NULL', dox_pos_app_phones_table(), dox_pos_app_pass_mark( $user ), $user_id, dox_pos_app_pass_mark( $old_user_data ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

// Quien pierde el permiso de la caja, o deja el sitio, pierde sus teléfonos. Se mira al terminar la
// petición: algunos plugins de roles quitan todos y los vuelven a poner. Quitar el permiso al rol entero
// no pasa por aquí: lo corta la comprobación de cada petición.
foreach ( array( 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ) as $dox_pos_hook ) {
	add_action( $dox_pos_hook, 'dox_pos_app_roles_changed', 10, 3 );
}
function dox_pos_app_roles_changed( $meta_id, $user_id, $key ) {
	global $wpdb;
	// wp_capabilities es del primer sitio y wp_7_capabilities del 7.
	if ( ! $user_id || ! preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:(\d+)_)?capabilities$/', (string) $key, $m ) ) {
		return;
	}
	if ( empty( $GLOBALS['dox_pos_app_recheck'] ) ) {
		add_action( 'shutdown', 'dox_pos_app_recheck' );
	}
	$site = is_multisite() ? (int) ( $m[1] ?? 1 ) : get_current_blog_id();
	$GLOBALS['dox_pos_app_recheck'][ $site . ':' . (int) $user_id ] = array( $site, (int) $user_id );
}

function dox_pos_app_recheck() {
	foreach ( (array) ( $GLOBALS['dox_pos_app_recheck'] ?? array() ) as list( $site, $id ) ) {
		$switched = is_multisite() && get_current_blog_id() !== $site && switch_to_blog( $site );
		if ( get_option( 'dox_pos_app_db' ) && ( ! ( new WP_User( $id, '', get_current_blog_id() ) )->has_cap( DOX_POS_CAP ) || ( is_multisite() && ! is_user_member_of_blog( $id ) ) ) ) {
			dox_pos_app_revoke( $id );
		}
		if ( $switched ) {
			restore_current_blog();
		}
	}
	$GLOBALS['dox_pos_app_recheck'] = array();
}

/* ---------------------------------------------------------------- API REST */

function dox_pos_app_routes() {
	$ns = 'dox-pos/v1';
	// Pública: la app la pide al escribir la dirección, antes de tener cuenta. Solo dice lo que ya se ve en la caja.
	register_rest_route(
		$ns,
		'/app/info',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => fn() => rest_ensure_response( array_merge( dox_pos_app_site_info(), array( 'status' => dox_pos_app_status() ) ) ),
			'permission_callback' => '__return_true',
		)
	);
	register_rest_route(
		$ns,
		'/app/code',
		array(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'dox_pos_rest_app_code',
				'permission_callback' => 'dox_pos_rest_permission',
				'args'                => array(
					'user' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			),
			// Al cerrar la ventana del QR.
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => 'dox_pos_rest_app_void',
				'permission_callback' => 'dox_pos_rest_permission',
			),
		)
	);
	// Pública: quien la llama todavía no tiene cuenta en la app; la llave es el código.
	register_rest_route(
		$ns,
		'/app/claim',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'dox_pos_rest_app_claim',
			'permission_callback' => '__return_true',
		)
	);
	// La app la llama nada más conectarse para comprobar que la llave llega y vale.
	register_rest_route(
		$ns,
		'/app/me',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'dox_pos_rest_app_me',
			// También en una caja compartida bloqueada: la app tiene que saber que lo está.
			'permission_callback' => fn( $request ) => dox_pos_app_till_locked() ? true : dox_pos_rest_permission( $request ),
		)
	);
	// Marcar este teléfono como caja compartida, o quitar la marca.
	register_rest_route(
		$ns,
		'/app/shared',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'dox_pos_rest_app_shared',
			'permission_callback' => 'dox_pos_rest_permission',
		)
	);
	// Quién usa la app en esta tienda: lo elige un administrador.
	register_rest_route(
		$ns,
		'/app/holder',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'dox_pos_rest_app_holder',
			'permission_callback' => 'dox_pos_rest_permission',
			'args'                => array(
				'user' => array(
					'type'     => 'integer',
					'required' => true,
				),
			),
		)
	);
	register_rest_route(
		$ns,
		'/app/devices',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'dox_pos_rest_app_devices',
			'permission_callback' => 'dox_pos_rest_permission',
		)
	);
	register_rest_route(
		$ns,
		'/app/devices/(?P<user>\d+)/(?P<uuid>[0-9a-f-]{36})',
		array(
			'methods'             => WP_REST_Server::DELETABLE,
			'callback'            => 'dox_pos_rest_app_disconnect',
			'permission_callback' => 'dox_pos_rest_permission',
		)
	);
}

/**
 * Quién gestiona los teléfonos de los demás: quien entra a los ajustes de Dox POS. Con el PIN del Pro
 * decide el permiso de quien puso el PIN, no el de la cuenta abierta en el equipo.
 *
 * @return bool
 */
function dox_pos_app_can_manage() {
	return dox_pos_actor_can( 'manage_woocommerce' );
}

/**
 * ¿$actor ya tiene todo lo que puede $target? El teléfono actúa como $target, así que quien lo conecta o lo
 * desconecta tiene que tenerlo: un gestor de la tienda no conecta un teléfono como administrador.
 *
 * @param WP_User $actor  Quien lo pide.
 * @param WP_User $target De quién es el teléfono.
 * @return bool
 */
function dox_pos_app_covers( $actor, $target ) {
	if ( $actor->ID === $target->ID ) {
		return true;
	}
	if ( is_multisite() ) {
		if ( is_super_admin( $actor->ID ) ) {
			return true;
		}
		if ( is_super_admin( $target->ID ) || ! is_user_member_of_blog( $target->ID ) ) {
			return false;
		}
	}
	// allcaps trae también los nombres de los roles como si fueran permisos: esos no cuentan.
	$extra = array_diff_key( array_filter( $target->allcaps ), array_filter( $actor->allcaps ), wp_roles()->roles );
	return ! $extra;
}

/**
 * ¿Puede $actor crear el código del teléfono de $target (y, ya conectado, sigue valiendo)? Conectar a otra
 * persona es solo de quien gestiona la tienda y, en una red, de quien administra sus usuarios. El teléfono de quien gestiona la tienda solo lo conecta él
 * mismo o un administrador.
 *
 * @param WP_User $actor  Quien crea el código.
 * @param WP_User $target De quién queda el teléfono.
 * @return bool
 */
function dox_pos_app_can_connect( $actor, $target ) {
	if ( $actor->ID !== $target->ID && ! user_can( $actor, 'manage_woocommerce' ) ) {
		return false; // Dos cajeros tienen los mismos permisos: cubrirse no basta.
	}
	if ( $actor->ID !== $target->ID && is_multisite() && ! user_can( $actor, 'manage_network_users' ) ) {
		return false;
	}
	if ( $actor->ID !== $target->ID && user_can( $target, 'manage_woocommerce' ) && ! user_can( $actor, 'manage_options' ) ) {
		return false;
	}
	return dox_pos_app_covers( $actor, $target );
}

/**
 * Para los códigos que se piden en la caja: tienen que poder quien puso el PIN y la cuenta abierta en el
 * equipo. El PIN nunca da más que la sesión.
 *
 * @param WP_User $target De quién queda el teléfono.
 * @return bool
 */
function dox_pos_app_allowed( $target ) {
	return dox_pos_app_can_connect( wp_get_current_user(), $target ) && dox_pos_app_can_connect( dox_pos_actor(), $target );
}

/* ------------------------------------- La llave del teléfono, solo para la caja */

/**
 * ¿Es de la caja esta ruta?
 *
 * @param string $route La ruta REST.
 * @return bool
 */
function dox_pos_app_is_route( $route ) {
	return is_string( $route ) && str_starts_with( strtolower( $route ), '/dox-pos/v1/' );
}

// Por qué aquí y no en determine_current_user: ese gancho corre la primera vez que alguien pregunta por el
// usuario (puede ser en init, antes de saber qué ruta se pidió), lo dispara también admin-ajax, wp-admin o
// XML-RPC, y lo que responda dura toda la petición. rest_authentication_errors solo lo aplica
// serve_request(), o sea una petición HTTP de verdad a la API, con la ruta ya resuelta y antes de ejecutar
// nada. Va lo primero para que los demás vean al usuario (y puedan negarle), y al devolver true el núcleo
// no llega a mirar la cookie ni su nonce (rest_cookie_check_errors, prioridad 100).
function dox_pos_app_authenticate( $result ) {
	$route = $GLOBALS['wp']->query_vars['rest_route'] ?? ''; // La ruta que de verdad se pidió por HTTP.
	if ( ! isset( $_SERVER['HTTP_X_DOX_APP_KEY'] ) || ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! dox_pos_app_is_route( $route ) ) {
		return $result;
	}
	dox_pos_app_no_cache();
	if ( preg_match( '#^/dox-pos/v1/app/(info|claim)/?$#i', $route ) ) {
		return $result; // Públicas: una llave vieja no puede impedir volver a conectarse.
	}
	// Con llave, la cookie no cuenta: ni para la sesión ni para el cajero del PIN. Una llave mala no cae a ella.
	// La ficha del PIN por cabecera solo vuelve si el teléfono es una caja compartida: si no, actúa como su usuario.
	$cashier = $_SERVER['HTTP_X_DOX_CASHIER'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$_COOKIE = array();
	unset( $_SERVER['HTTP_X_DOX_CASHIER'] );
	wp_set_current_user( 0 );
	// Si la llave no sirve, la petición acaba aquí, antes de rest_pre_dispatch: su mensaje también va en el idioma que pide la app.
	dox_pos_rest_set_locale( (string) wp_unslash( $_SERVER['HTTP_X_DOX_LOCALE'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- La función lo limpia y solo acepta los idiomas de la tienda.
	if ( ! dox_pos_app_secure() ) {
		$status = dox_pos_app_status();
		return new WP_Error( 'dox_pos_app_https', $status['message'], array( 'status' => 403 ) );
	}
	$phone = dox_pos_app_check_key( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_DOX_APP_KEY'] ) ), $route );
	if ( is_wp_error( $phone ) ) {
		return $phone;
	}
	$GLOBALS['dox_pos_app_phone'] = $phone;
	wp_set_current_user( (int) $phone['user_id'] );
	dox_pos_app_till_enter( $route, $cashier );
	return true;
}

// ¿Se puede pedir hoy el PIN en un teléfono? Solo decide si se pone la marca y si valen las fichas: nunca si bloquea.
function dox_pos_app_can_share() {
	return function_exists( 'dox_pos_pro_pin_scope' ) && function_exists( 'dox_pos_pro_pin_required' ) && dox_pos_pro_pin_required();
}

/**
 * En una caja compartida la petición pasa a ser del cajero de la ficha, no del usuario del teléfono: así ninguna
 * ruta, permiso ni registro se queda con el del dueño. Como el cajero nunca puede más que él, los permisos no suman.
 * Sin una ficha que valga, o sin PIN que pedir, el teléfono queda bloqueado.
 *
 * @param string      $route   La ruta pedida.
 * @param string|null $cashier La cabecera X-Dox-Cashier, como llegó.
 */
function dox_pos_app_till_enter( $route, $cashier ) {
	$row = $GLOBALS['dox_pos_app_phone'];
	if ( ! empty( $row['leaving'] ) || '' === (string) ( $row['shared'] ?? '' ) ) {
		return;
	}
	// Desconectarse a sí mismo se puede siempre, y solo eso: dox_pos_app_fence() no le deja otra cosa.
	if ( strtolower( untrailingslashit( $route ) ) === dox_pos_app_own_route( $row ) ) {
		$GLOBALS['dox_pos_app_phone']['leaving'] = true;
		return;
	}
	$GLOBALS['dox_pos_app_phone']['till'] = true;
	if ( ! dox_pos_app_can_share() ) {
		$GLOBALS['dox_pos_app_phone']['off'] = true;
		dox_pos_app_renew_shared( $row['id'] ); // Las fichas de antes no reviven cuando vuelva el PIN.
		return;
	}
	if ( null === $cashier ) {
		return;
	}
	$_SERVER['HTTP_X_DOX_CASHIER'] = $cashier;
	$who                           = dox_pos_pro_token_user();
	if ( $who && dox_pos_app_cashier_fits( $who, wp_get_current_user() ) ) {
		$GLOBALS['dox_pos_app_phone']['cashier'] = (int) $who->ID;
		wp_set_current_user( $who->ID );
	} else {
		unset( $_SERVER['HTTP_X_DOX_CASHIER'] );
	}
}

/**
 * Cambia la marca de las cajas compartidas sin quitarla: las fichas van firmadas con ella y dejan de valer.
 *
 * @param string $uuid Un teléfono, o vacío para todos.
 */
function dox_pos_app_renew_shared( $uuid = '' ) {
	global $wpdb;
	if ( DOX_POS_APP_DB !== (string) get_option( 'dox_pos_app_db', '0' ) ) {
		return; // Sin la columna no hay cajas compartidas.
	}
	$sql = "UPDATE %i SET shared = %s WHERE shared <> ''" . ( $uuid ? ' AND id = %s' : '' );
	$wpdb->query( $wpdb->prepare( $sql, array_filter( array( dox_pos_app_phones_table(), wp_generate_password( 20, false ), $uuid ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
}

// Apagar el PIN o el Mostrador mata las fichas de los teléfonos aunque ninguno pregunte mientras está apagado.
add_action( 'update_option_dox_pos_counter_pro', 'dox_pos_app_pin_switched', 10, 2 );
add_action( 'update_option_dox_pos_sales', 'dox_pos_app_counter_switched', 10, 2 );
function dox_pos_app_pin_switched( $old, $new ) {
	if ( ! empty( $old['pin_on'] ) && empty( $new['pin_on'] ) ) {
		dox_pos_app_renew_shared();
	}
}
function dox_pos_app_counter_switched( $old, $new ) {
	if ( ! empty( $old['counter'] ) && empty( $new['counter'] ) ) {
		dox_pos_app_renew_shared();
	}
}

/**
 * ¿Puede este cajero atender en el teléfono de $owner? Solo si no puede nada que $owner no pueda.
 *
 * @param WP_User $cashier El cajero.
 * @param WP_User $owner   El usuario del teléfono.
 * @return bool
 */
function dox_pos_app_cashier_fits( $cashier, $owner ) {
	return user_can( $cashier, DOX_POS_CAP )
		&& ( ! is_multisite() || is_user_member_of_blog( $cashier->ID ) )
		&& dox_pos_app_covers( $owner, $cashier )
		// Ser solo de mostrador va por rol, no por permisos.
		&& ( ! dox_pos_is_counter_only( $owner ) || dox_pos_is_counter_only( $cashier ) );
}

// ¿La petición es de una caja compartida?
function dox_pos_app_till() {
	return ! empty( $GLOBALS['dox_pos_app_phone']['till'] );
}

// ¿Y sin cajero que valga?
function dox_pos_app_till_locked() {
	return dox_pos_app_till() && empty( $GLOBALS['dox_pos_app_phone']['cashier'] );
}

/**
 * Lo único que pasa en una caja compartida bloqueada. Todo lo demás se niega, también las rutas que se añadan. Sin
 * PIN que pedir, ni siquiera lo de poner o quitar el PIN.
 *
 * @param WP_REST_Request $request La petición.
 * @return bool
 */
function dox_pos_app_locked_allows( $request ) {
	$route  = strtolower( untrailingslashit( (string) $request->get_route() ) );
	$method = $request->get_method();
	$off    = ! empty( $GLOBALS['dox_pos_app_phone']['off'] );
	if ( 'GET' === $method ) {
		return (bool) preg_match( $off ? '#^/dox-pos/v1/(ping|app/me)$#D' : '#^/dox-pos/v1/(ping|counter/cashiers|app/me)$#D', $route );
	}
	if ( 'POST' !== $method ) {
		return false;
	}
	if ( '/dox-pos/v1/app/push' === $route ) {
		return false === ( ( (array) $request->get_json_params() )['enabled'] ?? null ); // Apagar sus avisos.
	}
	return ! $off && (bool) preg_match( '#^/dox-pos/v1/counter/(unlock|lock)$#D', $route );
}

/**
 * Comprueba una llave ("id.secreto") contra la tabla de este sitio y contra su usuario.
 *
 * @param string $key   La llave.
 * @param string $route La ruta que pide: sin acceso a la app, un teléfono solo puede desconectarse a sí mismo.
 * @return array|WP_Error La fila del teléfono.
 */
function dox_pos_app_check_key( $key, $route = '' ) {
	global $wpdb;
	$bad = new WP_Error( 'dox_pos_app_key', __( 'This phone is no longer connected. Connect it again from the register.', 'dox-pos' ), array( 'status' => 401 ) );
	// No hay tope de intentos: adivinar un secreto de 256 bits no es posible, y un tope solo podría dejar
	// por fuera a una tienda o esconderle a un teléfono desconectado que lo está.
	if ( ! preg_match( '/^([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\.([A-Za-z0-9_-]{43})$/', $key, $m ) ) {
		return $bad;
	}
	$table = dox_pos_app_phones_table();
	$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', $table, $m[1] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $wpdb->last_error ) {
		return dox_pos_app_db_error();
	}
	if ( ! $row || ! hash_equals( $row['secret_hash'], hash( 'sha256', $m[2] ) ) || null !== $row['revoked_at'] || get_current_blog_id() !== (int) $row['blog_id'] ) {
		return $bad;
	}
	// Sin uso en mucho tiempo (un teléfono vendido o guardado en un cajón): hay que conectarlo de nuevo.
	if ( ( $row['last_used_at'] ?? $row['created_at'] ) < dox_pos_app_idle_cutoff() ) {
		dox_pos_app_expire(); // Queda revocada: no revive si después se alarga el plazo.
		return $bad;
	}
	// El usuario y quien lo conectó, en las mismas consultas que uno solo.
	cache_users( array_filter( array_unique( array( (int) $row['user_id'], (int) $row['created_by'] ) ) ) );
	$user = get_userdata( (int) $row['user_id'] );
	if ( ! $user && $wpdb->last_error ) {
		return dox_pos_app_db_error();
	}
	if ( ! $user || ! hash_equals( $row['pass_mark'], dox_pos_app_pass_mark( $user ) ) ) {
		return $bad;
	}
	if ( ! user_can( $user, DOX_POS_CAP ) || ( is_multisite() && ! is_user_member_of_blog( $user->ID ) ) ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Your user does not have access to the register.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	// Si lo conectó otra persona, vale mientras esa persona exista y todavía pueda conectarlo: un gerente borrado,
	// degradado o con otra contraseña no deja llaves vivas, y la llave no sube con un usuario que asciende por
	// encima de quien la dio.
	if ( ! dox_pos_app_maker_ok( $row, $user ) ) {
		return $wpdb->last_error ? dox_pos_app_db_error() : $bad;
	}
	// No es quien usa la app en esta tienda, o no es su teléfono. La llave sigue guardada por si vuelve a valer.
	if ( ! dox_pos_app_access( $user, $row['id'] ) ) {
		if ( $wpdb->last_error ) {
			return dox_pos_app_db_error();
		}
		if ( strtolower( untrailingslashit( $route ) ) !== dox_pos_app_own_route( $row ) ) {
			return dox_pos_app_access_error();
		}
		$row['leaving'] = true; // dox_pos_app_fence() no le deja otra cosa.
		return $row;
	}
	// El último uso se apunta como mucho cada 5 minutos.
	$now = time();
	if ( null === $row['last_used_at'] || strtotime( $row['last_used_at'] . ' UTC' ) < $now - 5 * MINUTE_IN_SECONDS ) {
		$wpdb->update( $table, array( 'last_used_at' => gmdate( 'Y-m-d H:i:s', $now ) ), array( 'id' => $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	return $row;
}

/**
 * La ruta con la que un teléfono se desconecta a sí mismo.
 *
 * @param array $row La fila del teléfono.
 * @return string
 */
function dox_pos_app_own_route( $row ) {
	return '/dox-pos/v1/app/devices/' . (int) $row['user_id'] . '/' . $row['id'];
}

/**
 * La fecha (UTC, como en la tabla) antes de la cual un teléfono sin usar ya no vale. Los días se cambian con
 * el filtro dox_pos_app_idle_days; 0 = nunca vence.
 *
 * @return string
 */
function dox_pos_app_idle_cutoff() {
	$days = (int) apply_filters( 'dox_pos_app_idle_days', DOX_POS_APP_IDLE_DAYS );
	return $days > 0 ? gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) : '1000-01-01 00:00:00';
}

/**
 * Que ninguna caché guarde lo que se le responde a la app: la llave no viaja en la cookie, así que una
 * caché de la API (LiteSpeed la trae) serviría a otro lo de este teléfono.
 */
function dox_pos_app_no_cache() {
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}
	do_action( 'litespeed_control_set_nocache', 'dox pos app' );
}

// Al terminar la petición de la caja: cabeceras sin caché y, si entró con llave, se acaba la sesión de esa
// llave (lo que otro plugin haga después ya no va como el usuario) y no sale ninguna cookie.
function dox_pos_app_close( $response, $server, $request ) {
	if ( ! dox_pos_app_is_route( $request->get_route() ) ) {
		return $response;
	}
	dox_pos_app_no_cache();
	if ( $response instanceof WP_HTTP_Response ) {
		$response->header( 'Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
	}
	if ( isset( $GLOBALS['dox_pos_app_phone'] ) && ! $server->is_dispatching() ) {
		if ( ! headers_sent() ) {
			header_remove( 'Set-Cookie' );
		}
		unset( $GLOBALS['dox_pos_app_phone'] );
		wp_set_current_user( 0 );
	}
	return $response;
}

// Si mientras tanto algo despacha por dentro una ruta que no es de la caja, la llave no la abre. Va lo
// primero y se repite antes de ejecutar la ruta, por si otro plugin pisa la respuesta. Y tampoco deja poner un
// PIN (la ruta es del Pro): daría la ficha de otra persona, con más permisos que los del teléfono.
function dox_pos_app_fence( $result, $unused, $request ) {
	// Comparada como busca WordPress la ruta (sin distinguir mayúsculas, y su "$" admite un salto de línea final).
	if ( isset( $GLOBALS['dox_pos_app_phone'] ) && ! dox_pos_app_till() && preg_match( '#^/+dox-pos/v1/+counter/+unlock[\s/\\\\]*$#i', (string) $request->get_route() ) ) {
		return new WP_Error( 'dox_pos_app_pin', __( 'A connected phone already works as its own user: it does not use the PIN.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	// Sin acceso a la app, el teléfono solo puede desconectarse a sí mismo.
	if ( ! empty( $GLOBALS['dox_pos_app_phone']['leaving'] ) && ( 'DELETE' !== $request->get_method() || strtolower( untrailingslashit( (string) $request->get_route() ) ) !== dox_pos_app_own_route( $GLOBALS['dox_pos_app_phone'] ) ) ) {
		return dox_pos_app_access_error();
	}
	if ( dox_pos_app_till_locked() && dox_pos_app_is_route( $request->get_route() ) && ! dox_pos_app_locked_allows( $request ) ) {
		return empty( $GLOBALS['dox_pos_app_phone']['off'] )
			? new WP_Error( 'dox_pos_pin', __( 'Enter your PIN to carry on.', 'dox-pos' ), array( 'status' => 423 ) )
			: new WP_Error( 'dox_pos_pin_apagado', __( 'This phone is a shared till and the PIN is off. Turn it on again in the store settings, or disconnect the phone and connect it again.', 'dox-pos' ), array( 'status' => 423 ) );
	}
	if ( ! isset( $GLOBALS['dox_pos_app_phone'] ) || dox_pos_app_is_route( $request->get_route() ) ) {
		return $result;
	}
	return new WP_Error( 'dox_pos_app_scope', __( 'This phone can only use the register.', 'dox-pos' ), array( 'status' => 403 ) );
}

/* --------------------------------------------------- El PIN del Pro */

/**
 * ¿La petición entró con la llave de un teléfono?
 *
 * @return bool
 */
function dox_pos_app_phone() {
	$phone = $GLOBALS['dox_pos_app_phone'] ?? null;
	return $phone && get_current_user_id() === (int) ( $phone['cashier'] ?? $phone['user_id'] );
}

/**
 * El PIN es para un equipo compartido con la sesión abierta. El teléfono conectado es de una persona y
 * ya demostró quién es, así que actúa como su usuario sin pedirlo, salvo que sea una caja compartida.
 *
 * @return bool
 */
function dox_pos_app_skips_pin() {
	return dox_pos_app_phone() && ! dox_pos_app_till();
}

function dox_pos_app_pin_active( $active ) {
	return $active && ! dox_pos_app_skips_pin();
}

// El Pro corta con 423 antes de llegar a la ruta (rest_pre_dispatch, 10 y 11): se levanta para el
// teléfono conectado, y para las rutas públicas de la conexión y de los avisos, que no tienen cajero.
function dox_pos_app_lift_pin( $result, $server, $request ) {
	if ( ! is_wp_error( $result ) || 'dox_pos_pin' !== $result->get_error_code() ) {
		return $result;
	}
	$route = strtolower( untrailingslashit( (string) $request->get_route() ) );
	if ( 0 !== strpos( $route, '/dox-pos/v1/' ) ) {
		return $result;
	}
	if ( dox_pos_app_till_locked() && dox_pos_app_locked_allows( $request ) ) {
		return null; // Lo propio de la app que la caja web no tiene: app/me y apagar los avisos.
	}
	return preg_match( '#^/dox-pos/v1/(app/(info|claim)|push/enroll)$#', $route ) || dox_pos_app_skips_pin() ? null : $result;
}

// El código es para quien lo pide. Un administrador que no usa la app lo pide para quien sí: así le enseña el
// QR a la persona que eligió.
function dox_pos_rest_app_code( WP_REST_Request $request ) {
	$uid  = (int) $request->get_param( 'user' );
	$me   = dox_pos_actor_id(); // Con PIN, quien lo puso; sin PIN, la sesión.
	$user = $me ? get_userdata( $me ) : null;
	if ( $user && ! dox_pos_app_granted( $user ) && dox_pos_app_can_choose() ) {
		$holder = dox_pos_app_holder();
		$user   = $holder['user'] ? get_userdata( $holder['user'] ) : $user;
	}
	// Quien nombra a alguien espera un código para esa persona: nunca se le da el de otra.
	if ( $user && $uid && $uid !== $user->ID && ! isset( $GLOBALS['dox_pos_app_phone'] ) ) {
		return new WP_Error( 'dox_pos_app_changed', __( 'Who uses the app has changed. Tap Retry.', 'dox-pos' ), array( 'status' => 409 ) );
	}
	$out = dox_pos_app_make_code( $user );
	return is_wp_error( $out ) ? $out : rest_ensure_response( $out );
}

/**
 * ¿La sesión abierta en este equipo es la de una caja, sin quien administra delante? La marca el Pro al poner un
 * PIN y sigue aunque la tienda se quede sin nadie con PIN: la cuenta abierta ahí no es la de quien está delante.
 *
 * @return bool
 */
function dox_pos_app_till_session() {
	return function_exists( 'dox_pos_pro_till_only_session' ) && dox_pos_pro_till_only_session();
}

/**
 * ¿Es un equipo compartido, del que no puede salir la llave de un teléfono?
 *
 * @return bool
 */
function dox_pos_app_shared_till() {
	return apply_filters( 'dox_pos_counter_pin_active', false ) || dox_pos_app_till_session();
}

/**
 * Hace en la caja el código del teléfono de una persona, con todas las comprobaciones: quién lo pide, para
 * quién y desde dónde.
 *
 * @param WP_User|null $user De quién queda el teléfono.
 * @return array|WP_Error
 */
function dox_pos_app_make_code( $user ) {
	// Los códigos se hacen en la caja: un teléfono no conecta otros (uno perdido no se reproduce).
	if ( isset( $GLOBALS['dox_pos_app_phone'] ) ) {
		return new WP_Error( 'dox_pos_app_code_web', __( 'Make the code in the register, not from a phone.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	// Con PIN la caja es compartida: un PIN visto por encima del hombro no puede volverse una llave que sirve
	// desde cualquier parte. Nadie crea códigos aquí; cada quien entra con su cuenta en su teléfono.
	if ( dox_pos_app_shared_till() ) {
		return new WP_Error( 'dox_pos_app_pin', __( 'This register asks for a PIN, so it does not make codes. Sign in with your own account on your phone.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	if ( '' === wp_get_session_token() ) {
		return new WP_Error( 'dox_pos_app_code_web', __( 'Make the code in the register, not from a phone.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$me = dox_pos_actor_id();
	if ( ! $me ) {
		return new WP_Error( 'dox_pos_pin', __( 'Enter your PIN to carry on.', 'dox-pos' ), array( 'status' => 423 ) );
	}
	if ( ! $user || $user->ID !== $me ) {
		// El QR de otra persona (una cajera): solo quien gestiona la tienda, y para alguien que pueda usar la caja.
		if ( ! dox_pos_app_can_manage() ) {
			return new WP_Error( 'dox_pos_sin_permiso', __( 'Your user does not have access to the register.', 'dox-pos' ), array( 'status' => 403 ) );
		}
		if ( ! $user || ! user_can( $user, DOX_POS_CAP ) ) {
			return new WP_Error( 'dox_pos_app_user', __( 'That user does not have access to the register.', 'dox-pos' ), array( 'status' => 400 ) );
		}
	}
	if ( ! dox_pos_app_allowed( $user ) ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'That user can do more than you, or more than the account this register is signed in with: they have to connect their own phone.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$status = dox_pos_app_status( $user );
	if ( ! $status['ok'] ) {
		return new WP_Error( 'dox_pos_app_' . $status['reason'], $status['message'], array( 'status' => 400 ) );
	}
	if ( ! dox_pos_app_can_take( $user ) ) {
		return dox_pos_app_access_error();
	}
	$code = dox_pos_app_new_code( $user->ID, '', $me );
	if ( is_wp_error( $code ) ) {
		return $code;
	}
	return array(
		'qr'         => dox_pos_app_qr_text( $code ),
		'expires_in' => DOX_POS_APP_QR_TTL,
		'user'       => $user->display_name,
	);
}

function dox_pos_rest_app_void() {
	dox_pos_app_void_codes( get_current_user_id(), true );
	return rest_ensure_response( array( 'ok' => true ) );
}

function dox_pos_rest_app_claim( WP_REST_Request $request ) {
	// Solo el cuerpo JSON: un código en la dirección quedaría en los registros del servidor.
	$b   = (array) $request->get_json_params();
	$out = dox_pos_app_claim( $b['code'] ?? '', $b['verifier'] ?? '', $b['device'] ?? '' );
	return is_wp_error( $out ) ? $out : rest_ensure_response( $out );
}

function dox_pos_rest_app_me() {
	$phone  = $GLOBALS['dox_pos_app_phone'] ?? null;
	$till   = dox_pos_app_till();
	$locked = dox_pos_app_till_locked();
	$off    = $till && ! empty( $phone['off'] );
	$user   = $phone ? get_userdata( (int) $phone['user_id'] ) : wp_get_current_user();
	$cfg    = new stdClass(); // Bloqueada no va ninguna configuración.
	if ( ! $locked ) {
		// El Pro arma la pantalla "bloqueada" leyendo su ajuste del PIN, sin pasar por el filtro: al teléfono
		// que no lo pide hay que darle la configuración de su usuario, no la de una caja sin desbloquear.
		$no_pin = dox_pos_app_skips_pin();
		if ( $no_pin ) {
			add_filter( 'option_dox_pos_counter_pro', 'dox_pos_app_without_pin' );
		}
		$cfg = dox_pos_js_config(); // La misma configuración que recibe la caja del navegador...
		if ( $no_pin ) {
			remove_filter( 'option_dox_pos_counter_pro', 'dox_pos_app_without_pin' );
		}
		// ...sin lo que solo sirve con la sesión del navegador ni lo de las cuentas y ajustes de quien administra.
		unset( $cfg['nonce'], $cfg['logout'], $cfg['license_state'], $cfg['license_settings_url'], $cfg['account_url'], $cfg['ai_settings_url'] );
	}
	$who = $till && ! $locked ? wp_get_current_user() : null;
	return rest_ensure_response(
		array(
			// La cuenta del teléfono. En una caja compartida solo su id (con él se desconecta): quien atiende va en phone.
			'user'  => array(
				'id'    => $user->ID,
				'login' => $till ? '' : $user->user_login,
				'name'  => $till ? '' : $user->display_name,
			),
			'site'  => dox_pos_app_site_info(),
			'cfg'   => $cfg,
			'push'  => $locked ? array( 'available' => false, 'enabled' => false ) : dox_pos_push_me(), // Los avisos de venta de ESTE teléfono (includes/push.php).
			'phone' => array(
				'shared'  => $phone && '' !== (string) ( $phone['shared'] ?? '' ), // La marca, tenga efecto o no.
				'pin'     => $till && ! $off,                                     // ¿Pide el PIN ahora?
				'locked'  => $locked ? ( $off ? 'off' : 'pin' ) : '',             // '' abierta, 'pin' lo pide, 'off' no se puede pedir.
				'cashier' => $who ? array( 'id' => $who->ID, 'name' => $who->display_name ) : null,
			),
		)
	);
}

/**
 * Marca este teléfono como caja compartida o le quita la marca. Ponerla, solo su usuario. Quitarla en una caja que
 * ya pide PIN, solo con el PIN de quien podría conectarle el teléfono a ese usuario: él mismo, o quien gestiona la
 * tienda y lo cubre. Cada cambio deja sin valor las fichas anteriores.
 */
function dox_pos_rest_app_shared( WP_REST_Request $request ) {
	global $wpdb;
	if ( ! dox_pos_app_phone() ) {
		return new WP_Error( 'dox_pos_app_shared', __( 'This is changed from the phone itself.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$on = ( (array) $request->get_json_params() )['on'] ?? null;
	if ( ! is_bool( $on ) ) {
		return new WP_Error( 'dox_pos_app_shared', __( 'Say whether the phone is a shared till or not.', 'dox-pos' ), array( 'status' => 400 ) );
	}
	$row   = $GLOBALS['dox_pos_app_phone'];
	$owner = get_userdata( (int) $row['user_id'] );
	if ( $on ) {
		if ( ! dox_pos_app_can_share() ) {
			return new WP_Error( 'dox_pos_app_shared', __( 'To share this phone, first turn on the cashier PIN in the register.', 'dox-pos' ), array( 'status' => 409 ) );
		}
		if ( get_current_user_id() !== $owner->ID ) {
			return new WP_Error( 'dox_pos_sin_permiso', __( 'Only the person this phone belongs to can share it.', 'dox-pos' ), array( 'status' => 403 ) );
		}
	} elseif ( dox_pos_app_till() && ! dox_pos_app_can_connect( wp_get_current_user(), $owner ) ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Only the PIN of this phone\'s user, or of a manager who can do everything they can, stops sharing it. You can also disconnect the phone and connect it again.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$mark = $on ? wp_generate_password( 20, false ) : '';
	if ( false === $wpdb->update( dox_pos_app_phones_table(), array( 'shared' => $mark ), array( 'id' => $row['id'] ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return dox_pos_app_db_error();
	}
	return rest_ensure_response( array( 'shared' => $on ) );
}

/**
 * Los ajustes del Mostrador del Pro con el PIN apagado, solo mientras se arma la configuración del teléfono.
 */
function dox_pos_app_without_pin( $settings ) {
	if ( is_array( $settings ) ) {
		$settings['pin_on'] = false;
	}
	return $settings;
}

/**
 * ¿Puede quien está en la caja elegir quién usa la app? Un administrador: la cuenta abierta en el equipo y, con
 * PIN, también quien lo puso. Nunca desde un teléfono.
 *
 * @return bool
 */
function dox_pos_app_can_choose() {
	return ! isset( $GLOBALS['dox_pos_app_phone'] ) && ! dox_pos_app_till_session() && current_user_can( 'manage_options' ) && dox_pos_actor_can( 'manage_options' );
}

function dox_pos_rest_app_holder( WP_REST_Request $request ) {
	if ( ! dox_pos_app_can_choose() ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Your user does not have access to the register.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$user = get_userdata( (int) $request->get_param( 'user' ) );
	if ( ! $user || ! user_can( $user, DOX_POS_CAP ) || ( is_multisite() && ! is_user_member_of_blog( $user->ID ) ) ) {
		return new WP_Error( 'dox_pos_app_user', __( 'That person does not have access to the register.', 'dox-pos' ), array( 'status' => 400 ) );
	}
	$done = dox_pos_app_set_holder( $user->ID );
	return is_wp_error( $done ) ? $done : rest_ensure_response(
		array(
			'holder' => array(
				'id'   => $user->ID,
				'name' => $user->display_name,
			),
		)
	);
}

/**
 * Lo que la ventana del QR necesita saber al abrirse para guardar su sitio a cada cosa y no crecer cuando
 * llega la respuesta. Solo decide huecos: lo que se enseña y lo que se puede lo dice app/devices.
 *
 * @return array{choose:bool,holder:string,pin:bool,name:string,phones:int,pro:string,badges:string,lang:string,site:string,no:bool,invite:bool}
 */
function dox_pos_app_window_hints() {
	$me     = get_userdata( dox_pos_actor_id() );
	$pin    = (bool) dox_pos_app_shared_till();
	$manage = $me && ! dox_pos_app_granted( $me ) && dox_pos_app_can_manage(); // Las mismas condiciones que app/devices.
	$choose = $manage && dox_pos_app_can_choose();
	$saved  = $manage ? dox_pos_app_holder() : array( 'user' => 0 );
	$holder = $saved['user'] ? get_userdata( $saved['user'] ) : null;
	$phones = 0;
	foreach ( array_unique( array_filter( array( $me ? $me->ID : 0, $holder ? $holder->ID : 0 ) ) ) as $id ) {
		$phones += count( dox_pos_app_devices( $id ) );
	}
	$es    = 0 === strpos( determine_locale(), 'es' );
	$plans = $es ? 'https://doxstudio.com/es/caja-dox-pos/#pricing' : dox_pos_site_url( 'pricing' );
	return array(
		'choose' => $choose,
		'holder' => $choose && $holder ? $holder->display_name : '',
		'pin'    => $pin,
		'name'   => $choose && $holder ? $holder->display_name : ( $me ? $me->display_name : '' ), // De quién es el código.
		'phones' => $phones,
		'pro'    => $choose && ! dox_pos_pro_active() ? $plans : '', // A dónde lleva "Ver Dox POS Pro": solo a quien puede elegir y no lo tiene.
		'badges' => DOX_POS_URL . 'assets/badges/',
		'lang'   => $es ? 'es' : 'en', // Las insignias de las tiendas traen el texto dibujado.
		'no'     => ! $pin && ( ! $me || ! dox_pos_app_can_connect_here( $me ) ), // No puede conectar: se le dice por qué antes de mandarlo a bajar la app.
		'site'   => preg_replace( '#^https?://#i', '', untrailingslashit( home_url() ) ), // La dirección que se escribe en la app.
		'invite' => ! $phones && ! $pin && $me && dox_pos_app_invite_due( $me ),
	);
}

/**
 * ¿Se le avisa a esta persona, al abrir la caja, de que hay app? Una sola vez, y solo a quien puede conectarla:
 * a una cajera sin acceso el aviso la llevaría a un "no puedes". En una caja con PIN no sale (la mira otra gente).
 *
 * @param WP_User $user La persona.
 * @return bool
 */
function dox_pos_app_invite_due( $user ) {
	return ! get_user_meta( $user->ID, 'dox_pos_app_invite_closed', true ) && dox_pos_app_can_connect_here( $user );
}

// ¿Puede conectar un teléfono desde esta caja, el suyo o el de quien elija?
function dox_pos_app_can_connect_here( $user ) {
	if ( ! dox_pos_app_can_take( $user ) && ! dox_pos_app_can_choose() ) {
		return false;
	}
	$status = dox_pos_app_status( $user );
	return ! empty( $status['ok'] );
}

// Verla cuenta como cerrarla: una marca en el usuario, como el aviso de idiomas y monedas.
add_action( 'dox_pos_rest_routes', 'dox_pos_app_invite_route', 5, 1 );
function dox_pos_app_invite_route( $ns ) {
	register_rest_route(
		$ns,
		'/notices/app',
		array(
			'methods'             => WP_REST_Server::CREATABLE,
			'callback'            => 'dox_pos_rest_app_invite_close',
			'permission_callback' => static function () {
				return is_user_logged_in() && current_user_can( DOX_POS_CAP ); // También quien solo cobra en el Mostrador: solo marca su propio usuario.
			},
		)
	);
}

function dox_pos_rest_app_invite_close() {
	$me = dox_pos_actor_id();
	if ( ! $me || dox_pos_app_shared_till() ) { // En una caja con PIN no sale: no hay nada que apuntar.
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Your user does not have access to the register.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	update_user_meta( $me, 'dox_pos_app_invite_closed', 1 );
	return rest_ensure_response( array( 'ok' => true ) );
}

function dox_pos_rest_app_devices() {
	$me     = dox_pos_actor_id();
	$self   = $me ? get_userdata( $me ) : null;
	$pin    = (bool) dox_pos_app_shared_till();
	$ids    = array( $me );
	$holder = null;
	$people = array();
	// Quien administra ve también el teléfono del titular, y un administrador puede elegir a otro. A quien deja
	// entrar un añadido no le hace falta nada de eso.
	if ( $self && ! dox_pos_app_granted( $self ) && dox_pos_app_can_manage() ) {
		$saved  = dox_pos_app_holder();
		$user   = $saved['user'] ? get_userdata( $saved['user'] ) : null;
		$holder = array(
			'id'   => $user ? $user->ID : 0,
			'name' => $user ? $user->display_name : '',
		);
		if ( $user ) {
			$ids[] = $user->ID;
		}
		if ( dox_pos_app_can_choose() ) {
			$found = get_users(
				array(
					'capability' => DOX_POS_CAP,
					'fields'     => 'ID',
					'number'     => 200,
				)
			);
			foreach ( array_unique( array_merge( $ids, array_map( 'intval', $found ) ) ) as $id ) {
				$u = get_userdata( $id );
				if ( $u && user_can( $u, DOX_POS_CAP ) && ( ! is_multisite() || is_user_member_of_blog( $id ) ) ) {
					$people[] = array(
						'id'   => (int) $id,
						'name' => $u->display_name,
					);
				}
			}
		}
	}
	$out = array();
	foreach ( array_unique( $ids ) as $id ) {
		$devices = dox_pos_app_devices( $id );
		foreach ( $devices as $i => $d ) { // También está en pausa el de quien hoy no usa la app en esta tienda.
			$devices[ $i ]['paused'] = $d['paused'] || ! dox_pos_app_access( get_userdata( $id ), $d['uuid'] );
		}
		if ( $devices ) {
			$out[] = array(
				'user'    => $id,
				'name'    => get_userdata( $id )->display_name,
				'devices' => $devices,
			);
		}
	}
	return rest_ensure_response(
		array(
			'me'      => $me,
			'users'   => $out,
			'holder'  => $holder, // null: no le toca verlo.
			'choices' => $people, // A quién se puede elegir; vacío si no puede.
			'team'    => $people && ! dox_pos_pro_active(), // El aviso de que el equipo va con el Pro.
			'no'      => ! $pin && ( ! $self || ! dox_pos_app_can_connect_here( $self ) ),
			'pin'     => $pin, // La caja pide PIN: no se crean códigos y el QR lleva solo la dirección.
			'address' => dox_pos_app_qr_text(),
		)
	);
}

function dox_pos_rest_app_disconnect( WP_REST_Request $request ) {
	$done = dox_pos_app_disconnect( (int) $request['user'], (string) $request['uuid'] );
	return is_wp_error( $done ) ? $done : rest_ensure_response( array( 'ok' => true ) );
}

/**
 * Desconecta un teléfono: el propio, o el de otra persona si quien está en la caja gestiona la tienda y puede
 * todo lo que ella.
 *
 * @param int    $uid  De quién es.
 * @param string $uuid El teléfono.
 * @return true|WP_Error
 */
function dox_pos_app_disconnect( $uid, $uuid ) {
	global $wpdb;
	if ( dox_pos_actor_id() !== $uid && ! dox_pos_app_can_manage() ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'Your user does not have access to the register.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$target = get_userdata( $uid );
	if ( $target && ! ( dox_pos_app_covers( wp_get_current_user(), $target ) && dox_pos_app_covers( dox_pos_actor(), $target ) ) ) {
		return new WP_Error( 'dox_pos_sin_permiso', __( 'That user can do more than you, or more than the account this register is signed in with: they have to disconnect their own phone.', 'dox-pos' ), array( 'status' => 403 ) );
	}
	$done = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE id = %s AND user_id = %d AND revoked_at IS NULL', dox_pos_app_phones_table(), gmdate( 'Y-m-d H:i:s' ), $uuid, $uid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( ! $done ) {
		return new WP_Error( 'dox_pos_app_device', __( 'That phone is no longer connected.', 'dox-pos' ), array( 'status' => 404 ) );
	}
	do_action( 'dox_pos_app_phones_changed' );
	return true;
}

/* ------------------------------------------------- "Conectar este teléfono" */

/**
 * Firma algo de la petición pendiente con las claves del sitio.
 */
function dox_pos_app_sign( $value ) {
	return hash_hmac( 'sha256', 'dox_pos_app|' . $value, wp_salt( 'auth' ) );
}

/**
 * La huella de una petición (state y challenge): marca la sesión que se abre con ella pendiente y ata el
 * formulario de "Conectar este teléfono" a lo que se enseñó.
 *
 * @param array $pending Lo de dox_pos_app_pending().
 * @return string
 */
function dox_pos_app_request_id( $pending ) {
	return dox_pos_app_sign( 'request|' . $pending['state'] . '.' . $pending['challenge'] );
}

/**
 * La petición guardada en la cookie, con la hora en que empezó firmada. A los 15 minutos ya no cuenta,
 * diga lo que diga el navegador.
 *
 * @return array{state:string,challenge:string,since:int}|null
 */
function dox_pos_app_read_pending() {
	$raw = isset( $_COOKIE['dox_pos_app'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['dox_pos_app'] ) ) : '';
	if ( ! preg_match( '/^([A-Za-z0-9_-]{8,128})\.([A-Za-z0-9_-]{43})\.(\d{10})\.([0-9a-f]{64})$/', $raw, $m ) ) {
		return null;
	}
	if ( ! hash_equals( dox_pos_app_sign( 'cookie|' . $m[1] . '.' . $m[2] . '.' . $m[3] ), $m[4] ) || time() - (int) $m[3] > 15 * MINUTE_IN_SECONDS ) {
		return null;
	}
	$pending = array(
		'state'     => $m[1],
		'challenge' => $m[2],
		'since'     => (int) $m[3],
	);
	return dox_pos_app_consumed( $pending ) ? null : $pending;
}

/**
 * ¿Ya se decidió sobre esta petición (conectar, cancelar o seguir en la caja)? Reponer la cookie o volver
 * a abrir la misma dirección no la revive.
 *
 * @param array $pending Lo de dox_pos_app_pending().
 * @return bool
 */
function dox_pos_app_consumed( $pending ) {
	global $wpdb;
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE request = %s', dox_pos_app_table(), dox_pos_app_request_id( $pending ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Gasta la petición: la olvida el navegador y queda apuntada en la tabla (con el código que dio, si dio uno).
 * Si dio un código, la sesión abierta para ella conserva la marca y se cierra cuando el teléfono lo canjea
 * (dox_pos_app_claim): antes no, porque cerrarla anula el código. Si no, se le quita y sigue como una normal.
 *
 * @param array $pending Lo de dox_pos_app_pending().
 * @param bool  $given   Si dio un código.
 */
function dox_pos_app_consume( $pending, $given = false ) {
	global $wpdb;
	if ( ! dox_pos_app_consumed( $pending ) ) { // Cancelar o seguir: queda la fila, sin código que canjear.
		$now = time();
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			dox_pos_app_table(),
			array(
				'code_hash'  => hash( 'sha256', random_bytes( 32 ) ),
				'request'    => dox_pos_app_request_id( $pending ),
				'created_at' => gmdate( 'Y-m-d H:i:s', $now ),
				'expires_at' => gmdate( 'Y-m-d H:i:s', $now + 15 * MINUTE_IN_SECONDS ),
				'used_at'    => gmdate( 'Y-m-d H:i:s', $now ),
			)
		);
	}
	$manager = WP_Session_Tokens::get_instance( get_current_user_id() );
	$token   = wp_get_session_token();
	$session = $token ? $manager->get( $token ) : null;
	if ( ! $given && isset( $session['dox_pos_app'] ) ) {
		unset( $session['dox_pos_app'] );
		$manager->update( $token, $session );
	}
	dox_pos_app_forget_pending();
}

// La sesión que se abre con una petición de la app pendiente queda marcada: con el PIN, solo ella conecta.
function dox_pos_app_mark_session( $info ) {
	$pending = dox_pos_app_read_pending();
	if ( $pending ) {
		$info['dox_pos_app'] = dox_pos_app_request_id( $pending );
	}
	return $info;
}

/**
 * La petición de la app que espera a que la persona entre: state y code_challenge. Llega en la URL
 * (?app=connect) y se guarda en una cookie corta, porque entrar (con contraseña o con código por
 * correo) recarga la caja sin los parámetros. Volver a abrir la misma dirección conserva la hora.
 *
 * @return array{state:string,challenge:string,since:int}|null
 */
function dox_pos_app_pending() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Solo se lee qué pide la app; lo que escribe va con nonce.
	if ( isset( $_GET['app'] ) && 'connect' === $_GET['app'] ) {
		$state     = sanitize_text_field( wp_unslash( $_GET['state'] ?? '' ) );
		$challenge = sanitize_text_field( wp_unslash( $_GET['challenge'] ?? '' ) );
		// phpcs:enable
		if ( ! preg_match( '/^[A-Za-z0-9_-]{8,128}$/', $state ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $challenge ) ) {
			return null; // Sin PKCE no se conecta por aquí: lo pide la app, nunca un enlace suelto.
		}
		$old   = dox_pos_app_read_pending();
		$since = $old && $old['state'] === $state && $old['challenge'] === $challenge ? $old['since'] : time();
		$value = $state . '.' . $challenge . '.' . $since;
		$value .= '.' . dox_pos_app_sign( 'cookie|' . $value );
		setcookie(
			'dox_pos_app',
			$value,
			array(
				'expires'  => $since + 15 * MINUTE_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE['dox_pos_app'] = $value;
	}
	return dox_pos_app_read_pending();
}

function dox_pos_app_forget_pending() {
	setcookie(
		'dox_pos_app',
		'',
		array(
			'expires'  => time() - HOUR_IN_SECONDS,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		)
	);
	unset( $_COOKIE['dox_pos_app'] );
}

/**
 * Con la sesión abierta y una petición de la app pendiente: pregunta si se conecta, y al confirmar
 * vuelve a la app con el código. Pinta su propia página y termina; si no hay nada pendiente, vuelve.
 *
 * @param array $pending Lo de dox_pos_app_pending().
 */
function dox_pos_app_connect_screen( $pending ) {
	if ( ! headers_sent() ) { // Nadie mete esta pantalla en un marco ni se lleva su dirección.
		header( 'X-Frame-Options: DENY' );
		header( "Content-Security-Policy: frame-ancestors 'none'", false );
		header( 'Referrer-Policy: no-referrer' );
	}
	$user   = wp_get_current_user();
	$status = dox_pos_app_status( $user );
	$back   = '';
	$error  = $status['ok'] ? '' : $status['message'];
	// Con el PIN del Pro, la sesión abierta puede ser la del equipo compartido y no la de quien está
	// delante: solo se conecta con una sesión abierta después de que la app lo pidiera (usuario y clave,
	// o código por correo).
	if ( $status['ok'] && dox_pos_app_shared_till() ) {
		$session = WP_Session_Tokens::get_instance( $user->ID )->get( wp_get_session_token() );
		if ( (int) ( $session['login'] ?? 0 ) < $pending['since'] || ( $session['dox_pos_app'] ?? '' ) !== dox_pos_app_request_id( $pending ) ) {
			$error        = __( 'This register asks for a PIN, so sign in again to connect this phone. Tap "Use another account" and sign in with your own.', 'dox-pos' );
			$status['ok'] = false;
		}
	}
	if ( $status['ok'] && ! dox_pos_app_can_take( $user ) ) {
		$error        = dox_pos_app_access_error()->get_error_message();
		$status['ok'] = false;
	}
	$choice = isset( $_POST['dox_pos_app'] ) ? sanitize_key( wp_unslash( $_POST['dox_pos_app'] ) ) : '';
	if ( '' !== $choice ) {
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), 'dox_pos_app_connect' ) ) {
			$error = __( 'The page expired. Please try again.', 'dox-pos' );
		} elseif ( 'stay' === $choice ) { // Seguir en la caja: se olvida lo que pidió la app.
			dox_pos_app_consume( $pending );
			wp_safe_redirect( dox_pos_url() );
			exit;
		} elseif ( ! hash_equals( dox_pos_app_request_id( $pending ), sanitize_text_field( wp_unslash( $_POST['app_request'] ?? '' ) ) ) ) {
			$error = __( 'The page expired. Please try again.', 'dox-pos' ); // El formulario era de otra petición.
		} elseif ( 'cancel' === $choice ) {
			$back = DOX_POS_APP_SCHEME . '://connected?' . http_build_query(
				array(
					'error' => 'cancelled',
					'state' => $pending['state'],
				),
				'',
				'&',
				PHP_QUERY_RFC3986
			);
		} elseif ( 'connect' === $choice && $status['ok'] ) {
			$code = dox_pos_app_new_code( $user->ID, $pending['challenge'], 0, dox_pos_app_request_id( $pending ) );
			if ( is_wp_error( $code ) ) {
				$error = $code->get_error_message();
			} else {
				$back = DOX_POS_APP_SCHEME . '://connected?' . http_build_query(
					array(
						'code'  => $code,
						'state' => $pending['state'],
						'site'  => home_url( '/' ),
					),
					'',
					'&',
					PHP_QUERY_RFC3986
				);
			}
		}
		if ( $back ) {
			dox_pos_app_consume( $pending, 'connect' === $choice );
		}
	}
	$logo  = dox_pos_logo_url();
	$brand = dox_pos_brand_name();
	include DOX_POS_PATH . 'templates/app-connect.php';
	exit;
}
