<?php
/**
 * Plugin Name:       Neuro AI Chatbot
 * Plugin URI:        https://siteneuro.com/neuro
 * Description:       Neuro, the AI chatbot for small business: answers your visitors from your own website, day and night, and sends you the leads. Connect in one click.
 * Version:           1.0.4
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            SiteNeuro
 * Author URI:        https://siteneuro.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       neuro-ai-chatbot
 *
 * Spec 021 T1.13 (WordPress.org slug: neuro-ai-chatbot). What it does, and nothing else:
 *  - "Connect Neuro": sends the admin to siteneuro.com to sign in and approve, gets a
 *    one-time code back on this settings page (checked against a WordPress nonce) and
 *    swaps it server-to-server for the site's public key and a push secret.
 *  - Adds the Neuro widget script to the front end (never to wp-admin).
 *  - Tells Neuro when a public post or page is published, updated or unpublished, so it
 *    re-reads only what changed. Each notice is signed with the push secret.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'NEURO_AI_BASE' ) ) {
	define( 'NEURO_AI_BASE', 'https://siteneuro.com' );
}
define( 'NEURO_AI_VERSION', '1.0.4' );
define( 'NEURO_AI_SLUG', 'neuro-ai-chatbot' );

/** The site's public key, or '' when not connected. */
function neuro_ai_site_key() {
	$key = (string) get_option( 'neuro_ai_site_key', '' );
	return preg_match( '/^pk_[A-Za-z0-9_-]{22}$/', $key ) ? $key : '';
}

function neuro_ai_settings_url() {
	return admin_url( 'options-general.php?page=' . NEURO_AI_SLUG );
}

// ---- the widget on the front end -----------------------------------------------------

/**
 * A page builder or the Customizer showing the page to the owner while they edit it.
 * These render the front end, so without this the chat button (and its invitation)
 * would sit on top of the page being designed, and the owner's clicks would count as
 * visitor chats.
 */
function neuro_ai_is_builder_preview() {
	if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
		return true;
	}
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only read, to stay out of the way.
	foreach ( array( 'elementor-preview', 'fl_builder', 'et_fb', 'bricks', 'ct_builder', 'brizy-edit-iframe', 'vcv-editable', 'vc_editable', 'tve' ) as $arg ) {
		if ( isset( $_GET[ $arg ] ) ) {
			return true;
		}
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	return false;
}

function neuro_ai_enqueue() {
	$key = neuro_ai_site_key();
	if ( '' === $key || is_admin() || neuro_ai_is_builder_preview() ) {
		return;
	}
	// phpcs:disable WordPress.WP.EnqueuedResourceParameters.MissingVersion -- versioned by its server; see below.
	wp_enqueue_script(
		'neuro-ai-widget',
		NEURO_AI_BASE . '/neuro.js',
		array(),
		null, // The script is versioned by its server; a ?ver= would defeat its short cache.
		array(
			'in_footer' => true,
			'strategy'  => 'async',
		)
	);
	// phpcs:enable WordPress.WP.EnqueuedResourceParameters.MissingVersion
}
add_action( 'wp_enqueue_scripts', 'neuro_ai_enqueue' );

/** The widget reads its site key from a data attribute on its own script tag. */
function neuro_ai_script_tag( $tag, $handle ) {
	if ( 'neuro-ai-widget' !== $handle ) {
		return $tag;
	}
	$key = neuro_ai_site_key();
	if ( '' === $key || false !== strpos( $tag, 'data-site-key' ) ) {
		return $tag;
	}
	return str_replace( '<script ', '<script data-site-key="' . esc_attr( $key ) . '" ', $tag );
}
add_filter( 'script_loader_tag', 'neuro_ai_script_tag', 10, 2 );

// ---- signed calls to Neuro -----------------------------------------------------------

/** Signature Neuro checks: HMAC-SHA256(secret, "<timestamp>.<body>"), hex. */
function neuro_ai_sign( $secret, $timestamp, $body ) {
	return hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
}

function neuro_ai_signed_post( $path, $payload, $blocking = false ) {
	$key    = neuro_ai_site_key();
	$secret = (string) get_option( 'neuro_ai_push_secret', '' );
	if ( '' === $key || '' === $secret ) {
		return null;
	}
	$body = wp_json_encode( $payload );
	$ts   = (string) time();
	return wp_remote_post(
		NEURO_AI_BASE . '/api/neuro/v1/sites/' . rawurlencode( $key ) . $path,
		array(
			'timeout'  => $blocking ? 10 : 2,
			'blocking' => $blocking,
			'headers'  => array(
				'Content-Type'      => 'application/json',
				'X-Neuro-Timestamp' => $ts,
				'X-Neuro-Signature' => neuro_ai_sign( $secret, $ts, $body ),
			),
			'body'     => $body,
		)
	);
}

