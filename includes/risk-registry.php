<?php
/**
 * Risk registry: lets any plugin say how risky its own abilities are, so
 * Tillkeeper can log them and hold the dangerous ones for approval without
 * knowing that plugin in advance.
 *
 * A plugin declares the risk in its own ability registration, which needs no
 * dependency on Tillkeeper (the key is ignored when Tillkeeper isn't active):
 *
 *     wp_register_ability( 'myplugin/delete-campaign', array(
 *         ...
 *         'meta' => array(
 *             'tillkeeper' => array(
 *                 'risk'        => 'high',     // low | medium | high
 *                 'object_type' => 'campaign', // optional, shown in the log
 *                 'id_key'      => 'id',       // optional, input field with the object ID
 *                 'reversible'  => false,      // optional
 *             ),
 *         ),
 *     ) );
 *
 * or, for abilities it does not register itself, through the
 * 'tillkeeper_ability_risks' filter (same keys, by ability name).
 *
 * - low:    reads or harmless actions; logged as reads.
 * - medium: changes data that a person can put back; logged as changes.
 * - high:   irreversible changes or money; held for a person's approval
 *           (the site owner can switch approval off per ability).
 *
 * WooCommerce and Tillkeeper abilities keep their own built-in rules and
 * cannot be re-declared here.
 *
 * @package Tillkeeper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @return string[] Valid risk classes, lowest first.
 */
function tlkp_risk_classes() {
	return array( 'low', 'medium', 'high' );
}

/**
 * Abilities whose rules Tillkeeper owns.
 *
 * @param string $name Ability name.
 * @return bool
 */
function tlkp_is_builtin_ability( $name ) {
	return 0 === strpos( (string) $name, 'woocommerce/' ) || 0 === strpos( (string) $name, TLKP_ABILITY_NAMESPACE . '/' );
}

/**
 * @param mixed $declaration Raw declaration.
 * @return array{risk: string, object_type: string, id_key: string, reversible: bool}|null Null when not valid.
 */
function tlkp_normalize_risk_declaration( $declaration ) {
	if ( is_string( $declaration ) ) {
		$declaration = array( 'risk' => $declaration );
	}
	if ( ! is_array( $declaration ) || ! isset( $declaration['risk'] ) || ! in_array( $declaration['risk'], tlkp_risk_classes(), true ) ) {
		return null;
	}
	return array(
		'risk'        => $declaration['risk'],
		'object_type' => isset( $declaration['object_type'] ) ? sanitize_key( (string) $declaration['object_type'] ) : '',
		'id_key'      => isset( $declaration['id_key'] ) && '' !== (string) $declaration['id_key'] ? sanitize_key( (string) $declaration['id_key'] ) : 'id',
		'reversible'  => ! empty( $declaration['reversible'] ),
	);
}

/**
 * Declarations read from ability registrations ('meta' => 'tillkeeper').
 *
 * @param string|null $name        Ability name to store, or null to read all.
 * @param array|null  $declaration Normalized declaration to store.
 * @return array<string, array>
 */
function tlkp_meta_risk_declarations( $name = null, $declaration = null ) {
	static $declared = array();
	if ( null !== $name && null !== $declaration ) {
		$declared[ $name ] = $declaration;
	}
	return $declared;
}

/**
 * Picks up a risk declared in an ability's own registration. Runs before
 * the guard wraps abilities (priority 10), so a 'high' declaration is
 * guarded as the ability registers.
 *
 * @param array  $args Registration args.
 * @param string $name Ability name.
 * @return array Unchanged.
 */
function tlkp_capture_declared_risk( $args, $name ) {
	if ( tlkp_is_builtin_ability( $name ) || empty( $args['meta']['tillkeeper'] ) ) {
		return $args;
	}
	$declaration = tlkp_normalize_risk_declaration( $args['meta']['tillkeeper'] );
	if ( $declaration ) {
		tlkp_meta_risk_declarations( $name, $declaration );
	}
	return $args;
}
add_filter( 'wp_register_ability_args', 'tlkp_capture_declared_risk', 5, 2 );

/**
 * Every declared ability with its risk.
 *
 * @return array<string, array{risk: string, object_type: string, id_key: string, reversible: bool}>
 */
function tlkp_declared_risks() {
	/**
	 * Declares the risk of abilities from other plugins.
	 *
	 * @param array $risks Ability name => 'low' | 'medium' | 'high', or an array
	 *                     with 'risk' and optional 'object_type', 'id_key', 'reversible'.
	 */
	$filtered = (array) apply_filters( 'tillkeeper_ability_risks', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- public hook for other plugins, prefixed with the plugin slug.

	$risks = tlkp_meta_risk_declarations();
	foreach ( $filtered as $name => $declaration ) {
		$name = (string) $name;
		if ( '' === $name || tlkp_is_builtin_ability( $name ) ) {
			continue;
		}
		$declaration = tlkp_normalize_risk_declaration( $declaration );
		if ( $declaration ) {
			$risks[ $name ] = $declaration;
		}
	}
	return $risks;
}

/**
 * @param string $name Ability name.
 * @return array|null Declaration, or null when the ability declared none.
 */
function tlkp_ability_risk( $name ) {
	$risks = tlkp_declared_risks();
	return isset( $risks[ $name ] ) ? $risks[ $name ] : null;
}

/**
 * Declared high-risk abilities that wait for approval (the owner can turn
 * approval off per ability).
 *
 * @return array<string, array>
 */
function tlkp_declared_guarded_abilities() {
	$off     = tlkp_get_settings()['declared_approval_off'];
	$guarded = array();
	foreach ( tlkp_declared_risks() as $name => $declaration ) {
		if ( 'high' === $declaration['risk'] && ! in_array( $name, $off, true ) ) {
			$guarded[ $name ] = $declaration;
		}
	}
	return $guarded;
}

/**
 * @param string $risk Risk class.
 * @return string Label.
 */
function tlkp_risk_label( $risk ) {
	$labels = array(
		'low'    => __( 'Low risk', 'tillkeeper' ),
		'medium' => __( 'Medium risk', 'tillkeeper' ),
		'high'   => __( 'High risk', 'tillkeeper' ),
	);
	return isset( $labels[ $risk ] ) ? $labels[ $risk ] : $risk;
}
