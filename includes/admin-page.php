<?php
/**
 * Admin page: approval queue, what agents did, protection settings and the
 * full activity log.
 *
 * @package Tillkeeper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the menu, with a count of waiting approvals.
 */
function tlkp_register_admin_page() {
	$pending = tlkp_pending_count();
	$label   = __( 'Tillkeeper', 'tillkeeper' );
	if ( $pending ) {
		$label .= sprintf( ' <span class="awaiting-mod">%d</span>', $pending );
	}

	add_menu_page(
		__( 'Tillkeeper', 'tillkeeper' ),
		$label,
		'manage_woocommerce',
		'tillkeeper',
		'tlkp_render_admin_page',
		'dashicons-shield',
		56
	);

	// Same page, but the first submenu item gets a plain label instead of the count.
	add_submenu_page( 'tillkeeper', __( 'Tillkeeper', 'tillkeeper' ), __( 'Overview', 'tillkeeper' ), 'manage_woocommerce', 'tillkeeper', 'tlkp_render_admin_page' );
}
add_action( 'admin_menu', 'tlkp_register_admin_page' );

/**
 * @param string $hook Admin page hook.
 */
function tlkp_admin_assets( $hook ) {
	if ( 'toplevel_page_tillkeeper' !== $hook ) {
		return;
	}
	wp_enqueue_style( 'tlkp-admin', TLKP_PLUGIN_URL . 'assets/css/admin.css', array(), TLKP_VERSION );
	wp_enqueue_script( 'tlkp-admin', TLKP_PLUGIN_URL . 'assets/js/admin.js', array(), TLKP_VERSION, array( 'in_footer' => true ) );
}
add_action( 'admin_enqueue_scripts', 'tlkp_admin_assets' );

/**
 * Saves settings and clears the log (both nonce-checked form posts).
 */
function tlkp_handle_admin_forms() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to do this.', 'tillkeeper' ) );
	}
	check_admin_referer( 'tlkp_admin_form' );

	$form = isset( $_POST['tlkp_form'] ) ? sanitize_key( wp_unslash( $_POST['tlkp_form'] ) ) : '';
	if ( 'settings' === $form ) {
		tlkp_load_abilities();
		// Approval stays off for abilities that aren't on the form now (their plugin is inactive).
		$shown   = array_keys( tlkp_declared_high_abilities() );
		$checked = isset( $_POST['declared_approval'] ) ? array_map( 'tlkp_sanitize_ability_name', (array) wp_unslash( $_POST['declared_approval'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each name is sanitized by tlkp_sanitize_ability_name().
		$off     = array_merge(
			array_diff( tlkp_get_settings()['declared_approval_off'], $shown ),
			array_diff( $shown, $checked )
		);

		tlkp_update_settings(
			array(
				'guard_product_delete'  => ! empty( $_POST['guard_product_delete'] ),
				'order_status_mode'     => isset( $_POST['order_status_mode'] ) ? sanitize_key( wp_unslash( $_POST['order_status_mode'] ) ) : '',
				'notify'                => ! empty( $_POST['notify'] ),
				'notify_to'             => isset( $_POST['notify_to'] ) ? sanitize_text_field( wp_unslash( $_POST['notify_to'] ) ) : '',
				'declared_approval_off' => $off,
				'customers_mcp'         => ! empty( $_POST['customers_mcp'] ),
				'log_limit'             => isset( $_POST['log_limit'] ) ? absint( $_POST['log_limit'] ) : TLKP_ACTIVITY_LOG_LIMIT,
				'queue_limit'           => isset( $_POST['queue_limit'] ) ? absint( $_POST['queue_limit'] ) : TLKP_APPROVAL_QUEUE_LIMIT,
			)
		);
		$notice = 'settings_saved';
	} else {
		tlkp_activity_log_clear();
		$notice = 'log_cleared';
	}

	wp_safe_redirect( add_query_arg( 'tlkp_notice', $notice, admin_url( 'admin.php?page=tillkeeper' ) ) );
	exit;
}
add_action( 'admin_post_tlkp_admin_form', 'tlkp_handle_admin_forms' );

/**
 * Notice after a redirect. The actions that set it checked their own nonce.
 */
function tlkp_render_notice() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set after a nonce-checked redirect.
	$key = isset( $_GET['tlkp_notice'] ) ? sanitize_key( wp_unslash( $_GET['tlkp_notice'] ) ) : '';

	$messages = array(
		'approve_ok'     => array( 'success', __( 'Approved and applied.', 'tillkeeper' ) ),
		'approve_failed' => array( 'error', __( 'Could not run that request. See the activity log for the error.', 'tillkeeper' ) ),
		'reject_ok'      => array( 'success', __( 'Rejected. Nothing was changed.', 'tillkeeper' ) ),
		'reject_failed'  => array( 'error', __( 'Could not reject that request.', 'tillkeeper' ) ),
		'settings_saved' => array( 'success', __( 'Settings saved.', 'tillkeeper' ) ),
		'log_cleared'    => array( 'success', __( 'Activity log cleared.', 'tillkeeper' ) ),
	);
	if ( isset( $messages[ $key ] ) ) {
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $messages[ $key ][0] ), esc_html( $messages[ $key ][1] ) );
	}
}

