<?php
/**
 * "What agents did": the activity log told per agent and in plain words.
 * Repeated calls are one line with a count, a request and the decision on
 * it are one line, and reads are a single sentence at the end.
 *
 * @package Tillkeeper
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @return array<string, array{label: string, from: int, to: int}> Period key => label and Unix times (to = exclusive).
 */
function tlkp_feed_periods() {
	$today = new DateTimeImmutable( 'today', wp_timezone() );
	$end   = $today->modify( '+1 day' )->getTimestamp();
	return array(
		'today'     => array(
			'label' => __( 'Today', 'tillkeeper' ),
			'from'  => $today->getTimestamp(),
			'to'    => $end,
		),
		'yesterday' => array(
			'label' => __( 'Yesterday', 'tillkeeper' ),
			'from'  => $today->modify( '-1 day' )->getTimestamp(),
			'to'    => $today->getTimestamp(),
		),
		'week'      => array(
			'label' => __( 'Last 7 days', 'tillkeeper' ),
			'from'  => $today->modify( '-6 days' )->getTimestamp(),
			'to'    => $end,
		),
	);
}

/**
 * Which of the feed's states a log entry is in.
 *
 * @param array         $entry   Log entry.
 * @param array<string> $waiting IDs of requests still waiting.
 * @return string waiting, requested, blocked, failed, done, approved, rejected, preview, expired or read.
 */
function tlkp_feed_state( array $entry, array $waiting ) {
	switch ( $entry['outcome'] ) {
		case 'pending_approval':
			// Without an ID the entry is older than 1.3.0 and what became of it isn't known.
			if ( '' === ( isset( $entry['approval_id'] ) ? $entry['approval_id'] : '' ) ) {
				return 'requested';
			}
			return in_array( $entry['approval_id'], $waiting, true ) ? 'waiting' : 'expired';
		case 'refused':
			return 'blocked';
		case 'error':
			return 'failed';
		case 'approved':
		case 'rejected':
		case 'preview':
			return $entry['outcome'];
	}
	return 'write' === $entry['kind'] ? 'done' : 'read';
}

/**
 * @param int $from Unix time.
 * @param int $to   Unix time, exclusive.
 * @return array{agents: array[], totals: array<string, int>, starts: int} 'starts' is the time of the
 *               oldest entry when the log is full and doesn't reach back to $from, otherwise 0.
 */
function tlkp_feed( $from, $to ) {
	$log     = get_option( TLKP_ACTIVITY_LOG_OPTION, array() );
	$log     = is_array( $log ) ? array_values( $log ) : array();
	$waiting = wp_list_pluck( tlkp_approval_queue_get_pending(), 'id' );
	$agents  = array();
	$totals  = array(
		'changes' => 0,
		'waiting' => 0,
		'blocked' => 0,
		'reads'   => 0,
	);

	foreach ( $log as $entry ) {
		if ( $entry['time'] < $from || $entry['time'] >= $to ) {
			continue;
		}

		// The person who decided is the entry's actor; the feed is about the agent that asked.
		$agent = isset( $entry['agent'] ) && is_array( $entry['agent'] ) ? $entry['agent'] : $entry;
		$app   = isset( $agent['app'] ) ? (string) $agent['app'] : '';
		$key   = (int) $agent['actor'] . '|' . $app;
		if ( ! isset( $agents[ $key ] ) ) {
			$agents[ $key ] = array(
				'label' => tlkp_actor_label( $agent ),
				'first' => $entry['time'],
				'last'  => $entry['time'],
				'lines' => array(),
				'reads' => array(),
			);
		}
		$agents[ $key ]['last'] = max( $agents[ $key ]['last'], $entry['time'] );

		$state = tlkp_feed_state( $entry, $waiting );
		$times = isset( $entry['count'] ) ? max( 1, (int) $entry['count'] ) : 1;

		if ( 'read' === $state ) {
			$type                              = (string) $entry['object_type'];
			$agents[ $key ]['reads'][ $type ] = ( isset( $agents[ $key ]['reads'][ $type ] ) ? $agents[ $key ]['reads'][ $type ] : 0 ) + $times;
			$totals['reads']                  += $times;
			continue;
		}

		$request = isset( $entry['approval_id'] ) ? (string) $entry['approval_id'] : '';
		$same    = $entry['ability'] . '|' . $entry['object_type'] . '|' . $entry['object_id'];
		$line    = '' !== $request ? $request : $same . '|' . $state . ( 'blocked' === $state || 'failed' === $state ? '|' . $entry['note'] : '' );

		// A preview that was then confirmed is part of the change.
		if ( 'done' === $state ) {
			unset( $agents[ $key ]['lines'][ $same . '|preview' ] );
		}

		$known = isset( $agents[ $key ]['lines'][ $line ] ) ? $agents[ $key ]['lines'][ $line ] : null;
		$agents[ $key ]['lines'][ $line ] = array(
			'state'       => $state,
			'ability'     => $entry['ability'],
			'object_type' => $entry['object_type'],
			'object_id'   => $entry['object_id'] ? $entry['object_id'] : ( $known ? $known['object_id'] : 0 ),
			// What was decided counts once, however often the agent asked.
			'times'       => $known && $known['state'] === $state ? $known['times'] + $times : $times,
			'first'       => $known ? $known['first'] : $entry['time'],
			'last'        => $entry['time'],
			'note'        => in_array( $state, array( 'blocked', 'failed' ), true ) ? $entry['note'] : '',
			'by'          => in_array( $state, array( 'approved', 'rejected' ), true ) ? (int) $entry['actor'] : 0,
		);
	}

	$order = array_flip( array( 'waiting', 'blocked', 'failed', 'done', 'approved', 'rejected', 'requested', 'preview', 'expired' ) );
	foreach ( $agents as $key => $agent ) {
		foreach ( $agent['lines'] as $line ) {
			if ( in_array( $line['state'], array( 'done', 'approved' ), true ) ) {
				$totals['changes'] += $line['times'];
			} elseif ( isset( $totals[ $line['state'] ] ) ) {
				$totals[ $line['state'] ] += 'waiting' === $line['state'] ? 1 : $line['times'];
			}
		}
		uasort(
			$agent['lines'],
			static function ( $a, $b ) use ( $order ) {
				$by_state = $order[ $a['state'] ] <=> $order[ $b['state'] ];
				return $by_state ? $by_state : $b['last'] <=> $a['last'];
			}
		);
		arsort( $agent['reads'] );
		$agents[ $key ] = $agent;
	}
	uasort(
		$agents,
		static function ( $a, $b ) {
			return $b['last'] <=> $a['last'];
		}
	);

	$full = count( $log ) >= tlkp_get_settings()['log_limit'];
	return array(
		'agents' => array_values( $agents ),
		'totals' => $totals,
		'starts' => $full && $log[0]['time'] > $from ? (int) $log[0]['time'] : 0,
	);
}

