<?php
/**
 * Activity log: every call an AI agent makes to a store ability - reads,
 * writes, and what the guard decided. PII-free by design: entries hold
 * ability names, object IDs and outcomes, never names, emails or
 * addresses, even when the ability's own answer to the agent includes them.
 *
 * Stored as a single non-autoloaded option. How many entries it keeps is a
 * setting (oldest dropped first).
 *
 * @package Tillkeeper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TLKP_ACTIVITY_LOG_OPTION', 'tlkp_activity_log' );
define( 'TLKP_ACTIVITY_LOG_LIMIT', 500 ); // Default of the setting.

/**
 * @param array $entry {
 *     @type string $ability     Full ability name.
 *     @type string $kind        'read' or 'write'.
 *     @type string $object_type 'product', 'order', 'customer', ... or ''.
 *     @type int    $object_id   Object ID, 0 for list calls.
 *     @type string $outcome     'ok', 'error', 'refused', 'pending_approval', 'preview',
 *                               'applied', 'approved', 'rejected'.
 *     @type string $note        Short, PII-free detail (reason, error code).
 *     @type int    $actor       User ID; defaults to the current user.
 *     @type array  $connection  'app' and 'app_name' (tlkp_current_connection());
 *                               defaults to the current request's connection.
 *     @type string $approval_id Queue entry this is about, if any.
 *     @type array  $agent       For a decision: who asked ('actor', 'app', 'app_name').
 * }
 */
function tlkp_activity_log_record( array $entry ) {
	$log = get_option( TLKP_ACTIVITY_LOG_OPTION, array() );
	$log = is_array( $log ) ? array_values( $log ) : array();

	$connection = isset( $entry['connection'] ) && is_array( $entry['connection'] ) ? $entry['connection'] : tlkp_current_connection();

	$new = array(
		'id'          => wp_generate_uuid4(),
		'time'        => time(),
		'actor'       => isset( $entry['actor'] ) ? (int) $entry['actor'] : get_current_user_id(),
		'ability'     => isset( $entry['ability'] ) ? (string) $entry['ability'] : '',
		'kind'        => isset( $entry['kind'] ) && 'write' === $entry['kind'] ? 'write' : 'read',
		'object_type' => isset( $entry['object_type'] ) ? (string) $entry['object_type'] : '',
		'object_id'   => isset( $entry['object_id'] ) ? absint( $entry['object_id'] ) : 0,
		'outcome'     => isset( $entry['outcome'] ) ? sanitize_key( $entry['outcome'] ) : 'ok',
		'note'        => isset( $entry['note'] ) ? substr( sanitize_text_field( (string) $entry['note'] ), 0, 200 ) : '',
		'app'         => isset( $connection['app'] ) ? (string) $connection['app'] : '',
		'app_name'    => isset( $connection['app_name'] ) ? (string) $connection['app_name'] : '',
	);
	if ( ! empty( $entry['approval_id'] ) ) {
		$new['approval_id'] = (string) $entry['approval_id'];
	}
	if ( isset( $entry['agent'] ) && is_array( $entry['agent'] ) ) {
		$new['agent'] = array(
			'actor'    => isset( $entry['agent']['actor'] ) ? (int) $entry['agent']['actor'] : 0,
			'app'      => isset( $entry['agent']['app'] ) ? (string) $entry['agent']['app'] : '',
			'app_name' => isset( $entry['agent']['app_name'] ) ? (string) $entry['agent']['app_name'] : '',
		);
	}

	// An agent that keeps repeating a refused call must not push everything else out of the log.
	$last = $log ? count( $log ) - 1 : -1;
	if ( 'refused' === $new['outcome'] && $last >= 0 && array_diff_key( $new, array_flip( array( 'id', 'time' ) ) ) === array_diff_key( $log[ $last ], array_flip( array( 'id', 'time', 'count' ) ) ) ) {
		$new['count'] = 1 + ( isset( $log[ $last ]['count'] ) ? (int) $log[ $last ]['count'] : 1 );
		$new['id']    = $log[ $last ]['id'];
		$log[ $last ] = $new;
	} else {
		$log[] = $new;
	}

	$limit = tlkp_get_settings()['log_limit'];
	if ( count( $log ) > $limit ) {
		$log = array_slice( $log, -1 * $limit );
	}

	update_option( TLKP_ACTIVITY_LOG_OPTION, $log, false );

	/**
	 * Fires after an agent call, a decision or a refusal was logged.
	 *
	 * @param array $new The log entry. 'count' is set when it repeats the refused call before it.
	 */
	do_action( 'tlkp_activity_logged', $new );
}

/**
 * Logs a call that a rule turned down before anything ran.
 *
 * @param string   $ability     Ability name.
 * @param mixed    $input       Input.
 * @param WP_Error $error       Why; its message is kept, so it must not contain customer data.
 * @param array    $extra       Further log fields.
 */
function tlkp_log_refusal( $ability, $input, WP_Error $error, array $extra = array() ) {
	list( $type, $id ) = tlkp_ability_object( $ability, $input );
	tlkp_activity_log_record(
		array_merge(
			array(
				'ability'     => $ability,
				'kind'        => tlkp_ability_kind( $ability ),
				'object_type' => $type,
				'object_id'   => $id,
				'outcome'     => 'refused',
				'note'        => $error->get_error_message(),
			),
			$extra
		)
	);
}

/**
 * Which connection the current request came through: the application
 * password an agent signs in with (its name, e.g. "Claude Desktop", is set
 * by the site owner). Empty for logged-in browser sessions and WP-CLI.
 *
 * @return array{app: string, app_name: string}
 */
function tlkp_current_connection() {
	$connection = array(
		'app'      => '',
		'app_name' => '',
	);
	if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
		return $connection;
	}
	$uuid = rest_get_authenticated_app_password();
	if ( ! $uuid ) {
		return $connection;
	}
	$connection['app'] = (string) $uuid;
	if ( class_exists( 'WP_Application_Passwords' ) ) {
		$item = WP_Application_Passwords::get_user_application_password( get_current_user_id(), $uuid );
		if ( $item && isset( $item['name'] ) ) {
			$connection['app_name'] = substr( sanitize_text_field( (string) $item['name'] ), 0, 100 );
		}
	}
	return $connection;
}

/**
 * @param int    $limit Max entries.
 * @param string $kind  '' for all, 'read' or 'write'.
 * @return array Most recent first.
 */
function tlkp_activity_log_get( $limit = 50, $kind = '' ) {
	$log = get_option( TLKP_ACTIVITY_LOG_OPTION, array() );
	if ( ! is_array( $log ) ) {
		return array();
	}

	$log = array_reverse( $log );
	if ( '' !== $kind ) {
		$log = array_values(
			array_filter(
				$log,
				static function ( $entry ) use ( $kind ) {
					return isset( $entry['kind'] ) && $entry['kind'] === $kind;
				}
			)
		);
	}
	return array_slice( $log, 0, max( 0, (int) $limit ) );
}

/**
 * Empties the log.
 */
function tlkp_activity_log_clear() {
	delete_option( TLKP_ACTIVITY_LOG_OPTION );
}