// ---- "this page changed" -------------------------------------------------------------

/** Which notice a status change is worth, or '' for none (drafts, private, revisions). */
function neuro_ai_change_event( $new_status, $old_status ) {
	if ( 'publish' === $new_status ) {
		return 'publish' === $old_status ? 'updated' : 'published';
	}
	if ( 'publish' === $old_status ) {
		return 'unpublished';
	}
	return '';
}

/**
 * The address the post has (or had) while public. Once unpublished, WordPress gives a
 * draft or private post a ?p=123 link and a trashed one a "…__trashed" slug, neither of
 * which is the page Neuro read, so build the link as if it were still published.
 */
function neuro_ai_public_url( $post ) {
	if ( 'publish' === $post->post_status ) {
		return get_permalink( $post );
	}
	$public              = clone $post;
	$public->post_status = 'publish';
	$public->post_name   = preg_replace( '/__trashed$/', '', (string) $public->post_name );
	return get_permalink( $public );
}

function neuro_ai_post_changed( $new_status, $old_status, $post ) {
	if ( ! $post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
		return;
	}
	if ( ! is_post_type_viewable( $post->post_type ) || 'attachment' === $post->post_type ) {
		return;
	}
	$event = neuro_ai_change_event( $new_status, $old_status );
	if ( '' === $event ) {
		return;
	}
	$url = neuro_ai_public_url( $post );
	if ( $url ) {
		neuro_ai_signed_post( '/wordpress/changed', array( 'url' => $url, 'event' => $event ) );
	}
}
add_action( 'transition_post_status', 'neuro_ai_post_changed', 10, 3 );

// ---- settings page -------------------------------------------------------------------

function neuro_ai_menu() {
	add_options_page(
		__( 'Neuro AI Chatbot', 'neuro-ai-chatbot' ),
		__( 'Neuro', 'neuro-ai-chatbot' ),
		'manage_options',
		NEURO_AI_SLUG,
		'neuro_ai_render_settings'
	);
}
add_action( 'admin_menu', 'neuro_ai_menu' );

function neuro_ai_plugin_links( $links ) {
	array_unshift( $links, '<a href="' . esc_url( neuro_ai_settings_url() ) . '">' . esc_html__( 'Settings', 'neuro-ai-chatbot' ) . '</a>' );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'neuro_ai_plugin_links' );

/** The way back from siteneuro.com: ?neuro_code=…&neuro_state=<nonce>. */
function neuro_ai_handle_return() {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the nonce is neuro_state, verified below before anything is used.
	if ( ! isset( $_GET['page'], $_GET['neuro_code'], $_GET['neuro_state'] ) || NEURO_AI_SLUG !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$state = sanitize_text_field( wp_unslash( $_GET['neuro_state'] ) );
	if ( ! wp_verify_nonce( $state, 'neuro_ai_connect' ) ) {
		set_transient( 'neuro_ai_notice', 'expired', 60 );
		wp_safe_redirect( neuro_ai_settings_url() );
		exit;
	}
	$code = sanitize_text_field( wp_unslash( $_GET['neuro_code'] ) );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$res  = wp_remote_post(
		NEURO_AI_BASE . '/api/neuro/v1/wordpress/exchange',
		array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'code' => $code ) ),
		)
	);
	$data = is_wp_error( $res ) ? null : json_decode( wp_remote_retrieve_body( $res ), true );
	if ( 200 !== (int) wp_remote_retrieve_response_code( $res ) || ! is_array( $data ) || empty( $data['site_key'] ) || empty( $data['push_secret'] ) ) {
		set_transient( 'neuro_ai_notice', 'failed', 60 );
		wp_safe_redirect( neuro_ai_settings_url() );
		exit;
	}
	update_option( 'neuro_ai_site_key', sanitize_text_field( $data['site_key'] ) );
	update_option( 'neuro_ai_push_secret', sanitize_text_field( $data['push_secret'] ), false );
	update_option( 'neuro_ai_dashboard_url', esc_url_raw( isset( $data['dashboard_url'] ) ? $data['dashboard_url'] : NEURO_AI_BASE . '/neuro/dashboard' ) );
	set_transient( 'neuro_ai_notice', 'connected', 60 );
	wp_safe_redirect( neuro_ai_settings_url() ); // Drops the code from the address bar.
	exit;
}
add_action( 'admin_init', 'neuro_ai_handle_return' );

