<?php
/**
 * Email to the store's administrators when an agent's request starts
 * waiting for approval, with a link to the queue.
 *
 * At most one email per TLKP_NOTIFY_INTERVAL: an agent that queues twenty
 * requests in a minute sends one email listing them, then a follow-up for
 * whatever arrived while the first was the latest.
 *
 * @package Tillkeeper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TLKP_NOTIFY_INTERVAL', 15 * MINUTE_IN_SECONDS );
define( 'TLKP_NOTIFY_STATE_OPTION', 'tlkp_notify_state' );
define( 'TLKP_NOTIFY_CRON_HOOK', 'tlkp_send_pending_notice' );

/**
 * @return string[] Email addresses.
 */
function tlkp_notify_recipients() {
	$settings = tlkp_get_settings();
	$list     = '' !== $settings['notify_to'] ? preg_split( '/[\s,;]+/', $settings['notify_to'], -1, PREG_SPLIT_NO_EMPTY ) : array( get_option( 'admin_email' ) );

	/**
	 * Filters who is emailed about requests waiting for approval.
	 *
	 * @param string[] $recipients Email addresses.
	 */
	$list = (array) apply_filters( 'tlkp_notify_recipients', $list );
	return array_values( array_unique( array_filter( array_map( 'sanitize_email', $list ), 'is_email' ) ) );
}

/**
 * @param array $entry New queue entry.
 */
function tlkp_on_approval_queued( $entry ) {
	if ( ! tlkp_get_settings()['notify'] ) {
		return;
	}
	$state = get_option( TLKP_NOTIFY_STATE_OPTION, array() );
	$last  = is_array( $state ) && isset( $state['sent_at'] ) ? (int) $state['sent_at'] : 0;

	if ( time() - $last >= TLKP_NOTIFY_INTERVAL ) {
		tlkp_send_pending_notice();
		return;
	}
	if ( ! wp_next_scheduled( TLKP_NOTIFY_CRON_HOOK ) ) {
		wp_schedule_single_event( $last + TLKP_NOTIFY_INTERVAL, TLKP_NOTIFY_CRON_HOOK );
	}
}
add_action( 'tlkp_approval_queued', 'tlkp_on_approval_queued' );

/**
 * Sends one email listing the requests that arrived since the last email.
 * Nothing is sent when they have all been decided in the meantime.
 *
 * @return bool Whether an email went out.
 */
function tlkp_send_pending_notice() {
	$state    = get_option( TLKP_NOTIFY_STATE_OPTION, array() );
	$state    = is_array( $state ) ? $state : array();
	$notified = isset( $state['notified'] ) && is_array( $state['notified'] ) ? $state['notified'] : array();
	$pending  = tlkp_approval_queue_get_pending();
	$new      = array_values(
		array_filter(
			$pending,
			static function ( $entry ) use ( $notified ) {
				return ! in_array( $entry['id'], $notified, true );
			}
		)
	);
	$to = tlkp_notify_recipients();
	if ( ! $new || ! $to || ! tlkp_get_settings()['notify'] ) {
		return false;
	}

	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	/* translators: 1: site name, 2: number of requests. */
	$subject = sprintf( _n( '[%1$s] %2$d AI agent request is waiting for your approval', '[%1$s] %2$d AI agent requests are waiting for your approval', count( $new ), 'tillkeeper' ), $site, count( $new ) );

	$lines   = array();
	$lines[] = __( 'An AI agent asked to do something in your store that needs a person to approve it. Nothing has been changed yet.', 'tillkeeper' );
	$lines[] = '';
	foreach ( $new as $entry ) {
		$lines[] = '- ' . $entry['ability'] . tlkp_describe_input( $entry ) . ' · ' . tlkp_object_label( $entry['object_type'], $entry['object_id'] );
		/* translators: %s: user login of the agent. */
		$lines[] = '  ' . sprintf( __( 'Requested by: %s', 'tillkeeper' ), tlkp_user_label( $entry['actor'] ) );
		if ( ! empty( $entry['agent_reason'] ) ) {
			/* translators: %s: the agent's own explanation. */
			$lines[] = '  ' . sprintf( __( 'The agent says: %s', 'tillkeeper' ), $entry['agent_reason'] );
		}
		$lines[] = '  ' . implode( ' ', $entry['reasons'] );
	}
	if ( count( $pending ) > count( $new ) ) {
		$lines[] = '';
		/* translators: %d: number of older requests. */
		$lines[] = sprintf( _n( '%d earlier request is still waiting too.', '%d earlier requests are still waiting too.', count( $pending ) - count( $new ), 'tillkeeper' ), count( $pending ) - count( $new ) );
	}
	$lines[] = '';
	$lines[] = __( 'Approve or reject:', 'tillkeeper' );
	$lines[] = admin_url( 'admin.php?page=tillkeeper' );
	$lines[] = '';
	$lines[] = __( 'You get these emails because Tillkeeper is set to notify you. Change it under Tillkeeper > Protection.', 'tillkeeper' );

	$sent = wp_mail( $to, $subject, implode( "\n", $lines ) );

	// Remember what was announced; only still-pending IDs need remembering.
	update_option(
		TLKP_NOTIFY_STATE_OPTION,
		array(
			'sent_at'  => time(),
			'notified' => wp_list_pluck( $pending, 'id' ),
		),
		false
	);
	return (bool) $sent;
}
add_action( TLKP_NOTIFY_CRON_HOOK, 'tlkp_send_pending_notice' );
