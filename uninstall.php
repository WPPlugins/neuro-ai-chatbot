<?php
/**
 * Removing the plugin: tell Neuro (so the push secret stops working) and delete its
 * options. Nothing else was stored.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/neuro-ai-chatbot.php';

neuro_ai_signed_post( '/wordpress/disconnect', array( 'reason' => 'uninstalled' ), true );
neuro_ai_forget();
delete_transient( 'neuro_ai_notice' );
