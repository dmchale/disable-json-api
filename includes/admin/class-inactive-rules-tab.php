<?php
/**
 * Inactive rules tab: stored rules for endpoints the site doesn't have right now.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Inactive rules tab (rules model point 5 and "Inactive rules" tab): shown while any
 * stored rule matches no endpoint on the site. They do nothing now and apply again if the endpoints
 * come back, so they're never removed automatically. A rule that blocks for a role whose default
 * allows is "risky": if an update renamed the endpoint, the new one is only covered by that default.
 */
final class Inactive_Rules_Tab {

	const PER_PAGE = 20;

	/**
	 * The admin-post action, and its nonce action, of Remove selected and Remove all.
	 */
	const ACT = 'disable_rest_api_inactive';

	/**
	 * Adds the form handler.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::ACT, array( self::class, 'handle' ) );
	}

	/**
	 * A rule's id in the form: its who, level and key don't fit a field value safely.
	 *
	 * @param array $rule A row of rules().
	 * @return string
	 */
	private static function id( array $rule ) {
		return substr( md5( $rule['who'] . "\n" . $rule['level'] . "\n" . $rule['key'] ), 0, 12 );
	}

	/**
	 * The inactive rules, risky ones first, then logged-out visitors before roles (A–Z), then by key.
	 * Covers logged-out visitors and the roles that exist on the site, except roles that can change
	 * these settings (always full access). Group rules on hold after a default flip aren't inactive:
	 * their endpoints still exist.
	 *
	 * @return array[] Each: who, level ('routes', 'prefixes' or 'namespaces'), key, allows (bool),
	 *                 group (namespace, guessed from the path when it's gone; '' for `/`), group_exists, risky.
	 *                 None until the endpoint list is current: a rule is only called inactive when a
	 *                 complete list shows its endpoints are gone.
	 */
	public static function rules() {
		if ( ! Route_Catalog::is_complete() ) {
			return array();
		}
		$settings = Settings::load();
		$routes   = Route_Catalog::routes();
		$groups   = array_flip( array_filter( $routes, 'strlen' ) );

		$who = array();
		if ( is_array( $settings['logged_out'] ?? null ) ) {
			$who[ Rules_Tab::VISITORS ] = $settings['logged_out'];
		}
		$names = array_map( 'translate_user_role', wp_roles()->get_names() );
		foreach ( array_diff_key( $names, array_flip( Admin::locked_roles() ) ) as $slug => $name ) {
			if ( is_array( $settings['roles'][ $slug ] ?? null ) ) {
				$who[ $slug ] = $settings['roles'][ $slug ];
			}
		}

		$out = array();
		foreach ( $who as $slug => $rules ) {
			foreach ( array( 'routes', 'prefixes', 'namespaces' ) as $level ) {
				foreach ( is_array( $rules[ $level ] ?? null ) ? $rules[ $level ] : array() as $key => $allows ) {
					$key = (string) $key;
					if ( ! is_bool( $allows ) || self::active( $level, $key, $routes, $groups ) ) {
						continue;
					}
					$group = 'namespaces' === $level ? $key : self::group_of( $key, $groups );
					$out[] = array(
						'who'          => (string) $slug,
						'level'        => $level,
						'key'          => $key,
						'allows'       => $allows,
						'group'        => $group,
						'group_exists' => isset( $groups[ $group ] ),
						// Only a block on an allow-default role can leave a hole (point 5).
						'risky'        => ! $allows && true === ( $rules['default'] ?? null ),
					);
				}
			}
		}

		usort(
			$out,
			function ( $a, $b ) use ( $names ) {
				$who = function ( $slug ) use ( $names ) {
					return array( Rules_Tab::VISITORS !== $slug, $names[ $slug ] ?? $slug );
				};
				return array( ! $a['risky'], $who( $a['who'] ), $a['key'] ) <=> array( ! $b['risky'], $who( $b['who'] ), $b['key'] );
			}
		);
		return $out;
	}