/**
 * Makes sure every ability has registered, so risks declared in
 * registrations are known.
 */
function tlkp_load_abilities() {
	if ( function_exists( 'wp_get_abilities' ) ) {
		wp_get_abilities();
	}
}

/**
 * Declared high-risk abilities that are registered right now.
 *
 * @return array<string, string> Name => label.
 */
function tlkp_declared_high_abilities() {
	$abilities = array();
	foreach ( tlkp_declared_risks() as $name => $declaration ) {
		if ( 'high' !== $declaration['risk'] ) {
			continue;
		}
		$ability = function_exists( 'wp_get_ability' ) && wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		if ( $ability ) {
			$abilities[ $name ] = $ability->get_label();
		}
	}
	ksort( $abilities );
	return $abilities;
}

/**
 * @param array $entry Log or queue entry with 'actor' and optional 'app_name'.
 * @return string "login", or "login via Claude Desktop" for an application password.
 */
function tlkp_actor_label( array $entry ) {
	$user = tlkp_user_label( isset( $entry['actor'] ) ? $entry['actor'] : 0 );
	if ( ! empty( $entry['app_name'] ) ) {
		/* translators: 1: user login, 2: application password name, e.g. "Claude Desktop". */
		return sprintf( __( '%1$s via %2$s', 'tillkeeper' ), $user, $entry['app_name'] );
	}
	if ( ! empty( $entry['app'] ) ) {
		/* translators: %s: user login. */
		return sprintf( __( '%s via an application password', 'tillkeeper' ), $user );
	}
	return $user;
}

/**
 * @param int $user_id User ID.
 * @return string Login or a placeholder.
 */
function tlkp_user_label( $user_id ) {
	$user = $user_id ? get_userdata( (int) $user_id ) : false;
	return $user ? $user->user_login : __( '(unknown)', 'tillkeeper' );
}

/**
 * @param string $type Object type.
 * @param int    $id   Object ID.
 * @return string Plain text.
 */
