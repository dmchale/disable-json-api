<?php
/**
 * What changed tab: reviewing what 2.0 blocks that 1.x let through.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The What changed tab ("What changed" tab): shown after a 1.x migration while anything
 * is left to review. One box per role with changes (logged-out visitors first, then A–Z), each with
 * its own progress, filters, table and pager; one quiet line for the roles where nothing changed.
 */
final class What_Changed_Tab {

	const PER_PAGE = 10;

	/**
	 * The admin-post action, and its nonce action, of every button on the tab.
	 */
	const ACT = 'disable_rest_api_changed';

	/**
	 * Adds the form handler.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::ACT, array( self::class, 'handle' ) );
	}

	/**
	 * Handles Allow again, Keep blocked and Undo for one endpoint, and the two bulk actions for one
	 * role's list. Each is one save, so one History version. Allowing adds an endpoint rule only,
	 * never a family or group rule (7.1). Only endpoints on that role's list are touched.
	 */
	public static function handle() {
		check_admin_referer( self::ACT );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- matched against the role's list below.
		$who   = isset( $_REQUEST['who'] ) && is_string( $_REQUEST['who'] ) ? wp_unslash( $_REQUEST['who'] ) : '';
		$route = isset( $_REQUEST['route'] ) && is_string( $_REQUEST['route'] ) ? wp_unslash( $_REQUEST['route'] ) : '';
		// phpcs:enable
		$act  = isset( $_REQUEST['do'] ) ? sanitize_key( wp_unslash( $_REQUEST['do'] ) ) : '';
		$view = isset( $_REQUEST['view'] ) ? sanitize_key( wp_unslash( $_REQUEST['view'] ) ) : '';
		$list = What_Changed::entries()[ $who ] ?? null;
		$bulk = in_array( $act, array( 'allow_all', 'keep_rest' ), true );
		if ( ! is_array( $list ) || ( ! $bulk && ! isset( $list[ $route ] ) ) || ! in_array( $act, array( 'allow', 'keep', 'undo', 'allow_all', 'keep_rest' ), true ) ) {
			wp_die( esc_html__( 'That endpoint isn\'t on the list any more. Reload the page and try again.', 'disable-json-api' ), 400 );
		}

		$settings = Settings::load();
		$visitors = Rules_Tab::VISITORS === $who;
		$rules    = $visitors ? ( $settings['logged_out'] ?? null ) : ( $settings['roles'][ $who ] ?? null );
		$kept     = What_Changed::kept( $settings );
		$mine     = $kept[ $who ] ?? array();
		$targets  = $bulk ? array_keys(
			array_filter(
				$list,
				function ( $entry ) {
					return 'review' === $entry[1];
				}
			)
		) : array( $route );

		foreach ( $targets as $target ) {
			$target = (string) $target;
			if ( 'allow' === $act || 'allow_all' === $act ) {
				// A listed endpoint is blocked, so these rules exist (an unmanaged role would allow it).
				if ( is_array( $rules ) ) {
					$rules['routes'][ $target ] = true;
				}
				$mine = array_diff( $mine, array( $target ) );
			} elseif ( 'keep' === $act || 'keep_rest' === $act ) {
				$mine[] = $target;
			} elseif ( 'allowed' === $list[ $target ][1] ) {
				if ( is_array( $rules ) ) {
					unset( $rules['routes'][ $target ] ); // Undo an allow: only an endpoint rule can be taken back here.
				}
			} else {
				$mine = array_diff( $mine, array( $target ) );
			}
		}
		if ( is_array( $rules ) ) {
			if ( empty( $rules['routes'] ) ) {
				unset( $rules['routes'] );
			}
			if ( $visitors ) {
				$settings['logged_out'] = $rules;
			} else {
				$settings['roles'][ $who ] = $rules;
			}
		}
		$mine = array_values( array_unique( $mine ) );
		if ( $mine ) {
			$kept[ $who ] = $mine;
		} else {
			unset( $kept[ $who ] );
		}
		if ( $kept ) {
			$settings['migration']['kept'] = $kept;
		} else {
			unset( $settings['migration']['kept'] );
		}

		$notices = array(
			'allow'     => 'changed-allowed',
			'keep'      => 'changed-kept',
			'undo'      => 'changed-undone',
			'allow_all' => 'changed-allowed-all',
			'keep_rest' => 'changed-kept-rest',
		);
		$notice  = Settings::save( $settings, 'changed' ) ? $notices[ $act ] : 'changed-nothing';
		if ( ! What_Changed::to_review() ) {
			Admin::redirect( 'changed-done' ); // The tab is gone now.
		}
		$args = array_filter(
			array(
				'who'   => rawurlencode( $who ),
				'view'  => 'review' === $view ? '' : $view,
				'paged' => isset( $_REQUEST['paged'] ) ? absint( $_REQUEST['paged'] ) : '',
				// For the message's Undo link.
				'route' => in_array( $act, array( 'allow', 'keep' ), true ) ? rawurlencode( $route ) : '',
			)
		);
		Admin::redirect( $notice, 'changed', $args, self::anchor( $who ) );
	}

