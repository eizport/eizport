<?php
/**
 * Must-use plugin of a Playground .zip whose landing page isn't the home
 * page: the first front-end visit to the home page goes to it. The
 * Playground CLI (`server`, `start`) ignores the blueprint's landingPage and
 * opens the site's root; playground.wordpress.net and the directory's Live
 * Preview open the landing page itself, which marks the visitor as landed.
 * Once per browser (a cookie), so the home page stays reachable. Acts only
 * inside Playground (/internal/shared exists only in its PHP filesystem).
 * Playground\blueprint() writes it to wp-content/mu-plugins/ with the
 * landing path in place of the placeholder; it stays, as the site's own.
 *
 * @package Eizport
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'template_redirect',
	function () {
		$landing = '/'; // Placeholder: the landing path.
		if ( ! is_dir( '/internal/shared' ) || '/' === $landing || isset( $_COOKIE['eizport_landed'] ) ) {
			return;
		}
		setcookie( 'eizport_landed', '1', 0, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN );
		if ( is_front_page() ) {
			wp_safe_redirect( home_url( $landing ) );
			exit;
		}
	},
	1 // Before redirect_canonical(), which ends a landing page's first request (?pagename= to its permalink).
);
