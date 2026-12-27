<?php
/**
 * Protection settings: which destructive WooCommerce abilities need a
 * human to approve them before they run.
 *
 * @package Tillkeeper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TLKP_SETTINGS_OPTION', 'tlkp_settings' );

/**
 * Safe by default: deleting a product and moving an order to a final state
 * always wait for a person.
 *
 * Customer abilities stay off the MCP tool list until the owner opts in:
 * they return names and emails.
 *
 * @return array{guard_product_delete: bool, order_status_mode: string, notify: bool, notify_to: string, declared_approval_off: string[], customers_mcp: bool, log_limit: int, queue_limit: int}
 */
function tlkp_default_settings() {
	return array(
		'guard_product_delete'  => true,
		'order_status_mode'     => 'final',
		'notify'                => true,
		'notify_to'             => '',
		'declared_approval_off' => array(),
		'customers_mcp'         => false,
		'log_limit'             => TLKP_ACTIVITY_LOG_LIMIT,
		'queue_limit'           => TLKP_APPROVAL_QUEUE_LIMIT,
	);
}

/**
 * @return array{guard_product_delete: bool, order_status_mode: string, notify: bool, notify_to: string, declared_approval_off: string[], customers_mcp: bool, log_limit: int, queue_limit: int}
 */
function tlkp_get_settings() {
	$stored = get_option( TLKP_SETTINGS_OPTION, array() );
	$stored = is_array( $stored ) ? $stored : array();

	$settings                          = array_merge( tlkp_default_settings(), array_intersect_key( $stored, tlkp_default_settings() ) );
	$settings['declared_approval_off'] = array_values( array_filter( array_map( 'strval', (array) $settings['declared_approval_off'] ) ) );
	$settings['customers_mcp']         = (bool) $settings['customers_mcp'];
	$settings['log_limit']             = tlkp_clamp( $settings['log_limit'], 100, 5000 );
	$settings['queue_limit']           = tlkp_clamp( $settings['queue_limit'], 50, 1000 );

	return $settings;
}

/**
 * @param mixed $value Number.
 * @param int   $min   Smallest allowed value.
 * @param int   $max   Largest allowed value.
 * @return int
 */
function tlkp_clamp( $value, $min, $max ) {
	return max( $min, min( $max, (int) $value ) );
}

/**
 * @param array $input Raw form data; only known keys are read.
 * @return array Saved settings.
 */
function tlkp_update_settings( array $input ) {
	$settings = array(
		'guard_product_delete'  => ! empty( $input['guard_product_delete'] ),
		'order_status_mode'     => isset( $input['order_status_mode'] ) && in_array( $input['order_status_mode'], array( 'all', 'final', 'off' ), true ) ? $input['order_status_mode'] : 'final',
		'notify'                => ! empty( $input['notify'] ),
		'notify_to'             => isset( $input['notify_to'] ) ? implode( ', ', array_filter( array_map( 'sanitize_email', preg_split( '/[\s,;]+/', (string) $input['notify_to'], -1, PREG_SPLIT_NO_EMPTY ) ) ) ) : '',
		'declared_approval_off' => isset( $input['declared_approval_off'] ) ? array_values( array_unique( array_filter( array_map( 'tlkp_sanitize_ability_name', (array) $input['declared_approval_off'] ) ) ) ) : array(),
		'customers_mcp'         => ! empty( $input['customers_mcp'] ),
		'log_limit'             => tlkp_clamp( isset( $input['log_limit'] ) ? $input['log_limit'] : TLKP_ACTIVITY_LOG_LIMIT, 100, 5000 ),
		'queue_limit'           => tlkp_clamp( isset( $input['queue_limit'] ) ? $input['queue_limit'] : TLKP_APPROVAL_QUEUE_LIMIT, 50, 1000 ),
	);
	update_option( TLKP_SETTINGS_OPTION, $settings, false );

	return $settings;
}

/**
 * @param mixed $name Raw ability name.
 * @return string "namespace/ability-name" in lower case, or '' when not valid.
 */
function tlkp_sanitize_ability_name( $name ) {
	$name = strtolower( trim( (string) $name ) );
	return preg_match( '#^[a-z0-9-]+(/[a-z0-9-]+)+$#', $name ) ? $name : '';
}

/**
 * Order statuses an agent should not reach without a person: the ones
 * after which money moves, customers get emails, or stock is released.
 *
 * @return string[] Status slugs without the wc- prefix.
 */
function tlkp_final_order_statuses() {
	/**
	 * Filters which order statuses count as final.
	 *
	 * @param string[] $statuses Default: completed, cancelled, refunded.
	 */
	return (array) apply_filters( 'tlkp_final_order_statuses', array( 'completed', 'cancelled', 'refunded' ) );
}