/**
 * @param string $state From tlkp_feed_state().
 * @return string
 */
function tlkp_feed_state_label( $state ) {
	$labels = array(
		'waiting'   => __( 'Waiting for you', 'tillkeeper' ),
		'blocked'   => __( 'Blocked', 'tillkeeper' ),
		'failed'    => __( 'Failed', 'tillkeeper' ),
		'done'      => __( 'Done', 'tillkeeper' ),
		'approved'  => __( 'Approved', 'tillkeeper' ),
		'rejected'  => __( 'Rejected', 'tillkeeper' ),
		'requested' => __( 'Asked for approval', 'tillkeeper' ),
		'preview'   => __( 'Preview, not applied', 'tillkeeper' ),
		'expired'   => __( 'Not decided', 'tillkeeper' ),
	);
	return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
}

/**
 * @param string $name Ability name.
 * @return string The ability's own label ("Update product"), or its name when it isn't registered.
 */
function tlkp_ability_label( $name ) {
	$ability = function_exists( 'wp_has_ability' ) && wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
	return $ability ? $ability->get_label() : (string) $name;
}

/**
 * One line of the feed, without its state and time.
 *
 * @param array $line Line from tlkp_feed().
 * @return string e.g. "Update product: Ceramic lamp #12 (3 times)".
 */
function tlkp_feed_line_text( array $line ) {
	$text = tlkp_ability_label( $line['ability'] );
	if ( $line['object_id'] ) {
		/* translators: 1: action, e.g. "Update product", 2: what it was done to, e.g. "Ceramic lamp #12". */
		$text = sprintf( __( '%1$s: %2$s', 'tillkeeper' ), $text, tlkp_object_label( $line['object_type'], $line['object_id'] ) );
	}
	if ( $line['times'] > 1 ) {
		/* translators: 1: what was done, 2: how many times. */
		$text = sprintf( _n( '%1$s (%2$s time)', '%1$s (%2$s times)', $line['times'], 'tillkeeper' ), $text, number_format_i18n( $line['times'] ) );
	}
	if ( $line['by'] ) {
		/* translators: 1: what was done, 2: user who approved or rejected it. */
		$text = sprintf( __( '%1$s, decided by %2$s', 'tillkeeper' ), $text, tlkp_user_label( $line['by'] ) );
	}
	return $text;
}

/**
 * @param array<string, int> $reads Object type => number of reads.
 * @return string e.g. "Looked up: products (23), orders (4)".
 */
function tlkp_feed_reads_text( array $reads ) {
	$labels = array(
		'product'  => __( 'products', 'tillkeeper' ),
		'order'    => __( 'orders', 'tillkeeper' ),
		'customer' => __( 'customers', 'tillkeeper' ),
		''         => __( 'other', 'tillkeeper' ),
	);
	$parts  = array();
	foreach ( $reads as $type => $times ) {
		$parts[] = sprintf( '%1$s (%2$s)', isset( $labels[ $type ] ) ? $labels[ $type ] : $type, number_format_i18n( $times ) );
	}
	/* translators: %s: list such as "products (23), orders (4)", with the number of lookups. */
	return sprintf( __( 'Looked up without changing anything: %s', 'tillkeeper' ), implode( ', ', $parts ) );
}

