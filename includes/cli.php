<?php
/**
 * WP-CLI: `wp tillkeeper queue list|approve|reject`.
 *
 * @package Tillkeeper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

/**
 * Review the requests AI agents are waiting on.
 */
class TLKP_CLI_Queue {

	/**
	 * List requests.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : pending, decided or all.
	 * ---
	 * default: pending
	 * options:
	 *   - pending
	 *   - decided
	 *   - all
	 * ---
	 *
	 * [--format=<format>]
	 * : table, json, csv, yaml or ids.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp tillkeeper queue list
	 *     wp tillkeeper queue list --status=all --format=json
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function list_( $args, $assoc_args ) {
		$status = $assoc_args['status'] ?? 'pending';
		$format = $assoc_args['format'] ?? 'table';

		$entries = array();
		if ( 'decided' !== $status ) {
			$entries = tlkp_approval_queue_get_pending();
		}
		if ( 'pending' !== $status ) {
			$entries = array_merge( $entries, tlkp_approval_queue_get_resolved( tlkp_get_settings()['queue_limit'] ) );
		}

		if ( 'ids' === $format ) {
			echo implode( ' ', wp_list_pluck( $entries, 'id' ) ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output of UUIDs.
			return;
		}

		$rows = array();
		foreach ( $entries as $entry ) {
			$rows[] = array(
				'id'           => 'table' === $format ? substr( $entry['id'], 0, 8 ) : $entry['id'],
				'requested'    => wp_date( 'Y-m-d H:i', $entry['time'] ),
				'ability'      => $entry['ability'] . tlkp_describe_input( $entry ),
				'object'       => tlkp_object_label( $entry['object_type'], $entry['object_id'] ),
				'agent'        => tlkp_actor_label( $entry ),
				'agent_reason' => isset( $entry['agent_reason'] ) ? $entry['agent_reason'] : '',
				'why_it_waits' => implode( ' ', $entry['reasons'] ),
				'status'       => $entry['status'],
			);
		}
		WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'requested', 'ability', 'object', 'agent', 'agent_reason', 'why_it_waits', 'status' ) );
	}

	/**
	 * Approve requests and run them now.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Request ID, or the first characters of it as `list` shows them.
	 *
	 * [--yes]
	 * : Don't ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tillkeeper queue approve 3f2a9c1b --user=admin
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function approve( $args, $assoc_args ) {
		$this->decide( $args, $assoc_args, 'approve' );
	}

	/**
	 * Reject requests. Nothing is changed in the store.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Request ID, or the first characters of it as `list` shows them.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Options.
	 */
	public function reject( $args, $assoc_args ) {
		$this->decide( $args, $assoc_args, 'reject' );
	}

	/**
	 * @param array  $args       IDs.
	 * @param array  $assoc_args Options.
	 * @param string $decision   approve or reject.
	 */
	private function decide( $args, $assoc_args, $decision ) {
		if ( ! get_current_user_id() ) {
			WP_CLI::warning( __( 'No --user given: the decision is recorded without a name. Add --user=<login> to record who decided.', 'tillkeeper' ) );
		}
		$failed = 0;
		foreach ( $args as $raw ) {
			$entry = tlkp_approval_queue_find( $raw );
			if ( is_wp_error( $entry ) ) {
				WP_CLI::warning( $raw . ': ' . $entry->get_error_message() );
				++$failed;
				continue;
			}
			if ( 'pending' !== $entry['status'] ) {
				WP_CLI::warning( $raw . ': ' . __( 'This request is no longer pending.', 'tillkeeper' ) );
				++$failed;
				continue;
			}
			$label = $entry['ability'] . tlkp_describe_input( $entry ) . ' · ' . tlkp_object_label( $entry['object_type'], $entry['object_id'] );
			if ( 'approve' === $decision ) {
				/* translators: %s: requested action. */
				WP_CLI::confirm( sprintf( __( 'Approve and run now: %s?', 'tillkeeper' ), $label ), $assoc_args );
				$result = tlkp_approval_queue_approve( $entry['id'], get_current_user_id() );
			} else {
				$result = tlkp_approval_queue_reject( $entry['id'], get_current_user_id() );
			}
			if ( is_wp_error( $result ) ) {
				WP_CLI::warning( $label . ': ' . $result->get_error_message() );
				++$failed;
				continue;
			}
			/* translators: %s: requested action. */
			WP_CLI::log( sprintf( 'approve' === $decision ? __( 'Approved and applied: %s', 'tillkeeper' ) : __( 'Rejected: %s', 'tillkeeper' ), $label ) );
		}
		if ( $failed ) {
			/* translators: %d: number of requests. */
			WP_CLI::error( sprintf( _n( '%d request was not handled.', '%d requests were not handled.', $failed, 'tillkeeper' ), $failed ) );
		}
		WP_CLI::success( __( 'Done.', 'tillkeeper' ) );
	}
}

WP_CLI::add_command( 'tillkeeper queue', 'TLKP_CLI_Queue' );
