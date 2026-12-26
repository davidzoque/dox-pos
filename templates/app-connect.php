<?php
/**
 * "Conectar este teléfono": la pantalla que ve quien abrió la caja desde la app, ya con la sesión.
 *
 * Variables que vienen de dox_pos_app_connect_screen():
 * - array   $pending La petición de la app (ata el formulario a ella).
 * - WP_User $user  Quién va a quedar conectado.
 * - string  $error Por qué no se puede conectar (sin HTTPS, contraseñas de aplicación apagadas...).
 * - string  $back  El enlace de vuelta a la app, cuando ya decidió (conectar o cancelar).
 * - string  $logo, $brand
 *
 * @package DoxPos
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
dox_pos_enqueue_caja();
?>
<!doctype html>
<html <?php language_attributes(); ?> data-theme="<?php echo esc_attr( dox_pos_appearance() ); ?>">
<head>
<?php dox_pos_head(); ?>
<?php if ( $back ) : ?>
<meta http-equiv="refresh" content="0;url=<?php echo esc_url( $back, array( DOX_POS_APP_SCHEME ) ); ?>">
<?php endif; ?>
</head>
<body class="login-body">
<main class="lg">
	<div class="lg-card una">
		<aside class="lg-marca">
			<span class="lg-logo">
				<?php if ( $logo ) : ?>
					<img src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $brand ); ?>">
				<?php else : ?>
					<span><?php echo esc_html( $brand ); ?></span>
				<?php endif; ?>
				<span class="cajita"><?php echo esc_html( dox_pos_screen_name() ); ?></span>
			</span>
		</aside>
		<?php if ( $back ) : ?>
			<div class="lg-form">
				<h1><?php esc_html_e( 'Back to the app', 'dox-pos' ); ?></h1>
				<p class="lg-sub"><?php esc_html_e( 'If the app does not open by itself, tap the button.', 'dox-pos' ); ?></p>
				<a class="go" href="<?php echo esc_url( $back, array( DOX_POS_APP_SCHEME ) ); ?>"><?php esc_html_e( 'Open the app', 'dox-pos' ); ?></a>
			</div>
		<?php else : ?>
			<form class="lg-form" method="post" action="<?php echo esc_url( dox_pos_url() ); ?>">
				<h1><?php esc_html_e( 'Connect this phone', 'dox-pos' ); ?></h1>
				<?php if ( $error ) : ?>
					<p class="lg-aviso mal" role="alert"><span><?php echo esc_html( $error ); ?></span></p>
				<?php else : ?>
					<p class="lg-sub">
						<?php
						/* translators: 1: the user's name, 2: the shop's name */
						echo esc_html( sprintf( __( 'The Dox POS app will use the register as %1$s, at %2$s. You can disconnect this phone at any time from the phone button at the top of the register.', 'dox-pos' ), $user->display_name, $brand ) );
						?>
					</p>
					<p class="lg-sub"><?php esc_html_e( 'Continue only if you opened this page from the Dox POS app, on this phone.', 'dox-pos' ); ?></p>
				<?php endif; ?>
				<?php wp_nonce_field( 'dox_pos_app_connect' ); ?>
				<input type="hidden" name="app_request" value="<?php echo esc_attr( dox_pos_app_request_id( $pending ) ); ?>">
				<?php if ( ! $error ) : ?>
					<button class="go" type="submit" name="dox_pos_app" value="connect"><?php esc_html_e( 'Connect', 'dox-pos' ); ?></button>
				<?php endif; ?>
				<button class="lg-sec" type="submit" name="dox_pos_app" value="cancel"><?php esc_html_e( 'Cancel', 'dox-pos' ); ?></button>
				<button class="lg-sec" type="submit" name="dox_pos_app" value="stay"><?php esc_html_e( 'Keep using the register', 'dox-pos' ); ?></button>
				<a class="lg-ayuda" href="<?php echo esc_url( dox_pos_logout_url() ); ?>"><?php esc_html_e( 'Use another account', 'dox-pos' ); ?></a>
			</form>
		<?php endif; ?>
	</div>
</main>
</body>
</html>