/**
 * @param array<string, int> $totals From tlkp_feed().
 * @return string e.g. "12 changes, 1 waiting for you, 2 blocked, 40 lookups".
 */
function tlkp_feed_totals_text( array $totals ) {
	/* translators: %s: number. */
	$parts = array( sprintf( _n( '%s change', '%s changes', $totals['changes'], 'tillkeeper' ), number_format_i18n( $totals['changes'] ) ) );
	if ( $totals['waiting'] ) {
		/* translators: %s: number of requests. */
		$parts[] = sprintf( _n( '%s waiting for you', '%s waiting for you', $totals['waiting'], 'tillkeeper' ), number_format_i18n( $totals['waiting'] ) );
	}
	if ( $totals['blocked'] ) {
		/* translators: %s: number of refused calls. */
		$parts[] = sprintf( _n( '%s blocked', '%s blocked', $totals['blocked'], 'tillkeeper' ), number_format_i18n( $totals['blocked'] ) );
	}
	/* translators: %s: number. */
	$parts[] = sprintf( _n( '%s lookup', '%s lookups', $totals['reads'], 'tillkeeper' ), number_format_i18n( $totals['reads'] ) );
	return implode( ', ', $parts );
}

/**
 * The feed on the Tillkeeper page.
 */
function tlkp_render_feed() {
	$periods = tlkp_feed_periods();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
	$current = isset( $_GET['period'] ) ? sanitize_key( wp_unslash( $_GET['period'] ) ) : 'today';
	$current = isset( $periods[ $current ] ) ? $current : 'today';
	$feed    = tlkp_feed( $periods[ $current ]['from'], $periods[ $current ]['to'] );
	$format  = 'week' === $current ? 'M j, H:i' : 'H:i';
	?>
	<h2 id="tlkp-feed"><?php esc_html_e( 'What agents did', 'tillkeeper' ); ?></h2>
	<p class="tlkp-log-tools">
		<?php $links = array(); ?>
		<?php
		foreach ( $periods as $key => $period ) {
			$links[] = sprintf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url( admin_url( 'admin.php?page=tillkeeper&period=' . $key . '#tlkp-feed' ) ),
				$key === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $period['label'] )
			);
		}
		echo implode( ' | ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
		?>
	</p>
	<?php if ( $feed['starts'] ) : ?>
		<p class="description">
			<?php
			/* translators: %s: date and time. */
			echo esc_html( sprintf( __( 'The log is full and starts at %s, so earlier activity is missing here. You can keep a longer log under Protection.', 'tillkeeper' ), wp_date( 'Y-m-d H:i', $feed['starts'] ) ) );
			?>
		</p>
	<?php endif; ?>
	<?php if ( ! $feed['agents'] ) : ?>
		<p><?php esc_html_e( 'No agent did anything in this period.', 'tillkeeper' ); ?></p>
		<?php return; ?>
	<?php endif; ?>

	<p><strong><?php echo esc_html( tlkp_feed_totals_text( $feed['totals'] ) ); ?></strong></p>
	<?php foreach ( $feed['agents'] as $agent ) : ?>
		<div class="tlkp-agent">
			<h3>
				<?php echo esc_html( $agent['label'] ); ?>
				<span class="tlkp-when"><?php echo esc_html( tlkp_feed_time_range( $agent['first'], $agent['last'], $format ) ); ?></span>
			</h3>
			<?php if ( $agent['lines'] ) : ?>
				<ul>
					<?php foreach ( array_slice( $agent['lines'], 0, 50 ) as $line ) : ?>
						<li>
							<span class="tlkp-state tlkp-state-<?php echo esc_attr( $line['state'] ); ?>"><?php echo esc_html( tlkp_feed_state_label( $line['state'] ) ); ?></span>
							<?php echo esc_html( tlkp_feed_line_text( $line ) ); ?>
							<span class="tlkp-when"><?php echo esc_html( tlkp_feed_time_range( $line['first'], $line['last'], $format ) ); ?></span>
							<?php if ( '' !== $line['note'] ) : ?>
								<br /><span class="description"><?php echo esc_html( $line['note'] ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php if ( count( $agent['lines'] ) > 50 ) : ?>
					<p>
						<?php
						/* translators: %d: number of lines not shown. */
						echo esc_html( sprintf( _n( '…and %d more. See the full log below.', '…and %d more. See the full log below.', count( $agent['lines'] ) - 50, 'tillkeeper' ), count( $agent['lines'] ) - 50 ) );
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( $agent['reads'] ) : ?>
				<p class="description"><?php echo esc_html( tlkp_feed_reads_text( $agent['reads'] ) ); ?></p>
			<?php endif; ?>
		</div>
	<?php endforeach; ?>
	<?php
}

/**
 * @param int    $first  Unix time.
 * @param int    $last   Unix time.
 * @param string $format Date format.
 * @return string "14:05" or "14:05–15:20".
 */
function tlkp_feed_time_range( $first, $last, $format ) {
	$from = wp_date( $format, $first );
	$to   = wp_date( $format, $last );
	return $from === $to ? $from : $from . '–' . $to;
}