	/**
	 * Whether a stored rule matches an endpoint the site has now. The API index takes no rules (6.4),
	 * so a stored rule for it is inactive.
	 *
	 * @param string $level  Rule level.
	 * @param string $key    Rule key.
	 * @param array  $routes Route => namespace.
	 * @param array  $groups Namespace => anything.
	 * @return bool
	 */
	private static function active( $level, $key, array $routes, array $groups ) {
		if ( 'namespaces' === $level ) {
			return isset( $groups[ $key ] );
		}
		if ( 'routes' === $level ) {
			return '/' !== $key && isset( $routes[ $key ] );
		}
		foreach ( array_keys( $routes ) as $route ) {
			if ( $route === $key || 0 === strpos( $route, $key . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The group a path belongs to: the site's longest namespace it sits inside, or, when that group is
	 * gone too, its first two segments (`/contact-form-7/v1/…` → `contact-form-7/v1`).
	 *
	 * @param string $path   Route or prefix.
	 * @param array  $groups Namespace => anything.
	 * @return string '' for `/`.
	 */
	private static function group_of( $path, array $groups ) {
		$best = '';
		foreach ( array_keys( $groups ) as $group ) {
			$group = (string) $group;
			if ( 0 === strpos( $path, '/' . $group . '/' ) && strlen( $group ) > strlen( $best ) ) {
				$best = $group;
			}
		}
		if ( '' !== $best ) {
			return $best;
		}
		return implode( '/', array_slice( explode( '/', trim( $path, '/' ) ), 0, 2 ) );
	}

	/**
	 * How many inactive rules there are, and how many of them are risky.
	 *
	 * @return int[] array( total, risky ).
	 */
	public static function counts() {
		$rules = self::rules();
		return array( count( $rules ), count( array_filter( array_column( $rules, 'risky' ) ) ) );
	}

	/**
	 * Handles Remove selected and Remove all: one save, so one History version.
	 */
	public static function handle() {
		check_admin_referer( self::ACT );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
		$all = isset( $_POST['do'] ) && 'remove_all' === $_POST['do'];
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against our own ids.
		$picked = isset( $_POST['rules'] ) && is_array( $_POST['rules'] ) ? array_map( 'strval', wp_unslash( $_POST['rules'] ) ) : array();
		$paged  = isset( $_POST['paged'] ) ? absint( $_POST['paged'] ) : 1;

		$settings = Settings::load();
		$removed  = 0;
		foreach ( self::rules() as $rule ) {
			if ( ! $all && ! in_array( self::id( $rule ), $picked, true ) ) {
				continue;
			}
			if ( Rules_Tab::VISITORS === $rule['who'] ) {
				unset( $settings['logged_out'][ $rule['level'] ][ $rule['key'] ] );
				if ( empty( $settings['logged_out'][ $rule['level'] ] ) ) {
					unset( $settings['logged_out'][ $rule['level'] ] );
				}
			} else {
				unset( $settings['roles'][ $rule['who'] ][ $rule['level'] ][ $rule['key'] ] );
				if ( empty( $settings['roles'][ $rule['who'] ][ $rule['level'] ] ) ) {
					unset( $settings['roles'][ $rule['who'] ][ $rule['level'] ] );
				}
			}
			++$removed;
		}

		if ( ! $removed ) {
			Admin::redirect( 'inactive-none', 'inactive', array( 'paged' => $paged ) );
		}
		Settings::save( $settings, 'inactive' );
		if ( ! self::counts()[0] ) {
			Admin::redirect( 'inactive-done' ); // The tab is gone now.
		}
		Admin::redirect( 'inactive-removed', 'inactive', array( 'paged' => $paged ) );
	}

	/**
	 * The tab's messages after a removal.
	 *
	 * @return array
	 */
	private static function notices() {
		$history = ' <a href="' . esc_url( Admin::url( 'settings' ) . '#dra-history' ) . '">' . esc_html__( 'Settings › History', 'disable-json-api' ) . '</a>';
		return array(
			'inactive-removed' => array( esc_html__( 'Removed, as one change you can undo from', 'disable-json-api' ) . $history . '.', 'success' ),
			'inactive-none'    => array( esc_html__( 'Nothing was removed: select at least one rule first.', 'disable-json-api' ), 'error' ),
		);
	}

	/**
	 * Prints the tab.
	 */
	public static function render() {
		Admin::notice( self::notices() );
		$rules = self::rules();
		$total = count( $rules );
		$risky = count( array_filter( array_column( $rules, 'risky' ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the page shown.
		$paged = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		$paged = min( max( 1, (int) ceil( $total / self::PER_PAGE ) ), max( 1, $paged ) );
		$names = array_map( 'translate_user_role', wp_roles()->get_names() );
		?>
		<section class="dra-box dra-intro" aria-labelledby="dra-inactive-h">
			<div>
				<h2 id="dra-inactive-h">
					<?php
					/* translators: %s: number of rules */
					echo esc_html( sprintf( _n( '%s rule is for endpoints that don\'t exist on this site right now', '%s rules are for endpoints that don\'t exist on this site right now', $total, 'disable-json-api' ), number_format_i18n( $total ) ) );
					?>
				</h2>
				<ul class="dra-desc dra-bullets">
					<li><?php esc_html_e( 'Usually a plugin was deactivated or removed, or an update renamed one of its endpoints.', 'disable-json-api' ); ?></li>
					<li><?php esc_html_e( 'These rules do nothing right now. If the endpoints come back, the rules apply again.', 'disable-json-api' ); ?></li>
					<?php if ( ! $risky ) : ?>
						<li><?php esc_html_e( 'None of these rules can open anything up, so keeping them is harmless.', 'disable-json-api' ); ?></li>
					<?php endif; ?>
				</ul>
				<?php if ( $risky ) : ?>
					<p class="dra-warn" role="note">
						<span class="dashicons dashicons-warning" aria-hidden="true"></span>
						<span>
							<b>
								<?php
								/* translators: %s: number of rules */
								echo esc_html( sprintf( _n( '%s of these blocked access for a role that otherwise allows it.', '%s of these blocked access for a role that otherwise allows it.', $risky, 'disable-json-api' ), number_format_i18n( $risky ) ) );
								?>
							</b>
							<?php esc_html_e( 'If an update renamed the endpoint, the new one isn\'t blocked. Check the rules marked below.', 'disable-json-api' ); ?>
						</span>
					</p>
				<?php endif; ?>
			</div>
		</section>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACT ); ?>">
			<input type="hidden" name="paged" value="<?php echo esc_attr( $paged ); ?>">
			<?php wp_nonce_field( self::ACT ); ?>
			<div class="dra-scroll">
				<table class="wp-list-table widefat striped dra-inactive">
					<thead>
						<tr>
							<td class="manage-column column-cb check-column"><input type="checkbox" id="dra-inactive-all" aria-label="<?php esc_attr_e( 'Select all inactive rules on this page', 'disable-json-api' ); ?>"></td>
							<th scope="col"><?php esc_html_e( 'Rule for', 'disable-json-api' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Does', 'disable-json-api' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Who', 'disable-json-api' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Group', 'disable-json-api' ); ?></th>
							<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Status', 'disable-json-api' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( array_slice( $rules, ( $paged - 1 ) * self::PER_PAGE, self::PER_PAGE ) as $rule ) : ?>
							<?php
							$id   = self::id( $rule );
							$path = 'namespaces' === $rule['level'] ? '' : Route_Names::route_name( $rule['key'] );
							?>
							<tr<?php echo $rule['risky'] ? ' class="dra-risky"' : ''; ?>>
								<th scope="row" class="check-column">
									<input type="checkbox" name="rules[]" value="<?php echo esc_attr( $id ); ?>" id="dra-in-<?php echo esc_attr( $id ); ?>">
									<label class="screen-reader-text" for="dra-in-<?php echo esc_attr( $id ); ?>">
										<?php
										/* translators: %s: endpoint or group */
										echo esc_html( sprintf( __( 'Select the rule for %s', 'disable-json-api' ), '' === $path ? $rule['key'] : $path ) );
										?>
									</label>
								</th>
								<td>
									<?php if ( 'namespaces' === $rule['level'] ) : ?>
										<?php /* translators: %s: group name */ ?>
										<?php echo esc_html( sprintf( __( 'All of %s', 'disable-json-api' ), Route_Names::group_name( $rule['key'] ) ) ); ?>
									<?php else : ?>
										<span class="dra-path"><?php echo Route_Names::route_name( $rule['key'], true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in route_name(). ?></span>
										<?php if ( 'prefixes' === $rule['level'] ) : ?>
											<span class="dra-desc"><?php esc_html_e( '(a family)', 'disable-json-api' ); ?></span>
										<?php endif; ?>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $rule['allows'] ) : ?>
										<span class="dra-does is-allow"><?php esc_html_e( 'Allow', 'disable-json-api' ); ?></span>
									<?php else : ?>
										<span class="dra-does is-block"><?php esc_html_e( 'Block', 'disable-json-api' ); ?></span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( Rules_Tab::VISITORS === $rule['who'] ? __( 'Logged-out visitors', 'disable-json-api' ) : ( $names[ $rule['who'] ] ?? $rule['who'] ) ); ?></td>
								<td>
									<?php if ( '' === $rule['group'] ) : ?>
										<span class="dra-desc"><?php esc_html_e( 'No group: the API index has no setting', 'disable-json-api' ); ?></span>
									<?php else : ?>
										<code><?php echo esc_html( $rule['group'] ); ?></code>
										<span class="dra-desc">· <?php echo $rule['group_exists'] ? esc_html__( 'group still here', 'disable-json-api' ) : esc_html__( 'group gone', 'disable-json-api' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $rule['risky'] ) : ?>
										<span class="dra-check"><span class="dashicons dashicons-warning" aria-hidden="true"></span><?php esc_html_e( 'Check this', 'disable-json-api' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php
			Admin::render_pager(
				$total,
				self::PER_PAGE,
				$paged,
				__( 'Inactive rules pages', 'disable-json-api' ),
				function ( $page ) {
					return add_query_arg( 'paged', $page, Admin::url( 'inactive' ) );
				}
			);
			?>
			<div class="dra-bulk">
				<button type="submit" class="button" name="do" value="remove_selected"><?php esc_html_e( 'Remove selected', 'disable-json-api' ); ?></button>
				<?php
				// Asks first: one stray click would remove every rule; Remove selected needs ticks before it does anything.
				/* translators: %s: number of rules */
				$confirm = sprintf( _n( 'Remove %s inactive rule? You can undo this from Settings › History.', 'Remove all %s inactive rules? You can undo this from Settings › History.', $total, 'disable-json-api' ), number_format_i18n( $total ) );
				?>
				<button type="submit" class="button" name="do" value="remove_all" data-dra-confirm="<?php echo esc_attr( $confirm ); ?>">
					<?php
					/* translators: %s: number of rules */
					echo esc_html( sprintf( _n( 'Remove %s', 'Remove all %s', $total, 'disable-json-api' ), number_format_i18n( $total ) ) );
					?>
				</button>
				<span class="dra-desc"><?php esc_html_e( 'Saved right away as one change you can undo from Settings › History. This tab goes away once there are no inactive rules.', 'disable-json-api' ); ?></span>
			</div>
		</form>
		<?php
	}
}