function neuro_ai_handle_disconnect() {
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only asks whether this is our form; check_admin_referer() verifies the nonce next.
	if ( ! isset( $_POST['neuro_ai_disconnect'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	check_admin_referer( 'neuro_ai_disconnect' );
	neuro_ai_signed_post( '/wordpress/disconnect', array( 'reason' => 'disconnected' ), true );
	neuro_ai_forget();
	set_transient( 'neuro_ai_notice', 'disconnected', 60 );
	wp_safe_redirect( neuro_ai_settings_url() );
	exit;
}
add_action( 'admin_init', 'neuro_ai_handle_disconnect' );

function neuro_ai_forget() {
	delete_option( 'neuro_ai_site_key' );
	delete_option( 'neuro_ai_push_secret' );
	delete_option( 'neuro_ai_dashboard_url' );
}

function neuro_ai_connect_url() {
	return add_query_arg(
		array(
			'site_url'   => rawurlencode( home_url( '/' ) ),
			'return_url' => rawurlencode( neuro_ai_settings_url() ),
			'state'      => wp_create_nonce( 'neuro_ai_connect' ),
		),
		NEURO_AI_BASE . '/neuro/connect/wordpress'
	);
}

function neuro_ai_render_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$notices = array(
		'connected'    => array( 'success', __( 'Neuro is connected. It appears on your site within a minute.', 'neuro-ai-chatbot' ) ),
		'disconnected' => array( 'info', __( 'Neuro is disconnected and no longer on your site.', 'neuro-ai-chatbot' ) ),
		'expired'      => array( 'error', __( 'That connection link expired. Please press Connect Neuro again.', 'neuro-ai-chatbot' ) ),
		'failed'       => array( 'error', __( 'Neuro could not finish connecting. Please press Connect Neuro again.', 'neuro-ai-chatbot' ) ),
	);
	$notice  = get_transient( 'neuro_ai_notice' );
	delete_transient( 'neuro_ai_notice' );
	$key = neuro_ai_site_key();
	echo '<div class="wrap"><h1>' . esc_html__( 'Neuro AI Chatbot', 'neuro-ai-chatbot' ) . '</h1>';
	if ( $notice && isset( $notices[ $notice ] ) ) {
		printf( '<div class="notice notice-%1$s"><p>%2$s</p></div>', esc_attr( $notices[ $notice ][0] ), esc_html( $notices[ $notice ][1] ) );
	}
	if ( '' === $key ) {
		echo '<p>' . esc_html__( 'Neuro answers your visitors from your own website, day and night, and passes leads to you. Connecting takes a minute: sign in, approve, done. No codes to copy.', 'neuro-ai-chatbot' ) . '</p>';
		echo '<p><a class="button button-primary button-hero" href="' . esc_url( neuro_ai_connect_url() ) . '">' . esc_html__( 'Connect Neuro', 'neuro-ai-chatbot' ) . '</a></p>';
	} else {
		$dash = (string) get_option( 'neuro_ai_dashboard_url', NEURO_AI_BASE . '/neuro/dashboard' );
		echo '<p>' . esc_html__( 'Neuro is connected and on your site.', 'neuro-ai-chatbot' ) . '</p>';
		echo '<p><a class="button button-primary" href="' . esc_url( $dash ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open your Neuro dashboard', 'neuro-ai-chatbot' ) . '</a></p>';
		echo '<form method="post">';
		wp_nonce_field( 'neuro_ai_disconnect' );
		echo '<p><button type="submit" class="button" name="neuro_ai_disconnect" value="1">' . esc_html__( 'Disconnect', 'neuro-ai-chatbot' ) . '</button></p></form>';
	}
	// Support line (founder, 2026-12-06): help where a stuck owner is, before a review.
	printf(
		'<p class="description">%1$s <a href="%2$s" target="_blank" rel="noopener">%3$s</a> %4$s <a href="mailto:hello@siteneuro.com">hello@siteneuro.com</a>. %5$s</p>',
		esc_html__( 'Questions or a problem? Chat with us at', 'neuro-ai-chatbot' ),
		esc_url( NEURO_AI_BASE . '/neuro' ),
		esc_html__( 'siteneuro.com/neuro', 'neuro-ai-chatbot' ),
		esc_html__( 'or email', 'neuro-ai-chatbot' ),
		esc_html__( 'A person replies, usually within a few hours.', 'neuro-ai-chatbot' )
	);
	echo '</div>';
}