function tlkp_object_label( $type, $id ) {
	if ( ! $id ) {
		return '' === $type ? '—' : $type;
	}
	if ( 'product' === $type && function_exists( 'wc_get_product' ) ) {
		$product = wc_get_product( $id );
		if ( $product ) {
			return sprintf( '%s #%d', html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' ), $id );
		}
	}
	/* translators: 1: object type, 2: object ID. */
	return sprintf( __( '%1$s #%2$d', 'tillkeeper' ), $type, $id );
}

/**
 * Renders the page.
 */
function tlkp_render_admin_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		return;
	}

	tlkp_load_abilities();

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
	$kind     = isset( $_GET['kind'] ) && 'write' === $_GET['kind'] ? 'write' : '';
	$pending  = tlkp_approval_queue_get_pending();
	$resolved = tlkp_approval_queue_get_resolved( 10 );
	$settings = tlkp_get_settings();
	$log      = tlkp_activity_log_get( 100, $kind );
	$declared = tlkp_declared_high_abilities();
	?>
	<div class="wrap tlkp-wrap">
		<h1><?php esc_html_e( 'Tillkeeper', 'tillkeeper' ); ?></h1>
		<p class="description"><?php esc_html_e( 'AI agents can read and change your store through the WordPress Abilities API. Tillkeeper records everything they do and holds the dangerous actions until a person approves them.', 'tillkeeper' ); ?></p>
		<?php tlkp_render_notice(); ?>

		<h2><?php esc_html_e( 'Waiting for approval', 'tillkeeper' ); ?></h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'When', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Requested action', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Object', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Requested by', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Why it waits', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Decision', 'tillkeeper' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $pending ) ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'Nothing is waiting.', 'tillkeeper' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $pending as $entry ) : ?>
					<tr>
						<td><?php echo esc_html( wp_date( 'Y-m-d H:i', $entry['time'] ) ); ?></td>
						<td><code><?php echo esc_html( $entry['ability'] ); ?></code><?php echo esc_html( tlkp_describe_input( $entry ) ); ?></td>
						<td><?php echo esc_html( tlkp_object_label( $entry['object_type'], $entry['object_id'] ) ); ?></td>
						<td><?php echo esc_html( tlkp_actor_label( $entry ) ); ?></td>
						<td>
							<?php echo esc_html( implode( ' ', $entry['reasons'] ) ); ?>
							<?php if ( ! empty( $entry['agent_reason'] ) ) : ?>
								<p class="tlkp-agent-reason"><strong><?php esc_html_e( 'The agent says:', 'tillkeeper' ); ?></strong> <?php echo esc_html( $entry['agent_reason'] ); ?></p>
							<?php endif; ?>
						</td>
						<td class="tlkp-decision">
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'tlkp_queue_decision' ); ?>
								<input type="hidden" name="action" value="tlkp_queue_decision" />
								<input type="hidden" name="approval_id" value="<?php echo esc_attr( $entry['id'] ); ?>" />
								<button type="submit" name="decision" value="approve" class="button button-primary" data-tlkp-confirm="<?php esc_attr_e( 'Approve and run this action now?', 'tillkeeper' ); ?>"><?php esc_html_e( 'Approve', 'tillkeeper' ); ?></button>
								<button type="submit" name="decision" value="reject" class="button"><?php esc_html_e( 'Reject', 'tillkeeper' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $resolved ) : ?>
			<details class="tlkp-resolved">
				<summary><?php esc_html_e( 'Recently decided', 'tillkeeper' ); ?></summary>
				<ul>
					<?php foreach ( $resolved as $entry ) : ?>
						<li>
							<?php
							/* translators: 1: date, 2: ability, 3: object, 4: status, 5: user. */
							echo esc_html( sprintf( __( '%1$s — %2$s on %3$s: %4$s by %5$s', 'tillkeeper' ), wp_date( 'Y-m-d H:i', $entry['resolved_at'] ), $entry['ability'], tlkp_object_label( $entry['object_type'], $entry['object_id'] ), $entry['status'], tlkp_user_label( $entry['resolved_by'] ) ) );
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>

		<?php tlkp_render_feed(); ?>

		<h2><?php esc_html_e( 'Protection', 'tillkeeper' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'tlkp_admin_form' ); ?>
			<input type="hidden" name="action" value="tlkp_admin_form" />
			<input type="hidden" name="tlkp_form" value="settings" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Deleting products', 'tillkeeper' ); ?></th>
					<td>
						<label><input type="checkbox" name="guard_product_delete" value="1" <?php checked( $settings['guard_product_delete'] ); ?> /> <?php esc_html_e( 'An agent can only delete a product after a person approves it', 'tillkeeper' ); ?></label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Changing order status', 'tillkeeper' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="order_status_mode" value="final" <?php checked( $settings['order_status_mode'], 'final' ); ?> /> <?php echo esc_html( sprintf( /* translators: %s: list of statuses. */ __( 'Approval for final statuses only (%s)', 'tillkeeper' ), implode( ', ', tlkp_final_order_statuses() ) ) ); ?></label><br />
							<label><input type="radio" name="order_status_mode" value="all" <?php checked( $settings['order_status_mode'], 'all' ); ?> /> <?php esc_html_e( 'Approval for every status change', 'tillkeeper' ); ?></label><br />
							<label><input type="radio" name="order_status_mode" value="off" <?php checked( $settings['order_status_mode'], 'off' ); ?> /> <?php esc_html_e( 'No approval (not recommended)', 'tillkeeper' ); ?></label>
						</fieldset>
					</td>
				</tr>
				<?php if ( $declared ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Abilities from other plugins', 'tillkeeper' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Abilities from other plugins', 'tillkeeper' ); ?></legend>
								<?php foreach ( $declared as $name => $label ) : ?>
									<label><input type="checkbox" name="declared_approval[]" value="<?php echo esc_attr( $name ); ?>" <?php checked( ! in_array( $name, $settings['declared_approval_off'], true ) ); ?> /> <?php echo esc_html( sprintf( /* translators: 1: ability label, 2: ability name. */ __( '%1$s (%2$s) needs a person to approve it', 'tillkeeper' ), $label, $name ) ); ?></label><br />
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php esc_html_e( 'These plugins mark the abilities above as high risk. Approval is on until you turn it off.', 'tillkeeper' ); ?></p>
						</td>
					</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Customer data', 'tillkeeper' ); ?></th>
					<td>
						<label><input type="checkbox" name="customers_mcp" value="1" <?php checked( $settings['customers_mcp'] ); ?> /> <?php esc_html_e( 'Let MCP clients and the REST API use the customer abilities (names, emails and order totals)', 'tillkeeper' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off by default. Even when on, only users who can list site users get an answer.', 'tillkeeper' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Email', 'tillkeeper' ); ?></th>
					<td>
						<label><input type="checkbox" name="notify" value="1" <?php checked( $settings['notify'] ); ?> /> <?php esc_html_e( 'Email me when a request starts waiting for approval', 'tillkeeper' ); ?></label>
						<p>
							<label for="tlkp-notify-to"><?php esc_html_e( 'Send to (comma-separated; empty = the site admin email):', 'tillkeeper' ); ?></label><br />
							<input type="text" id="tlkp-notify-to" class="regular-text" name="notify_to" value="<?php echo esc_attr( $settings['notify_to'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
						</p>
						<p class="description"><?php esc_html_e( 'At most one email every 15 minutes; requests that arrive in between are listed in the next one.', 'tillkeeper' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'What to keep', 'tillkeeper' ); ?></th>
					<td>
						<p>
							<label for="tlkp-log-limit"><?php esc_html_e( 'Entries in the activity log:', 'tillkeeper' ); ?></label>
							<input type="number" id="tlkp-log-limit" class="small-text" name="log_limit" min="100" max="5000" step="1" value="<?php echo esc_attr( (string) $settings['log_limit'] ); ?>" />
						</p>
						<p>
							<label for="tlkp-queue-limit"><?php esc_html_e( 'Requests in the approval queue, decided ones included:', 'tillkeeper' ); ?></label>
							<input type="number" id="tlkp-queue-limit" class="small-text" name="queue_limit" min="50" max="1000" step="1" value="<?php echo esc_attr( (string) $settings['queue_limit'] ); ?>" />
						</p>
						<p class="description"><?php esc_html_e( 'The oldest are dropped first; requests that still wait stay longest. The log is saved with every agent call, so on a busy store keep it as long as you need and no longer.', 'tillkeeper' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save protection settings', 'tillkeeper' ) ); ?>
		</form>

		<h3><?php esc_html_e( 'Abilities agents can use', 'tillkeeper' ); ?></h3>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Ability', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'What it does', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Type', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Protection', 'tillkeeper' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( tlkp_store_abilities_overview() as $row ) : ?>
					<tr>
						<td><code><?php echo esc_html( $row['name'] ); ?></code></td>
						<td><?php echo esc_html( $row['label'] ); ?></td>
						<td><?php echo esc_html( $row['type'] ); ?></td>
						<td class="tlkp-protection-<?php echo esc_attr( $row['level'] ); ?>"><?php echo esc_html( $row['protection'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( ! defined( 'TLKP_PRO_VERSION' ) ) : ?>
			<p class="description"><?php esc_html_e( 'Tillkeeper Pro adds previews before changes, limits for prices and stock, product edits under protection, and one-click rollback.', 'tillkeeper' ); ?></p>
		<?php endif; ?>

		<h2 id="tlkp-log"><?php esc_html_e( 'Full log', 'tillkeeper' ); ?></h2>
		<p class="tlkp-log-tools">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=tillkeeper#tlkp-log' ) ); ?>" class="<?php echo '' === $kind ? 'current' : ''; ?>"><?php esc_html_e( 'Everything', 'tillkeeper' ); ?></a> |
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=tillkeeper&kind=write#tlkp-log' ) ); ?>" class="<?php echo 'write' === $kind ? 'current' : ''; ?>"><?php esc_html_e( 'Changes only', 'tillkeeper' ); ?></a>
		</p>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'When', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Ability', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Object', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Agent', 'tillkeeper' ); ?></th>
					<th><?php esc_html_e( 'Result', 'tillkeeper' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $log ) ) : ?>
					<tr><td colspan="5"><?php esc_html_e( 'No agent activity yet.', 'tillkeeper' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $log as $entry ) : ?>
					<tr class="tlkp-kind-<?php echo esc_attr( $entry['kind'] ); ?>">
						<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $entry['time'] ) ); ?></td>
						<td><code><?php echo esc_html( $entry['ability'] ); ?></code></td>
						<td><?php echo esc_html( tlkp_object_label( $entry['object_type'], $entry['object_id'] ) ); ?></td>
						<td><?php echo esc_html( tlkp_actor_label( $entry ) ); ?></td>
						<td><?php echo esc_html( tlkp_outcome_label( $entry['outcome'] ) . ( ! empty( $entry['count'] ) ? ' ×' . (int) $entry['count'] : '' ) . ( '' !== $entry['note'] ? ' — ' . $entry['note'] : '' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
		/**
		 * Fires below the full log, for tools that work on it.
		 */
		do_action( 'tlkp_log_tools' );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tlkp-clear">
			<?php wp_nonce_field( 'tlkp_admin_form' ); ?>
			<input type="hidden" name="action" value="tlkp_admin_form" />
			<input type="hidden" name="tlkp_form" value="clear_log" />
			<button type="submit" class="button" data-tlkp-confirm="<?php esc_attr_e( 'Clear the activity log?', 'tillkeeper' ); ?>"><?php esc_html_e( 'Clear activity log', 'tillkeeper' ); ?></button>
		</form>
	</div>
	<?php
}

/**
 * @param string $outcome Outcome key.
 * @return string Label.
 */
function tlkp_outcome_label( $outcome ) {
	$labels = array(
		'ok'               => __( 'Done', 'tillkeeper' ),
		'applied'          => __( 'Applied', 'tillkeeper' ),
		'pending_approval' => __( 'Held for approval', 'tillkeeper' ),
		'preview'          => __( 'Preview only', 'tillkeeper' ),
		'approved'         => __( 'Approved and applied', 'tillkeeper' ),
		'rejected'         => __( 'Rejected', 'tillkeeper' ),
		'refused'          => __( 'Blocked', 'tillkeeper' ),
		'error'            => __( 'Failed', 'tillkeeper' ),
	);
	return isset( $labels[ $outcome ] ) ? $labels[ $outcome ] : $outcome;
}

/**
 * A short, PII-free summary of what a queued call would do.
 *
 * @param array $entry Queue entry.
 * @return string Leading space + summary, or empty.
 */
function tlkp_describe_input( array $entry ) {
	$input = isset( $entry['input'] ) && is_array( $entry['input'] ) ? $entry['input'] : array();
	$text  = '';
	if ( 'woocommerce/order-update-status' === $entry['ability'] && isset( $input['status'] ) ) {
		/* translators: %s: order status. */
		$text = ' ' . sprintf( __( '→ %s', 'tillkeeper' ), sanitize_key( $input['status'] ) );
	} elseif ( 'woocommerce/product-delete' === $entry['ability'] ) {
		$text = ! empty( $input['force'] ) ? ' ' . __( '(permanently)', 'tillkeeper' ) : ' ' . __( '(to trash)', 'tillkeeper' );
	}

	/**
	 * Filters the short summary of a queued request (queue, email, WP-CLI).
	 * Plain text, PII-free, starting with a space when not empty.
	 *
	 * @param string $text  Summary.
	 * @param array  $entry Queue entry.
	 */
	return (string) apply_filters( 'tlkp_describe_input', $text, $entry );
}

/**
 * @return array[] One row per WooCommerce, Tillkeeper or declared ability.
 */
function tlkp_store_abilities_overview() {
	if ( ! function_exists( 'wp_get_abilities' ) ) {
		return array();
	}

	$guarded = tlkp_guarded_abilities();
	$rows    = array();

	foreach ( wp_get_abilities() as $ability ) {
		$name = $ability->get_name();
		if ( ! tlkp_is_logged_ability( $name ) ) {
			continue;
		}

		$annotations = (array) $ability->get_meta_item( 'annotations', array() );
		$read        = ! empty( $annotations['readonly'] );
		$destructive = ! empty( $annotations['destructive'] );

		$declaration = tlkp_ability_risk( $name );
		if ( $declaration ) {
			$read        = 'low' === $declaration['risk'];
			$destructive = 'high' === $declaration['risk'];
		}

		if ( $declaration ) {
			/* translators: %s: risk class, e.g. "High risk". */
			$type = sprintf( __( '%s (declared by its plugin)', 'tillkeeper' ), tlkp_risk_label( $declaration['risk'] ) );
		} elseif ( $read ) {
			$type = __( 'Read', 'tillkeeper' );
		} elseif ( $destructive ) {
			$type = __( 'Change (destructive)', 'tillkeeper' );
		} else {
			$type = __( 'Change', 'tillkeeper' );
		}

		if ( isset( $guarded[ $name ] ) ) {
			$level      = 'guarded';
			$protection = __( 'Guarded', 'tillkeeper' );
		} elseif ( $read ) {
			$level      = 'logged';
			$protection = __( 'Logged', 'tillkeeper' );
		} else {
			$level      = $destructive ? 'open' : 'logged';
			$protection = $destructive ? __( 'Logged only — runs immediately', 'tillkeeper' ) : __( 'Logged', 'tillkeeper' );
		}

		$rows[] = array(
			'name'       => $name,
			'label'      => $ability->get_label(),
			'type'       => $type,
			'level'      => $level,
			'protection' => $protection,
		);
	}

	usort(
		$rows,
		static function ( $a, $b ) {
			return strcmp( $a['name'], $b['name'] );
		}
	);
	return $rows;
}