	/**
	 * The URL of one action: a nonce'd admin-post link, for the message's Undo.
	 *
	 * @param string $who   Whose list.
	 * @param string $route Endpoint.
	 * @return string
	 */
	private static function undo_url( $who, $route ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACT,
					'do'     => 'undo',
					'who'    => rawurlencode( $who ),
					'route'  => rawurlencode( $route ),
				),
				admin_url( 'admin-post.php' )
			),
			self::ACT
		);
	}

	/**
	 * The tab's messages after an action. Allow again and Keep blocked carry an Undo for that endpoint;
	 * the bulk actions point to History, where they're one version each.
	 *
	 * @return array
	 */
	private static function notices() {
		$history = ' <a href="' . esc_url( Admin::url( 'settings' ) . '#dra-history' ) . '">' . esc_html__( 'Settings › History', 'disable-json-api' ) . '</a>';
		$undo    = '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only builds a link for an endpoint on the list; undoing is nonce'd.
		$who   = isset( $_GET['who'] ) && is_string( $_GET['who'] ) ? wp_unslash( $_GET['who'] ) : '';
		$route = isset( $_GET['route'] ) && is_string( $_GET['route'] ) ? wp_unslash( $_GET['route'] ) : '';
		// phpcs:enable
		if ( isset( What_Changed::entries()[ $who ][ $route ] ) ) {
			$undo = ' <a href="' . esc_url( self::undo_url( $who, $route ) ) . '">' . esc_html__( 'Undo', 'disable-json-api' ) . '</a>';
		}
		return array(
			'changed-allowed'     => array( esc_html__( 'Allowed again.', 'disable-json-api' ) . $undo, 'success' ),
			'changed-kept'        => array( esc_html__( 'Kept blocked.', 'disable-json-api' ) . $undo, 'success' ),
			'changed-undone'      => array( esc_html__( 'Undone. It\'s back in To review.', 'disable-json-api' ), 'success' ),
			'changed-allowed-all' => array( esc_html__( 'Allowed them all again, as one change you can undo from', 'disable-json-api' ) . $history . '.', 'success' ),
			'changed-kept-rest'   => array( esc_html__( 'Kept the rest blocked, as one change you can undo from', 'disable-json-api' ) . $history . '.', 'success' ),
			'changed-nothing'     => array( esc_html__( 'Nothing to change: that was already done.', 'disable-json-api' ), 'info' ),
		);
	}

	/**
	 * One action's button, as its own small form.
	 *
	 * @param string $who    Whose list.
	 * @param string $act    Action.
	 * @param string $route  Endpoint, '' for a bulk action.
	 * @param string $label  Button text.
	 * @param string $classes Button classes.
	 * @param string $view    The filter being shown, to come back to.
	 * @param int    $paged   The page being shown.
	 * @return string Escaped HTML.
	 */
	private static function form( $who, $act, $route, $label, $classes, $view, $paged ) {
		$fields = array(
			'action' => self::ACT,
			'do'     => $act,
			'who'    => $who,
			'route'  => $route,
			'view'   => $view,
			'paged'  => $paged > 1 ? (string) $paged : '',
		);
		$html   = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dra-inline">';
		foreach ( array_filter( $fields, 'strlen' ) as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		// The nonce by hand: wp_nonce_field() would repeat its id on every row.
		$html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACT ) ) . '">';
		return $html . '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * The filters: state => label.
	 *
	 * @return array
	 */
	private static function views() {
		return array(
			'review'  => __( 'To review', 'disable-json-api' ),
			'allowed' => __( 'Allowed again', 'disable-json-api' ),
			'kept'    => __( 'Kept blocked', 'disable-json-api' ),
		);
	}

	/**
	 * Who a list is for, as shown.
	 *
	 * @param string $who   Rules_Tab::VISITORS or a role slug.
	 * @param array  $names Role slug => translated name.
	 * @return string
	 */
	private static function name( $who, array $names ) {
		return Rules_Tab::VISITORS === $who ? __( 'Logged-out visitors', 'disable-json-api' ) : ( $names[ $who ] ?? $who );
	}

	/**
	 * The tab's URL with this box's filter and page, landing on the box.
	 *
	 * @param string $who  Whose box.
	 * @param string $view Filter.
	 * @param int    $page Page.
	 * @return string
	 */
	private static function url( $who, $view, $page = 1 ) {
		$args = array_filter(
			array(
				'who'   => rawurlencode( $who ),
				'view'  => 'review' === $view ? '' : $view,
				'paged' => $page > 1 ? $page : '',
			),
			'strlen'
		);
		return add_query_arg( $args, Admin::url( 'changed' ) ) . '#' . self::anchor( $who );
	}

	/**
	 * A box's id.
	 *
	 * @param string $who Whose box.
	 * @return string
	 */
	private static function anchor( $who ) {
		return 'dra-changed-' . sanitize_html_class( $who );
	}

	/**
	 * How many times the denied log has blocked each endpoint for these people. The log only exists in
	 * 2.0, so every count is since the upgrade.
	 *
	 * @param string $who Rules_Tab::VISITORS or a role slug.
	 * @return array Route => times.
	 */
	private static function blocked( $who ) {
		$times = array();
		foreach ( Denied_Log::entries() as $entry ) {
			$roles = ! empty( $entry['signed_in'] ) && is_array( $entry['roles'] ?? null ) ? $entry['roles'] : array();
			// Signed in with no role gets the logged-out rules, so it counts for visitors.
			$counts = Rules_Tab::VISITORS === $who ? ! $roles : in_array( $who, $roles, true );
			if ( $counts && is_string( $entry['route'] ?? null ) ) {
				$times[ $entry['route'] ] = ( $times[ $entry['route'] ] ?? 0 ) + (int) ( $entry['count'] ?? 0 );
			}
		}
		return $times;
	}

	/**
	 * Prints the tab.
	 */
	public static function render() {
		Admin::notice( self::notices() );
		$names   = array_map( 'translate_user_role', wp_roles()->get_names() );
		$entries = What_Changed::entries();
		uksort(
			$entries,
			function ( $a, $b ) use ( $names ) {
				return array( Rules_Tab::VISITORS !== $a, self::name( (string) $a, $names ) ) <=> array( Rules_Tab::VISITORS !== $b, self::name( (string) $b, $names ) );
			}
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only picks the filter and page shown.
		$picked = isset( $_GET['who'] ) ? sanitize_text_field( wp_unslash( $_GET['who'] ) ) : '';
		$view   = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		// phpcs:enable
		?>
		<div class="dra-box dra-intro">
			<div>
				<p><?php esc_html_e( 'These are the endpoints your 1.x settings let through that 2.0 now blocks, for each role that only gets what you allow.', 'disable-json-api' ); ?></p>
				<ul class="dra-desc dra-bullets">
					<li><?php esc_html_e( 'Plugins added them after your settings were last saved in 1.x.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( '1.x let new endpoints through without asking; 2.0 blocks anything you haven\'t allowed.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'Allow the ones each role needs, and keep the rest blocked.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'This tab will disappear once you have reviewed all items here.', 'disable-json-api' ); ?></li>
				</ul>
			</div>
		</div>
		<?php
		foreach ( $entries as $who => $items ) {
			$who = (string) $who;
			self::render_box( $who, $items, $names, $who === $picked ? $view : '', $who === $picked ? $paged : 1 );
		}

		// Roles 1.x managed where nothing changed ("Roles with nothing to review get a single quiet line").
		$unchanged = array();
		$old       = get_option( Settings::OPTION_1X );
		foreach ( is_array( $old['roles'] ?? null ) ? array_keys( $old['roles'] ) : array() as $slug ) {
			$who = 'none' === $slug ? Rules_Tab::VISITORS : (string) $slug;
			if ( ! isset( $entries[ $who ] ) && ( Rules_Tab::VISITORS === $who || ( isset( $names[ $who ] ) && ! in_array( $who, Admin::locked_roles(), true ) ) ) ) {
				$unchanged[] = self::name( $who, $names );
			}
		}
		if ( $unchanged ) {
			?>
			<p class="dra-box dra-quiet">
				<span class="dashicons dashicons-yes" aria-hidden="true"></span>
				<span>
					<?php
					/* translators: %s: who, e.g. "Editor and Subscriber" */
					printf( esc_html__( '%s: nothing changed. Everything they could reach in 1.x is still allowed.', 'disable-json-api' ), '<b>' . esc_html( wp_sprintf( '%l', $unchanged ) ) . '</b>' );
					?>
				</span>
			</p>
			<?php
		}
	}

	/**
	 * Prints one role's box: what changed, progress, filters, table and pager.
	 *
	 * @param string $who   Whose list.
	 * @param array  $items Route => array( namespace, state ).
	 * @param array  $names Role names.
	 * @param string $view  Picked filter.
	 * @param int    $paged Picked page.
	 */
	private static function render_box( $who, array $items, array $names, $view, $paged ) {
		$views  = self::views();
		$view   = isset( $views[ $view ] ) ? $view : 'review';
		$counts = array_fill_keys( array_keys( $views ), 0 );
		foreach ( $items as list( , $state ) ) {
			++$counts[ $state ];
		}
		$total    = count( $items );
		$reviewed = $total - $counts['review'];
		$shown    = array_filter(
			$items,
			function ( $entry ) use ( $view ) {
				return $entry[1] === $view;
			}
		);
		$pages    = max( 1, (int) ceil( count( $shown ) / self::PER_PAGE ) );
		$paged    = min( $pages, max( 1, $paged ) );
		$times    = 'off' === Denied_Log::level() ? null : self::blocked( $who );
		$id       = self::anchor( $who );
		$settings = Settings::load();
		$rules    = Rules_Tab::VISITORS === $who ? ( $settings['logged_out'] ?? array() ) : ( $settings['roles'][ $who ] ?? array() );
		?>
		<section class="dra-box dra-changed" id="<?php echo esc_attr( $id ); ?>" aria-labelledby="<?php echo esc_attr( $id ); ?>-h">
			<div class="dra-changed-intro">
				<h2 id="<?php echo esc_attr( $id ); ?>-h">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: who, e.g. "Logged-out visitors", 2: number of endpoints */
							_n( '%1$s: %2$s endpoint that was open in 1.x is now blocked', '%1$s: %2$s endpoints that were open in 1.x are now blocked', $total, 'disable-json-api' ),
							self::name( $who, $names ),
							number_format_i18n( $total )
						)
					);
					?>
				</h2>
				<p class="dra-progress">
					<progress value="<?php echo esc_attr( $reviewed ); ?>" max="<?php echo esc_attr( $total ); ?>" aria-labelledby="<?php echo esc_attr( $id ); ?>-p"></progress>
					<b id="<?php echo esc_attr( $id ); ?>-p">
						<?php
						/* translators: 1: number reviewed, 2: total */
						echo esc_html( sprintf( __( '%1$s of %2$s reviewed', 'disable-json-api' ), number_format_i18n( $reviewed ), number_format_i18n( $total ) ) );
						?>
					</b>
				</p>
				<?php if ( $counts['review'] ) : ?>
					<div class="dra-bulk">
						<?php
						// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- form() escapes.
						/* translators: %s: number of endpoints */
						echo self::form( $who, 'allow_all', '', sprintf( _n( 'Allow %s again', 'Allow all %s again', $counts['review'], 'disable-json-api' ), number_format_i18n( $counts['review'] ) ), 'button', $view, $paged );
						echo self::form( $who, 'keep_rest', '', __( 'Keep the rest blocked', 'disable-json-api' ), 'button-link', $view, $paged );
						// phpcs:enable
						?>
						<span class="dra-desc"><?php esc_html_e( 'Both are saved right away as one change you can undo from Settings › History. Allowing adds a rule for each endpoint only, never for whole families or groups.', 'disable-json-api' ); ?></span>
					</div>
				<?php endif; ?>
			</div>

			<ul class="subsubsub dra-views">
				<?php foreach ( $views as $state => $label ) : ?>
					<li>
						<a href="<?php echo esc_url( self::url( $who, $state ) ); ?>"<?php echo $view === $state ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?> <span class="count">(<?php echo esc_html( number_format_i18n( $counts[ $state ] ) ); ?>)</span></a><?php echo 'kept' === $state ? '' : ' |'; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<div class="dra-scroll">
				<table class="wp-list-table widefat striped dra-changed-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Endpoint', 'disable-json-api' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Group', 'disable-json-api' ); ?></th>
							<?php if ( null !== $times ) : ?>
								<th scope="col" class="dra-num"><?php esc_html_e( 'Blocked since upgrading', 'disable-json-api' ); ?></th>
							<?php endif; ?>
							<th scope="col" class="dra-acts"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'disable-json-api' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( ! $shown ) : ?>
							<tr><td colspan="<?php echo null === $times ? 3 : 4; ?>"><?php esc_html_e( 'Nothing here.', 'disable-json-api' ); ?></td></tr>
						<?php endif; ?>
						<?php foreach ( array_slice( $shown, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE, true ) as $route => list( $route_namespace ) ) : ?>
							<tr>
								<td><span class="dra-path"><?php echo Route_Names::route_name( (string) $route, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in route_name(). ?></span></td>
								<td><?php echo esc_html( Route_Names::group_name( $route_namespace ) ); ?></td>
								<?php if ( null === $times ) : ?>
									<?php // Logging is off: no column, rather than "not yet" everywhere. ?>
								<?php elseif ( empty( $times[ $route ] ) ) : ?>
									<td class="dra-num dra-desc"><?php esc_html_e( 'not yet', 'disable-json-api' ); ?></td>
								<?php else : ?>
									<td class="dra-num">
										<?php
										/* translators: %s: number of times */
										echo esc_html( sprintf( _n( '%s time', '%s times', $times[ $route ], 'disable-json-api' ), number_format_i18n( $times[ $route ] ) ) );
										?>
									</td>
								<?php endif; ?>
								<td class="dra-acts">
									<?php
									// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- form() escapes.
									$route = (string) $route;
									if ( 'review' === $view ) {
										echo self::form( $who, 'allow', $route, __( 'Allow again', 'disable-json-api' ), 'button button-small', $view, $paged );
										echo self::form( $who, 'keep', $route, __( 'Keep blocked', 'disable-json-api' ), 'button button-small', $view, $paged );
									} elseif ( 'kept' === $view || true === ( $rules['routes'][ $route ] ?? null ) ) {
										// An endpoint allowed by a family or group rule has no endpoint rule to take back here.
										echo self::form( $who, 'undo', $route, __( 'Undo', 'disable-json-api' ), 'button-link', $view, $paged );
									}
									// phpcs:enable
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php
			Admin::render_pager(
				count( $shown ),
				self::PER_PAGE,
				$paged,
				/* translators: %s: who, e.g. "Logged-out visitors" */
				sprintf( __( '%s: what changed, pages', 'disable-json-api' ), self::name( $who, $names ) ),
				function ( $page ) use ( $who, $view ) {
					return self::url( $who, $view, $page );
				}
			);
			?>
		</section>
		<?php
	}
}
