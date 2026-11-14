<?php
/**
 * Denied tab: the requests this plugin blocked recently.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the denied log ("Denied tab details"): signed-in users first and in full, since
 * a blocked signed-in user is more likely real breakage, then logged-out visitors, 10 per page.
 */
final class Denied_Tab {

	/**
	 * Logged-out entries per page.
	 */
	const PER_PAGE = 10;

	/**
	 * Sortable columns => the order a first click sorts them in. The first is the default.
	 */
	const SORTS = array(
		'times'    => 'desc',
		'endpoint' => 'asc',
		'last'     => 'desc',
	);

	/**
	 * Form action (and nonce action) for "Clear log".
	 */
	const CLEAR = 'disable_rest_api_clear_denied_log';

	/**
	 * Form action (and nonce action) for Ignore and Stop ignoring.
	 */
	const IGNORE = 'disable_rest_api_ignore_denied';

	/**
	 * Which entries the page lists: '' for the ones not ignored, 'ignored' for the rest.
	 *
	 * @var string
	 */
	private static $view = '';

	/**
	 * Each list's own sort, 'signed' and 'visitors' => array( orderby, order ).
	 *
	 * @var array
	 */
	private static $sorts = array();

	/**
	 * Current page of the logged-out list.
	 *
	 * @var int
	 */
	private static $paged = 1;

	/**
	 * Adds the tab's form handlers.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::CLEAR, array( self::class, 'handle_clear' ) );
		add_action( 'admin_post_' . self::IGNORE, array( self::class, 'handle_ignore' ) );
	}

	/**
	 * Handles the Ignore and Stop ignoring form POST, then goes back to the list the entry was on.
	 */
	public static function handle_ignore() {
		check_admin_referer( self::IGNORE );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
		$key    = isset( $_POST['entry'] ) && is_string( $_POST['entry'] ) ? wp_unslash( $_POST['entry'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only used as a lookup key; an unknown one changes nothing.
		$ignore = ! empty( $_POST['ignore'] );

		// An entry gone since the page loaded (cap, Clear log) needs nothing more.
		$found = Denied_Log::set_ignored( $key, $ignore );
		Admin::redirect( $found ? ( $ignore ? 'ignored' : 'unignored' ) : '', 'denied', $ignore ? array() : array( 'view' => 'ignored' ) );
	}

	/**
	 * Handles the "Clear log" form POST: deletes every entry, ignored ones included, then goes back to the tab.
	 */
	public static function handle_clear() {
		check_admin_referer( self::CLEAR );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}

		Denied_Log::clear();
		Admin::redirect( 'log-cleared', 'denied' );
	}

	/**
	 * Messages a form handler can ask for after redirecting back (Admin::notice()).
	 *
	 * @return array Key => array( text, type ).
	 */
	public static function notices() {
		return array(
			'log-cleared' => array( __( 'Cleared the denied log.', 'disable-json-api' ), 'success' ),
			'ignored'     => array( __( 'Ignored. It stays blocked, and you\'ll find it under Ignored.', 'disable-json-api' ), 'success' ),
			'unignored'   => array( __( 'No longer ignored. It\'s back in the main list.', 'disable-json-api' ), 'success' ),
		);
	}

	/**
	 * URL of the tab on the current view, with more query args.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	private static function url( array $args = array() ) {
		return add_query_arg( $args + ( '' === self::$view ? array() : array( 'view' => self::$view ) ), Admin::url( 'denied' ) );
	}

	/**
	 * Prints the tab.
	 */
	public static function render() {
		Admin::notice( self::notices() );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only picks the sort and page shown.
		foreach ( array( 'signed', 'visitors' ) as $table ) {
			$orderby               = isset( $_GET[ $table . '_orderby' ] ) && is_string( $_GET[ $table . '_orderby' ] ) && isset( self::SORTS[ $_GET[ $table . '_orderby' ] ] ) ? sanitize_key( $_GET[ $table . '_orderby' ] ) : array_key_first( self::SORTS );
			$order                 = isset( $_GET[ $table . '_order' ] ) && in_array( $_GET[ $table . '_order' ], array( 'asc', 'desc' ), true ) ? sanitize_key( $_GET[ $table . '_order' ] ) : self::SORTS[ $orderby ];
			self::$sorts[ $table ] = array( $orderby, $order );
		}
		$paged      = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		self::$view = isset( $_GET['view'] ) && 'ignored' === $_GET['view'] ? 'ignored' : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		rest_get_server()->get_routes(); // Fills in the route options the rules check and "View in Rules" links read.
		$stored = Denied_Log::entries();
		// Entries the rules allow now are left out silently: whatever blocked them is fixed.
		$all         = Denied_Log::still_blocked( Settings::load() );
		$ignored     = array_filter(
			$all,
			function ( $entry ) {
				return ! empty( $entry['ignored'] );
			}
		);
		$entries     = 'ignored' === self::$view ? $ignored : array_diff_key( $all, $ignored );
		$signed      = self::sorted( array_filter( $entries, array( self::class, 'is_signed_in' ) ), ...self::$sorts['signed'] );
		$visits      = self::sorted( array_diff_key( $entries, $signed ), ...self::$sorts['visitors'] );
		$pages       = max( 1, (int) ceil( count( $visits ) / self::PER_PAGE ) );
		self::$paged = min( $pages, max( 1, $paged ) );
		$level       = Denied_Log::level();
		?>
		<div class="dra-box dra-intro">
			<div>
				<p><?php esc_html_e( 'View all recently blocked requests below. Allow any endpoints that you want from here.', 'disable-json-api' ); ?></p>
				<p class="dra-desc">
					<?php
					/* translators: %d: how many entries the log keeps */
					echo esc_html( sprintf( __( 'The log keeps up to %d entries, one for each endpoint and who it blocked. When it\'s full, entries for logged-out visitors make room first.', 'disable-json-api' ), Denied_Log::CAP ) );
					?>
				</p>
				<?php
				// Its own line, since Change is about this setting only.
				$levels = array(
					'normal'   => __( 'Repeat blocks are counted at most once a minute per entry.', 'disable-json-api' ),
					'vigilant' => __( 'Every blocked request is counted.', 'disable-json-api' ),
				);
				?>
				<?php if ( isset( $levels[ $level ] ) ) : ?>
					<p class="dra-desc"><?php echo esc_html( $levels[ $level ] ); ?> <a href="<?php echo esc_url( Admin::url( 'settings' ) . '#dra-denied-log' ); ?>"><?php esc_html_e( 'Change', 'disable-json-api' ); ?></a></p>
				<?php endif; ?>
			</div>
			<?php if ( $stored ) : ?>
				<?php
				$confirm = __( 'Clear the denied log?', 'disable-json-api' ) . "\n\n" . sprintf(
					/* translators: %d: number of log entries */
					_n( 'This permanently deletes %d entry. Your rules don\'t change.', 'This permanently deletes all %d entries. Your rules don\'t change.', count( $stored ), 'disable-json-api' ),
					count( $stored )
				);
				?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-dra-confirm="<?php echo esc_attr( $confirm ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::CLEAR ); ?>">
					<?php wp_nonce_field( self::CLEAR ); ?>
					<button type="submit" class="button dra-button-delete"><?php esc_html_e( 'Clear log…', 'disable-json-api' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php
		if ( 'off' === $level ) {
			wp_admin_notice(
				sprintf(
					/* translators: %s: link to the Settings tab */
					esc_html__( 'Logging is off, so new blocks aren\'t recorded. You can turn it on in %s.', 'disable-json-api' ),
					'<a href="' . esc_url( Admin::url( 'settings' ) . '#dra-denied-log' ) . '">' . esc_html__( 'Settings', 'disable-json-api' ) . '</a>'
				),
				array(
					'type'               => 'warning',
					'additional_classes' => array( 'inline' ),
				)
			);
		}
		$views = array(
			''        => array( __( 'All', 'disable-json-api' ), count( $all ) - count( $ignored ) ),
			'ignored' => array( __( 'Ignored', 'disable-json-api' ), count( $ignored ) ),
		);
		?>
		<ul class="subsubsub dra-views">
			<?php foreach ( $views as $view => $label ) : ?>
				<li>
					<a href="<?php echo esc_url( add_query_arg( '' === $view ? array() : array( 'view' => $view ), Admin::url( 'denied' ) ) ); ?>"<?php echo self::$view === $view ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $label[0] ); ?> <span class="count">(<?php echo esc_html( number_format_i18n( $label[1] ) ); ?>)</span></a><?php echo 'ignored' === $view ? '' : ' |'; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( 'ignored' === self::$view ) : ?>
			<p class="dra-desc dra-views-desc"><?php esc_html_e( 'Ignored entries stay blocked and keep counting. They\'re only kept out of the main list.', 'disable-json-api' ); ?></p>
		<?php endif; ?>
		<h2><?php esc_html_e( 'Signed-in users', 'disable-json-api' ); ?></h2>
		<p class="dra-desc"><?php esc_html_e( 'A blocked signed-in user may mean a feature on your site isn\'t working for them. All of them are listed here.', 'disable-json-api' ); ?></p>
		<?php self::render_table( $signed, 'signed', '' === self::$view ? __( 'No signed-in users have been blocked.', 'disable-json-api' ) : __( 'No ignored entries for signed-in users.', 'disable-json-api' ) ); ?>

		<h2><?php esc_html_e( 'Logged-out visitors', 'disable-json-api' ); ?></h2>
		<p class="dra-desc"><?php esc_html_e( 'Often bots probing your site. Allow only what your site needs.', 'disable-json-api' ); ?></p>
		<?php
		self::render_table( array_slice( $visits, ( self::$paged - 1 ) * self::PER_PAGE, self::PER_PAGE ), 'visitors', '' === self::$view ? __( 'No logged-out visitors have been blocked.', 'disable-json-api' ) : __( 'No ignored entries for logged-out visitors.', 'disable-json-api' ) );
		self::render_pager( count( $visits ), self::$paged, $pages );
	}

	/**
	 * Query args for both lists' sorts, so a link that changes one keeps the other.
	 *
	 * @param array $sorts 'signed' and 'visitors' => array( orderby, order ).
	 * @return array
	 */
	private static function sort_args( array $sorts ) {
		$args = array();
		foreach ( $sorts as $table => $sort ) {
			$args[ $table . '_orderby' ] = $sort[0];
			$args[ $table . '_order' ]   = $sort[1];
		}
		return $args;
	}

	/**
	 * Whether an entry is for a signed-in user.
	 *
	 * @param array $entry Log entry.
	 * @return bool
	 */
	public static function is_signed_in( array $entry ) {
		return ! empty( $entry['signed_in'] );
	}

	/**
	 * Entries in display order.
	 *
	 * @param array  $entries Log entries.
	 * @param string $orderby A key of SORTS.
	 * @param string $order   'asc' or 'desc'.
	 * @return array
	 */
	public static function sorted( array $entries, $orderby, $order ) {
		$key = function ( $entry ) use ( $orderby ) {
			$times = (int) ( $entry['count'] ?? 0 );
			$last  = (int) ( $entry['last'] ?? 0 );
			if ( 'endpoint' === $orderby ) {
				return array( Route_Names::route_name( (string) ( $entry['route'] ?? '' ) ), -$times );
			}
			return 'last' === $orderby ? array( $last, $times ) : array( $times, $last );
		};
		// Once per entry, not on every comparison: route_name() parses the whole pattern.
		$keys = array_map( $key, $entries );
		$sign = 'asc' === $order ? 1 : -1;
		uksort(
			$entries,
			function ( $a, $b ) use ( $keys, $sign ) {
				return $sign * ( $keys[ $a ] <=> $keys[ $b ] );
			}
		);
		return $entries;
	}

	/**
	 * Prints one list of entries.
	 *
	 * @param array  $entries Entries to show.
	 * @param string $table   'signed' (with a Who column) or 'visitors'.
	 * @param string $none    Text when there are none.
	 */
	private static function render_table( array $entries, $table, $none ) {
		$names = array_map( 'translate_user_role', wp_roles()->get_names() );
		$who   = 'signed' === $table;
		?>
		<div class="dra-scroll">
		<table class="wp-list-table widefat striped dra-denied">
			<thead>
				<tr>
					<?php self::render_heading( 'endpoint', __( 'Endpoint', 'disable-json-api' ), $table ); ?>
					<?php if ( $who ) : ?>
						<th scope="col"><?php esc_html_e( 'Who', 'disable-json-api' ); ?></th>
					<?php endif; ?>
					<th scope="col"><?php esc_html_e( 'Blocked by', 'disable-json-api' ); ?></th>
					<?php self::render_heading( 'times', __( 'Times', 'disable-json-api' ), $table ); ?>
					<?php self::render_heading( 'last', __( 'Last seen', 'disable-json-api' ), $table ); ?>
				</tr>
			</thead>
			<tbody>
				<?php if ( ! $entries ) : ?>
					<tr><td colspan="<?php echo $who ? 5 : 4; ?>"><?php echo esc_html( $none ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $entries as $key => $entry ) : ?>
					<tr>
						<td><?php self::render_endpoint( (string) $key, $entry, $names ); ?></td>
						<?php if ( $who ) : ?>
							<td><?php echo esc_html( self::who( $entry, $names ) ); ?></td>
						<?php endif; ?>
						<td><?php echo self::blocked_by( $entry, $names ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in blocked_by(). ?></td>
						<td class="dra-num"><?php echo esc_html( number_format_i18n( (int) ( $entry['count'] ?? 0 ) ) ); ?></td>
						<?php /* translators: date and time format for "Last seen", see https://www.php.net/manual/datetime.format.php */ ?>
						<td><?php echo esc_html( wp_date( __( 'j M, H:i', 'disable-json-api' ), (int) ( $entry['last'] ?? 0 ) ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * Prints a sortable column heading, in core's list-table markup.
	 *
	 * @param string $column A key of SORTS.
	 * @param string $label  Heading text.
	 * @param string $table  Which list: 'signed' or 'visitors'.
	 */
	private static function render_heading( $column, $label, $table ) {
		$sort    = self::$sorts[ $table ];
		$current = $sort[0] === $column;
		$next    = $current ? ( 'asc' === $sort[1] ? 'desc' : 'asc' ) : self::SORTS[ $column ];
		$args    = self::sort_args( array_replace( self::$sorts, array( $table => array( $column, $next ) ) ) );
		// Re-sorting the signed-in list keeps the logged-out list's page; re-sorting that list starts it over.
		if ( 'signed' === $table && self::$paged > 1 ) {
			$args['paged'] = self::$paged;
		}
		$url = self::url( $args );
		// Core's classes: "sorted <order>" for the current column, otherwise "sortable" plus the order a click won't give.
		$class = $current ? 'sorted ' . $sort[1] : 'sortable ' . ( 'asc' === $next ? 'desc' : 'asc' );
		?>
		<th scope="col" class="manage-column <?php echo esc_attr( $class . ( 'times' === $column ? ' dra-num' : '' ) ); ?>"<?php echo $current ? ' aria-sort="' . ( 'asc' === $sort[1] ? 'ascending' : 'descending' ) . '"' : ''; ?>>
			<a href="<?php echo esc_url( $url ); ?>">
				<span><?php echo esc_html( $label ); ?></span>
				<span class="sorting-indicators"><span class="sorting-indicator asc" aria-hidden="true"></span><span class="sorting-indicator desc" aria-hidden="true"></span></span>
				<span class="screen-reader-text"><?php echo 'asc' === $next ? esc_html__( 'Sort ascending.', 'disable-json-api' ) : esc_html__( 'Sort descending.', 'disable-json-api' ); ?></span>
			</a>
		</th>
		<?php
	}

	/**
	 * Prints an entry's endpoint, where it was blocked inside another request, and its actions.
	 *
	 * @param string $key   Entry key.
	 * @param array  $entry Log entry.
	 * @param array  $names Role slug => name.
	 */
	private static function render_endpoint( $key, array $entry, array $names ) {
		$route    = isset( $entry['route'] ) && is_string( $entry['route'] ) ? $entry['route'] : null;
		$endpoint = null === $route ? __( 'Paths that match no endpoint', 'disable-json-api' ) : Route_Names::route_name( $route );
		if ( null === $route ) {
			echo '<span class="dra-noroute">' . esc_html( $endpoint ) . '</span>';
		} else {
			echo '<span class="dra-path">' . Route_Names::route_name( $route, true ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Route_Names::route_name().
		}

		if ( ! empty( $entry['inside'] ) && is_string( $entry['inside'] ) ) {
			echo '<p class="dra-desc">';
			/* translators: %s: path of the request it was part of, e.g. /wp/v2/posts */
			printf( esc_html__( 'Blocked inside %s', 'disable-json-api' ), '<code>' . esc_html( $entry['inside'] ) . '</code>' );
			echo '</p>';
		}

		$ignored = ! empty( $entry['ignored'] );
		$confirm = '';
		if ( ! $ignored ) {
			$who     = self::is_signed_in( $entry ) ? self::who( $entry, $names ) : __( 'logged-out visitors', 'disable-json-api' );
			$confirm = sprintf(
				/* translators: 1: endpoint, e.g. /wp/v2/comments, 2: who it was blocked for, e.g. "logged-out visitors" or "Customer" */
				__( 'Ignore %1$s for %2$s?', 'disable-json-api' ),
				$endpoint,
				$who
			) . "\n\n" . __( 'It stays blocked. Ignoring only cleans up this list: it moves to Ignored, and later blocks are still counted there. You can bring it back from Ignored at any time.', 'disable-json-api' );
		}
		$actions   = array();
		$actions[] = sprintf(
			// The nonce by hand: wp_nonce_field() would repeat its id on every row.
			'<form method="post" action="%1$s" class="dra-inline"%2$s><input type="hidden" name="action" value="%3$s"><input type="hidden" name="entry" value="%4$s"><input type="hidden" name="ignore" value="%5$s"><input type="hidden" name="_wpnonce" value="%6$s"><button type="submit" class="button-link">%7$s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			$ignored ? '' : ' data-dra-confirm="' . esc_attr( $confirm ) . '"',
			esc_attr( self::IGNORE ),
			esc_attr( $key ),
			$ignored ? '0' : '1',
			esc_attr( wp_create_nonce( self::IGNORE ) ),
			$ignored ? esc_html__( 'Stop ignoring', 'disable-json-api' ) : esc_html__( 'Ignore', 'disable-json-api' )
		);

		// Only for an endpoint the site still has: the Rules tab can't show one that's gone.
		$options = null === $route ? null : rest_get_server()->get_route_options( $route );
		if ( is_array( $options ) ) {
			$reasons = is_array( $entry['reasons'] ?? null ) ? $entry['reasons'] : array();
			$url     = add_query_arg(
				array(
					'role'     => rawurlencode( (string) ( array_key_first( $reasons ) ?? Rules_Tab::VISITORS ) ),
					'group'    => rawurlencode( empty( $options['namespace'] ) ? Route_Names::NO_GROUP : (string) $options['namespace'] ),
					'endpoint' => rawurlencode( $route ),
				),
				Admin::url( 'rules' )
			) . '#' . Rules_Tab::TARGET;
			// Signed in with no role: the logged-out rules decide, so say that's where the link goes.
			$label     = self::is_signed_in( $entry ) && empty( $entry['roles'] ) ? __( 'View logged-out rules', 'disable-json-api' ) : __( 'View in Rules', 'disable-json-api' );
			$actions[] = '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '<div class="row-actions visible">' . implode( ' | ', $actions ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each action is escaped above.
	}

	/**
	 * Who a signed-in entry is: its roles' names.
	 *
	 * @param array $entry Log entry.
	 * @param array $names Role slug => name.
	 * @return string
	 */
	private static function who( array $entry, array $names ) {
		$roles = is_array( $entry['roles'] ?? null ) ? $entry['roles'] : array();
		if ( ! $roles ) {
			return __( 'Signed in, no role (gets the logged-out rules)', 'disable-json-api' );
		}
		$out = array();
		foreach ( $roles as $role ) {
			$out[] = $names[ $role ] ?? $role;
		}
		return implode( ', ', $out );
	}

	/**
	 * Why an entry was blocked, one line per role: a rule the admin set, or the role's default.
	 *
	 * @param array $entry Log entry.
	 * @param array $names Role slug => name.
	 * @return string Escaped HTML.
	 */
	public static function blocked_by( array $entry, array $names ) {
		$reasons = is_array( $entry['reasons'] ?? null ) ? $entry['reasons'] : array();
		$lines   = array();
		foreach ( $reasons as $who => $by ) {
			$name = Denied_Log::LOGGED_OUT === $who ? '' : ( $names[ $who ] ?? $who );
			if ( ! is_array( $by ) || ! isset( $by[0], $by[1] ) ) {
				/* translators: %s: role name */
				$text    = '' === $name ? __( 'Default', 'disable-json-api' ) : sprintf( __( '%s\'s default', 'disable-json-api' ), $name );
				$lines[] = '<span class="dra-reason is-default">' . esc_html( $text ) . '</span>';
				continue;
			}
			if ( 'routes' === $by[0] ) {
				$text = __( 'Your endpoint rule', 'disable-json-api' );
			} else {
				/* translators: %s: name of a group or family, e.g. "Users" or "WordPress core" */
				$text = sprintf( __( 'Your %s rule', 'disable-json-api' ), 'prefixes' === $by[0] ? Route_Names::prefix_name( (string) $by[1] ) : Route_Names::group_name( (string) $by[1] ) );
			}
			if ( '' !== $name && count( $reasons ) > 1 ) {
				/* translators: 1: role name, 2: the rule, e.g. "Your Users rule" */
				$text = sprintf( __( '%1$s: %2$s', 'disable-json-api' ), $name, $text );
			}
			$lines[] = '<span class="dra-reason">' . esc_html( $text ) . '</span>';
		}
		return $lines ? implode( '<br>', $lines ) : '&mdash;';
	}

	/**
	 * Prints the logged-out list's pager, in core's list-table markup.
	 *
	 * @param int $total Entries in the list.
	 * @param int $paged Current page.
	 * @param int $pages Pages.
	 */
	private static function render_pager( $total, $paged, $pages ) {
		if ( $pages < 2 ) {
			return;
		}
		$url = function ( $page ) {
			return self::url( self::sort_args( self::$sorts ) + array( 'paged' => $page ) );
		};
		?>
		<div class="tablenav bottom">
			<nav class="tablenav-pages" aria-label="<?php esc_attr_e( 'Logged-out visitors pages', 'disable-json-api' ); ?>">
				<span class="displaying-num">
					<?php
					/* translators: 1: first entry shown, 2: last entry shown, 3: total entries */
					echo esc_html( sprintf( __( '%1$s–%2$s of %3$s', 'disable-json-api' ), number_format_i18n( ( $paged - 1 ) * self::PER_PAGE + 1 ), number_format_i18n( min( $total, $paged * self::PER_PAGE ) ), number_format_i18n( $total ) ) );
					?>
				</span>
				<span class="pagination-links">
					<?php if ( $paged > 1 ) : ?>
						<a class="prev-page button" href="<?php echo esc_url( $url( $paged - 1 ) ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Previous page', 'disable-json-api' ); ?></span><span aria-hidden="true">&lsaquo;</span></a>
					<?php else : ?>
						<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&lsaquo;</span>
					<?php endif; ?>
					<span class="paging-input">
						<?php
						/* translators: 1: current page, 2: total pages */
						echo esc_html( sprintf( __( '%1$s of %2$s', 'disable-json-api' ), number_format_i18n( $paged ), number_format_i18n( $pages ) ) );
						?>
					</span>
					<?php if ( $paged < $pages ) : ?>
						<a class="next-page button" href="<?php echo esc_url( $url( $paged + 1 ) ); ?>"><span class="screen-reader-text"><?php esc_html_e( 'Next page', 'disable-json-api' ); ?></span><span aria-hidden="true">&rsaquo;</span></a>
					<?php else : ?>
						<span class="tablenav-pages-navspan button disabled" aria-hidden="true">&rsaquo;</span>
					<?php endif; ?>
				</span>
			</nav>
		</div>
		<?php
	}
}
