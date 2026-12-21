<?php
/**
 * Rules tab: what each role (and logged-out visitors) can reach.
 *
 * @package Disable_REST_API
 */

namespace BinaryTemplar\DisableRestApi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One role at a time, picked from a dropdown, with its default always on top. The page is one form,
 * saved from the bar at the bottom. Below the default, one group (namespace) of rules per page load,
 * so the form stays small on big sites.
 */
final class Rules_Tab {

	/**
	 * Choices in a rule's radio group; anything else posted is ignored.
	 */
	const CHOICES = array( 'default', 'allow', 'block' );

	/**
	 * The endpoint a link asked to show (e.g. from the Denied tab): its family opens and its row is
	 * highlighted with the TARGET id, so the link's #anchor scrolls to it.
	 *
	 * @var string
	 */
	private static $target = '';

	/**
	 * Id of the highlighted endpoint row, for links to end with `#` . TARGET.
	 */
	const TARGET = 'dra-target';

	/**
	 * Form action (and nonce action) for "Save changes".
	 */
	const SAVE = 'disable_rest_api_save_rules';

	/**
	 * The `role` value for logged-out visitors. sanitize_key() strips `~`, so no role slug can match it,
	 * and URLs keep `~` as it is, so the address stays readable.
	 */
	const VISITORS = '~logged-out';

	/**
	 * Adds the tab's form handlers.
	 */
	public static function register() {
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'handle_save' ) );
	}

	/**
	 * Messages a form handler can ask for after redirecting back (Admin::notice()).
	 *
	 * @return array Key => array( text, type ).
	 */
	public static function notices() {
		return array(
			'rules-saved'   => array( __( 'Changes saved.', 'disable-json-api' ), 'success' ),
			'nothing-saved' => array( __( 'Nothing to save: no rules were changed.', 'disable-json-api' ), 'info' ),
		);
	}

	/**
	 * The three defaults, key => label.
	 *
	 * @return array
	 */
	public static function modes() {
		return array(
			'deny'  => __( 'Block all except what I allow', 'disable-json-api' ),
			'allow' => __( 'Allow all except what I block', 'disable-json-api' ),
			'all'   => __( 'Allow everything', 'disable-json-api' ),
		);
	}

	/**
	 * Which default a stored entry is. Anything that isn't a clear allow is "deny", as Rule_Evaluator treats it.
	 *
	 * @param mixed $rules One role's rules.
	 * @return string A key of modes().
	 */
	public static function mode( $rules ) {
		if ( Rule_Evaluator::allows_everything( $rules ) ) {
			return 'all';
		}
		return is_array( $rules ) && true === ( $rules['default'] ?? null ) ? 'allow' : 'deny';
	}

	/**
	 * Reads who a request is about: VISITORS, a real role's slug, or '' when none (or an unknown one) is given.
	 *
	 * @param array $input $_GET or $_POST.
	 * @return string
	 */
	private static function who( array $input ) {
		$raw = isset( $input['role'] ) && is_string( $input['role'] ) ? wp_unslash( $input['role'] ) : '';
		if ( self::VISITORS === $raw ) {
			return self::VISITORS;
		}
		$role = sanitize_key( $raw );
		return wp_roles()->is_role( $role ) ? $role : '';
	}

	/**
	 * Handles "Save changes": stores the chosen default and keeps every rule (on hold where the new
	 * default makes them redundant), then goes back to the same role.
	 */
	public static function handle_save() {
		check_admin_referer( self::SAVE );
		if ( ! current_user_can( Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change these settings.', 'disable-json-api' ), 403 );
		}
		$role = self::who( $_POST );
		$mode = isset( $_POST['default'] ) ? sanitize_key( wp_unslash( $_POST['default'] ) ) : '';
		if ( '' === $role || in_array( $role, Admin::locked_roles(), true ) || ! array_key_exists( $mode, self::modes() ) ) {
			wp_die( esc_html__( 'Choose one of the options.', 'disable-json-api' ), 400 );
		}
		$visitors = self::VISITORS === $role;

		$settings = Settings::load();
		// Adding one role to a malformed list would leave every other role unmanaged, with full access.
		if ( ! $visitors && ! is_array( $settings['roles'] ?? null ) ) {
			wp_die( esc_html__( 'The stored settings are damaged, so this change was not saved.', 'disable-json-api' ), 500 );
		}

		$rules = $visitors ? ( $settings['logged_out'] ?? null ) : ( $settings['roles'][ $role ] ?? null );
		$rules = is_array( $rules ) ? $rules : array();
		$args  = array( 'role' => $role );

		// The form's last field. PHP drops fields past max_input_vars, so without it the post was cut short
		// (only likely without JavaScript, which posts every rule rather than just the changes).
		if ( ! isset( $_POST['dra_complete'] ) ) {
			wp_die( esc_html__( 'Not all of your changes reached the server, so nothing was saved. Your host limits how many form fields a page can send (max_input_vars). Try again with JavaScript turned on, which sends only what changed.', 'disable-json-api' ), 400 );
		}
		// Only rules the page could show are read, so nothing else is ever written; rules for endpoints
		// that are gone (inactive ones) stay as stored.
		$groups = self::groups();
		foreach ( $groups as $slug => $routes ) {
			$rules = self::apply_group( $rules, (string) $slug, $routes );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only used to look up a known group.
		$group = isset( $_POST['group'] ) && is_string( $_POST['group'] ) ? wp_unslash( $_POST['group'] ) : '';
		if ( isset( $groups[ $group ] ) ) {
			$args['group'] = rawurlencode( $group );
		}

		$rules['default'] = 'deny' !== $mode;
		unset( $rules['all'] );
		if ( 'all' === $mode ) {
			$rules['all'] = true;
		}

		if ( $visitors ) {
			$settings['logged_out'] = $rules;
		} else {
			$settings['roles'][ $role ] = $rules;
		}
		Admin::redirect( Settings::save( $settings, 'rules' ) ? 'rules-saved' : 'nothing-saved', 'rules', $args );
	}

	/**
	 * Applies one group's posted rules: its current routes, its families' prefixes and its namespace.
	 * A rule that wasn't posted (JavaScript sends only changes) stays as stored.
	 *
	 * @param array  $rules  One role's stored rules, before this save.
	 * @param string $group  Namespace.
	 * @param array  $routes The group's current routes.
	 * @return array
	 */
	private static function apply_group( array $rules, $group, array $routes ) {
		$keys = array(
			'routes'   => $routes,
			'prefixes' => array_filter( array_keys( self::by_prefix( $group, $routes ) ), 'strlen' ),
		);
		foreach ( $keys as $level => $candidates ) {
			$stored = is_array( $rules[ $level ] ?? null ) ? $rules[ $level ] : array();
			foreach ( $candidates as $key ) {
				$choice = self::posted( $level, self::field( $key ) );
				if ( 'default' === $choice ) {
					unset( $stored[ $key ] );
				} elseif ( null !== $choice ) {
					$stored[ $key ] = 'allow' === $choice;
				}
			}
			$rules[ $level ] = $stored;
			if ( ! $stored ) {
				unset( $rules[ $level ] );
			}
		}

		$choice = self::posted( 'namespaces', self::field( $group ) );
		$stored = is_array( $rules['namespaces'] ?? null ) ? $rules['namespaces'] : array();
		// A rule on hold (same as the saved default) shows as "Default"; leaving it there keeps it.
		if ( 'default' === $choice && ( $stored[ $group ] ?? null ) !== ( $rules['default'] ?? null ) ) {
			unset( $stored[ $group ] );
		} elseif ( 'allow' === $choice || 'block' === $choice ) {
			$stored[ $group ] = 'allow' === $choice;
		}
		$rules['namespaces'] = $stored;
		if ( ! $stored ) {
			unset( $rules['namespaces'] );
		}
		return $rules;
	}

	/**
	 * One posted choice, or null if missing or not one of CHOICES.
	 *
	 * @param string $level Form field: 'routes', 'prefixes' or 'namespaces'.
	 * @param string $key   field() of the rule's key.
	 * @return string|null
	 */
	private static function posted( $level, $key ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- handle_save() checks the nonce; values are matched against CHOICES.
		$value = $_POST[ 'dra_' . $level ][ $key ] ?? null;
		// phpcs:enable
		return is_string( $value ) && in_array( $value, self::CHOICES, true ) ? $value : null;
	}

	/**
	 * A rule's form key: a route pattern can't go in a field name, since PHP reads `[`/`]` there.
	 *
	 * @param string $key Route or prefix.
	 * @return string
	 */
	private static function field( $key ) {
		return substr( md5( $key ), 0, 12 );
	}

	/**
	 * The site's routes by group (namespace from core's record), biggest first. Routes with no
	 * namespace (`/`, `/batch/v1`) aren't listed: they have no rules to set.
	 *
	 * @return array Namespace => route patterns.
	 */
	private static function groups() {
		$groups = array();
		foreach ( Route_Catalog::routes() as $route => $route_namespace ) {
			if ( '' !== $route_namespace ) {
				$groups[ $route_namespace ][] = (string) $route;
			}
		}
		uksort(
			$groups,
			function ( $a, $b ) use ( $groups ) {
				return array( count( $groups[ $b ] ), (string) $a ) <=> array( count( $groups[ $a ] ), (string) $b );
			}
		);
		return $groups;
	}

	/**
	 * A group's routes by family: prefix => routes, in core's order. A family is the group's namespace
	 * plus one literal segment (prefix rules); routes without one (the namespace index, a pattern right
	 * after the namespace) are under ''.
	 *
	 * @param string $group  Namespace.
	 * @param array  $routes The group's routes.
	 * @return array
	 */
	private static function by_prefix( $group, array $routes ) {
		$families = array();
		foreach ( $routes as $route ) {
			$segment = '';
			if ( 0 === strpos( $route, '/' . $group . '/' ) ) {
				$segment = explode( '/', substr( $route, strlen( $group ) + 2 ) )[0];
			}
			$prefix                = preg_match( '/^[\w.-]+$/', $segment ) ? '/' . $group . '/' . $segment : '';
			$families[ $prefix ][] = $route;
		}
		return $families;
	}

	/**
	 * Prints the tab. Until someone is chosen, only the chooser shows.
	 */
	public static function render() {
		Admin::notice( self::notices() );

		$settings = Settings::load();
		$roles    = is_array( $settings['roles'] ?? null ) ? $settings['roles'] : array();
		$names    = array_map( 'translate_user_role', wp_roles()->get_names() );
		$locked   = Admin::locked_roles();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which role to show.
		$role     = self::who( $_GET );
		$visitors = self::VISITORS === $role;

		$options = array( self::VISITORS => __( 'Logged-out visitors', 'disable-json-api' ) );
		foreach ( $names as $slug => $name ) {
			if ( in_array( $slug, $locked, true ) ) {
				/* translators: %s: role name */
				$options[ $slug ] = sprintf( __( '%s (always full access)', 'disable-json-api' ), $name );
			} elseif ( ! isset( $roles[ $slug ] ) ) {
				/* translators: %s: role name */
				$options[ $slug ] = sprintf( __( '%s (full access, not managed)', 'disable-json-api' ), $name );
			} else {
				$options[ $slug ] = $name;
			}
		}
		?>
		<?php // The dropdown and Switch belong to this GET form wherever they sit on the page. ?>
		<form id="dra-switch" method="get" action="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">
			<input type="hidden" name="page" value="<?php echo esc_attr( Admin::SLUG ); ?>">
			<input type="hidden" name="tab" value="rules">
		</form>
		<div class="dra-box dra-top">
			<?php self::render_chooser( $options, $role ); ?>
			<?php $at = Route_Catalog::captured_at(); ?>
			<p class="dra-desc dra-routes-as-of">
				<?php
				echo esc_html(
					null === $at
						? __( 'This site\'s full endpoint list hasn\'t been read yet.', 'disable-json-api' )
						/* translators: %s: how long ago, e.g. "3 hours" */
						: sprintf( __( 'Endpoint list read from the REST API %s ago.', 'disable-json-api' ), human_time_diff( $at ) )
				);
				?>
				<button type="button" class="button-link" data-dra-routes-refresh><?php esc_html_e( 'Refresh the list', 'disable-json-api' ); ?></button>
				<?php // js/routes.js fills it in when a refresh fails; empty otherwise. ?>
				<span class="dra-routes-refresh-failed" role="status" data-dra-routes-failed="<?php esc_attr_e( 'The list couldn\'t be refreshed. Reload this page and try again. If it keeps failing, another plugin or a firewall may be blocking the REST API.', 'disable-json-api' ); ?>"></span>
			</p>
		</div>
		<?php
		if ( '' === $role ) {
			return;
		}

		$who = $visitors ? __( 'Logged-out visitors', 'disable-json-api' ) : $names[ $role ];
		if ( in_array( $role, $locked, true ) ) {
			?>
			<section class="dra-box dra-role" aria-labelledby="dra-role-h">
				<?php self::render_heading( $who ); ?>
				<div class="dra-top">
					<span class="dra-lbl"><?php esc_html_e( 'Default behavior:', 'disable-json-api' ); ?></span>
					<div>
						<p class="dra-line-30"><?php esc_html_e( 'Always full access', 'disable-json-api' ); ?></p>
						<p class="dra-desc">
							<?php echo Admin::locked_reason(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Admin. ?>
							<?php esc_html_e( 'It has no rules to manage.', 'disable-json-api' ); ?>
						</p>
					</div>
				</div>
			</section>
			<?php
			return;
		}

		// Logged-out visitors are always managed (a missing entry denies them); an unconfigured role has no default picked.
		$rules = $visitors ? ( $settings['logged_out'] ?? null ) : ( $roles[ $role ] ?? null );
		$mode  = ! $visitors && ! isset( $roles[ $role ] ) ? '' : self::mode( $rules );
		$kept  = 0;
		foreach ( array( 'namespaces', 'prefixes', 'routes' ) as $level ) {
			$kept += is_array( $rules[ $level ] ?? null ) ? count( $rules[ $level ] ) : 0;
		}
		// Escaped HTML, so the visitors warning can be bold.
		$explain = array(
			'deny'  => esc_html__( 'Only what you allow gets through. New endpoints that plugins add later stay blocked until you allow them.', 'disable-json-api' ),
			'allow' => $visitors
				? esc_html__( 'Endpoints without their own rule are allowed, including ones plugins add later. Block what you don\'t want visitors to reach.', 'disable-json-api' )
				: esc_html__( 'Endpoints without their own rule are allowed, including ones plugins add later. Block what you don\'t want this role to reach.', 'disable-json-api' ),
			'all'   => $visitors
				? esc_html__( 'Nothing is blocked for logged-out visitors.', 'disable-json-api' ) . ' <strong>' . esc_html__( 'Not recommended for public sites.', 'disable-json-api' ) . '</strong>'
				/* translators: %s: role name */
				: esc_html( sprintf( __( 'Nothing is blocked for %s.', 'disable-json-api' ), $who ) ),
		);
		?>
		<form class="dra-rules" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-dra-guard>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>">
			<input type="hidden" name="role" value="<?php echo esc_attr( $role ); ?>">
			<?php wp_nonce_field( self::SAVE ); ?>

			<section class="dra-box dra-role" aria-labelledby="dra-role-h">
				<?php self::render_heading( $who ); ?>
				<?php if ( '' === $mode ) : ?>
					<div class="dra-unmanaged">
						<p>
							<strong>
								<?php
								/* translators: %s: role name */
								echo esc_html( sprintf( __( '%s isn\'t managed yet.', 'disable-json-api' ), $who ) );
								?>
							</strong>
							<?php esc_html_e( 'It has full access to every endpoint, including ones plugins add later.', 'disable-json-api' ); ?>
							<?php if ( get_option( 'users_can_register' ) && get_option( 'default_role' ) === $role ) : ?>
								<?php esc_html_e( 'New sign-ups get this role, so that\'s anyone who registers.', 'disable-json-api' ); ?>
							<?php endif; ?>
						</p>
						<p><?php esc_html_e( 'Pick a default behavior below to start managing it.', 'disable-json-api' ); ?></p>
					</div>
				<?php endif; ?>
				<div class="dra-top">
					<span class="dra-lbl" aria-hidden="true"><?php esc_html_e( 'Default behavior:', 'disable-json-api' ); ?></span>
					<?php // data-dra-change names this setting in the save bar's list of pending changes (admin.js). ?>
					<fieldset class="dra-defrow" data-dra-change="<?php esc_attr_e( 'Default behavior', 'disable-json-api' ); ?>" data-dra-none="<?php esc_attr_e( 'Full access, not managed', 'disable-json-api' ); ?>">
						<legend class="screen-reader-text"><?php esc_html_e( 'Default behavior', 'disable-json-api' ); ?></legend>
						<?php foreach ( self::modes() as $key => $label ) : ?>
							<input type="radio" id="dra-d-<?php echo esc_attr( $key ); ?>" name="default" value="<?php echo esc_attr( $key ); ?>" required <?php checked( $key, $mode ); ?>><label for="dra-d-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?>
							<?php
							// Inside the label, so it plainly belongs to this choice and is read with it; the save bar reads only the label's own text (admin.js). Changes no access on its own: still full access until something is blocked.
							if ( '' === $mode && 'allow' === $key ) :
								?>
								<span class="dra-tag"><?php esc_html_e( 'Recommended', 'disable-json-api' ); ?></span>
							<?php endif; ?></label>
						<?php endforeach; ?>
						<?php foreach ( $explain as $key => $text ) : ?>
							<p class="dra-dd dra-dd-<?php echo esc_attr( $key ); ?>"><?php echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></p>
						<?php endforeach; ?>
					</fieldset>
				</div>
			</section>

			<div class="dra-box dra-allowall" role="region" aria-label="<?php esc_attr_e( 'Allow everything', 'disable-json-api' ); ?>">
				<h2>
					<?php
					/* translators: %s: role name, or "Logged-out visitors" */
					echo esc_html( sprintf( __( '%s can reach every endpoint', 'disable-json-api' ), $who ) );
					?>
				</h2>
				<p><?php esc_html_e( 'The plugin isn\'t blocking anything for them, including the endpoints that list your user accounts.', 'disable-json-api' ); ?></p>
				<?php if ( $kept ) : ?>
					<p class="dra-desc">
						<?php
						/* translators: 1: number of rules, 2: role name, or "Logged-out visitors" */
						echo esc_html( sprintf( _n( 'Your %1$s rule for %2$s is kept, and applies again if you choose another default.', 'Your %1$s rules for %2$s are kept, and apply again if you choose another default.', $kept, 'disable-json-api' ), number_format_i18n( $kept ), $who ) );
						?>
					</p>
				<?php endif; ?>
			</div>

			<p class="dra-box dra-flip"><?php esc_html_e( 'Save the new default first, then you can set rules for groups and endpoints.', 'disable-json-api' ); ?></p>
			<?php
			if ( '' !== $mode ) {
				self::render_panes( $rules, $role );
			}
			?>

			<?php // Without JavaScript the bar always shows; admin.js hides it until something changes and lists the changes. ?>
			<div class="dra-savebar" role="region" aria-label="<?php esc_attr_e( 'Unsaved changes', 'disable-json-api' ); ?>" data-dra-who="<?php echo esc_attr( $who ); ?>">
				<ul class="dra-pending" id="dra-pending" hidden></ul>
				<div class="dra-bar">
					<button type="button" class="dra-toggle" aria-expanded="false" aria-controls="dra-pending" hidden></button>
					<span class="dra-spacer"></span>
					<button type="reset" class="button"><?php esc_html_e( 'Discard all', 'disable-json-api' ); ?></button>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'disable-json-api' ); ?></button>
				</div>
			</div>
			<?php // Must stay the last field: handle_save() refuses a post without it (cut short by max_input_vars). ?>
			<input type="hidden" name="dra_complete" value="1">
		</form>
		<?php
	}

	/**
	 * Prints the group list and the picked group's rules. Statuses show the saved rules; admin.js
	 * updates them as choices change.
	 *
	 * @param array  $rules One role's stored rules (a default is saved).
	 * @param string $role  Who is shown.
	 */
	private static function render_panes( array $rules, $role ) {
		$groups = self::groups();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only picks a known group to show.
		$group = isset( $_GET['group'] ) && is_string( $_GET['group'] ) ? wp_unslash( $_GET['group'] ) : '';
		if ( ! isset( $groups[ $group ] ) ) {
			$group = (string) key( $groups );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against the shown group's routes.
		$target = isset( $_GET['endpoint'] ) && is_string( $_GET['endpoint'] ) ? wp_unslash( $_GET['endpoint'] ) : '';
		// No groups at all when another plugin strips every endpoint (rest_endpoints); nothing to match then.
		self::$target = in_array( $target, $groups[ $group ] ?? array(), true ) ? $target : '';
		?>
		<div class="dra-panes" data-dra-default="<?php echo true === ( $rules['default'] ?? null ) ? 'allow' : 'block'; ?>">
			<nav class="dra-box dra-groups" aria-label="<?php esc_attr_e( 'Endpoint groups', 'disable-json-api' ); ?>">
				<ul>
					<?php foreach ( $groups as $slug => $members ) : ?>
						<?php
						$slug  = (string) $slug;
						$state = self::group_state( $rules, $slug );
						// Exceptions are only rules that change something: one agreeing with what it'd get anyway isn't.
						$count = 0;
						foreach ( $members as $route ) {
							$value = $rules['routes'][ $route ] ?? null;
							if ( is_bool( $value ) ) {
								$without = $rules;
								unset( $without['routes'][ $route ] );
								$count += Rule_Evaluator::is_allowed( $without, $route, $slug ) !== $value ? 1 : 0;
							}
						}
						foreach ( is_array( $rules['prefixes'] ?? null ) ? $rules['prefixes'] : array() as $prefix => $value ) {
							$count += 0 === strpos( (string) $prefix, '/' . $slug . '/' ) && is_bool( $value ) && $value !== $state[0] ? 1 : 0;
						}
						$meta = array(
							$slug,
							/* translators: %s: number of endpoints */
							sprintf( _n( '%s endpoint', '%s endpoints', count( $members ), 'disable-json-api' ), number_format_i18n( count( $members ) ) ),
						);
						if ( $count ) {
							/* translators: %s: number of rules for single endpoints or families inside the group */
							$meta[] = sprintf( _n( '%s exception', '%s exceptions', $count, 'disable-json-api' ), number_format_i18n( $count ) );
						}
						$url = add_query_arg(
							array(
								'role'  => rawurlencode( $role ),
								'group' => rawurlencode( $slug ),
							),
							Admin::url( 'rules' )
						);
						?>
						<li><a href="<?php echo esc_url( $url ); ?>" data-dra-show="dra-group-<?php echo esc_attr( self::field( $slug ) ); ?>" data-dra-slug="<?php echo esc_attr( $slug ); ?>"<?php echo $group === $slug ? ' aria-current="page"' : ''; ?>>
							<span class="dra-gname"><?php echo esc_html( Route_Names::group_name( $slug ) ); ?> <?php echo self::summary( $rules, $members, $slug ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in summary(). ?></span>
							<span class="dra-gmeta"><?php echo esc_html( implode( ' · ', $meta ) ); ?></span>
						</a></li>
					<?php endforeach; ?>
				</ul>
			</nav>

			<?php // Which group to show again after saving; admin.js keeps it current. ?>
			<input type="hidden" name="group" value="<?php echo esc_attr( $group ); ?>">
			<?php
			// Every group is on the page, so switching loses nothing; the others are hidden until picked. Their
			// rules are disabled too, so a save without JavaScript sends one group, not every route on the site
			// (max_input_vars); admin.js enables them all and sends only what changed.
			foreach ( $groups as $slug => $routes ) {
				self::render_group( $rules, (string) $slug, $routes, $group !== (string) $slug );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Prints one group's rules: the group rule, then its families A–Z, then its single endpoints A–Z.
	 *
	 * @param array  $rules  One role's stored rules.
	 * @param string $group  Namespace.
	 * @param array  $routes The group's routes.
	 * @param bool   $hidden Whether another group is the one shown.
	 */
	private static function render_group( array $rules, $group, array $routes, $hidden ) {
		$allows = true === ( $rules['default'] ?? null );
		$name   = Route_Names::group_name( $group );
		$id     = 'dra-group-' . self::field( $group );
		?>
			<section class="dra-box dra-detail" id="<?php echo esc_attr( $id ); ?>" aria-labelledby="<?php echo esc_attr( $id ); ?>-h" data-dra-group="<?php echo esc_attr( $name ); ?>"<?php echo $hidden ? ' hidden' : ''; ?>>
				<div class="dra-dhead">
					<div>
						<h2 id="<?php echo esc_attr( $id ); ?>-h"><?php echo esc_html( $name ); ?></h2>
						<span class="dra-desc">
							<?php
							/* translators: %s: number of endpoints */
							$total = sprintf( _n( '%s endpoint', '%s endpoints', count( $routes ), 'disable-json-api' ), number_format_i18n( count( $routes ) ) );
							echo esc_html(
								sprintf(
									/* translators: 1: namespace, 2: number of endpoints, in words */
									__( '%1$s · %2$s, including any added later', 'disable-json-api' ),
									$group,
									$total
								)
							);
							?>
						</span>
					</div>
					<?php
					$state = self::group_state( $rules, $group );
					self::render_seg(
						'dra_namespaces[' . self::field( $group ) . ']',
						$id . '-rule',
						/* translators: %s: group name */
						sprintf( __( 'Rule for all of %s', 'disable-json-api' ), $name ),
						/* translators: %s: group name */
						sprintf( __( 'All of %s', 'disable-json-api' ), $name ),
						$allows
							? array(
								'default' => __( 'Default (allowed)', 'disable-json-api' ),
								'block'   => __( 'Block', 'disable-json-api' ),
							)
							: array(
								'default' => __( 'Default (blocked)', 'disable-json-api' ),
								'allow'   => __( 'Allow', 'disable-json-api' ),
							),
						'rule' === $state[1] ? ( $allows ? 'block' : 'allow' ) : 'default',
						array( 'level' => 'group' ),
						$hidden
					);
					echo self::status( $state[0], 'rule' === $state[1] ? __( 'rule', 'disable-json-api' ) : __( 'default', 'disable-json-api' ), $id . '-rule' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in status().
					?>
					<?php if ( 'hold' === $state[1] ) : ?>
						<p class="dra-desc dra-hold">
							<?php
							echo esc_html(
								$allows
									/* translators: %s: group name */
									? sprintf( __( 'Your rule allowing all of %s is on hold, since the default already allows it. It applies again if you change the default.', 'disable-json-api' ), $name )
									/* translators: %s: group name */
									: sprintf( __( 'Your rule blocking all of %s is on hold, since the default already blocks it. It applies again if you change the default.', 'disable-json-api' ), $name )
							);
							?>
						</p>
					<?php endif; ?>
				</div>
				<?php
				$families = array();
				$loose    = array();
				foreach ( self::by_prefix( $group, $routes ) as $prefix => $members ) {
					// Families of one endpoint show as a plain row, unless a family rule is already stored.
					if ( '' === $prefix || ( 1 === count( $members ) && ! isset( $rules['prefixes'][ $prefix ] ) ) ) {
						$loose = array_merge( $loose, $members );
					} else {
						$families[ (string) $prefix ] = $members;
					}
				}
				// Families A–Z by the name shown, then the single endpoints A–Z by path.
				uksort(
					$families,
					function ( $a, $b ) {
						return strnatcasecmp( Route_Names::prefix_name( $a ), Route_Names::prefix_name( $b ) );
					}
				);
				usort( $loose, 'strnatcasecmp' );
				foreach ( $families as $prefix => $members ) {
					self::render_prefix( $rules, $prefix, $members, $group, $hidden );
				}
				if ( $families && $loose ) {
					echo '<h3 class="dra-loosehead">' . esc_html__( 'Other endpoints', 'disable-json-api' ) . '</h3>';
				}
				foreach ( $loose as $route ) {
					self::render_route( $rules, $route, $group, '', $hidden );
				}
				?>
			</section>
		<?php
	}

	/**
	 * A group's own state: array( allowed, why ), why being 'rule', 'hold' (a rule the default
	 * already covers, kept for a default flip) or 'default'.
	 *
	 * @param array  $rules One role's rules.
	 * @param string $group Namespace.
	 * @return array
	 */
	private static function group_state( array $rules, $group ) {
		$allows = true === ( $rules['default'] ?? null );
		$value  = is_array( $rules['namespaces'] ?? null ) ? ( $rules['namespaces'][ $group ] ?? null ) : null;
		if ( ! is_bool( $value ) ) {
			return array( $allows, 'default' );
		}
		return $value === $allows ? array( $allows, 'hold' ) : array( $value, 'rule' );
	}

	/**
	 * Prints one family: its rule, then its endpoints. Open when anything inside has a rule.
	 *
	 * @param array  $rules   One role's rules.
	 * @param string $prefix  The family's prefix.
	 * @param array  $members Its routes.
	 * @param string $group   Namespace.
	 * @param bool   $hidden  Whether its group is hidden; its rules are disabled then.
	 */
	private static function render_prefix( array $rules, $prefix, array $members, $group, $hidden ) {
		$name   = Route_Names::prefix_name( $prefix );
		$id     = 'dra-p-' . self::field( $prefix );
		$value  = $rules['prefixes'][ $prefix ] ?? null;
		$open   = is_bool( $value ) || in_array( self::$target, $members, true );
		$status = is_bool( $value ) ? array( $value, __( 'rule', 'disable-json-api' ) ) : self::inherited( $rules, $group );
		foreach ( $members as $route ) {
			$open = $open || isset( $rules['routes'][ $route ] );
		}
		?>
		<details class="dra-fam"<?php echo $open ? ' open' : ''; ?>>
			<summary>
				<span class="dra-famname"><?php echo esc_html( $name ); ?></span>
				<span class="dra-desc">
					<?php
					/* translators: %s: number of endpoints */
					echo esc_html( sprintf( _n( '%s endpoint', '%s endpoints', count( $members ), 'disable-json-api' ), number_format_i18n( count( $members ) ) ) );
					?>
				</span>
				<?php echo self::summary( $rules, $members, $group ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in summary(). ?>
			</summary>
			<div class="dra-ep dra-famrule">
				<span>
					<?php
					/* translators: %s: family name, e.g. Users */
					echo esc_html( sprintf( __( 'All %s endpoints, including any added later', 'disable-json-api' ), $name ) );
					?>
				</span>
				<?php
				self::render_seg(
					'dra_prefixes[' . self::field( $prefix ) . ']',
					$id,
					/* translators: %s: family name, e.g. Users */
					sprintf( __( 'Rule for all %s endpoints', 'disable-json-api' ), $name ),
					/* translators: 1: family name, e.g. Users, 2: group name, e.g. WordPress core */
					sprintf( __( 'All %1$s endpoints in %2$s', 'disable-json-api' ), $name, Route_Names::group_name( $group ) ),
					self::three_way(),
					is_bool( $value ) ? ( $value ? 'allow' : 'block' ) : 'default',
					array(
						'level' => 'family',
						'name'  => $name,
					),
					$hidden
				);
				echo self::status( $status[0], $status[1], $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in status().
				?>
			</div>
			<?php
			foreach ( $members as $route ) {
				self::render_route( $rules, $route, $group, $id, $hidden );
			}
			?>
		</details>
		<?php
	}

	/**
	 * Prints one endpoint row.
	 *
	 * @param array  $rules  One role's rules.
	 * @param string $route  Route pattern.
	 * @param string $group  Namespace.
	 * @param string $family Id of its family's radio group, '' if none shown.
	 * @param bool   $hidden Whether its group is hidden; its rule is disabled then.
	 */
	private static function render_route( array $rules, $route, $group, $family, $hidden ) {
		$id    = 'dra-r-' . self::field( $route );
		$value = $rules['routes'][ $route ] ?? null;
		$by    = Rule_Evaluator::decided_by( $rules, $route, $group );
		if ( ! $by ) {
			$why = __( 'default', 'disable-json-api' );
		} elseif ( 'routes' === $by[0] ) {
			$why = __( 'rule', 'disable-json-api' );
		} elseif ( 'prefixes' === $by[0] ) {
			/* translators: %s: family name, e.g. Users */
			$why = sprintf( __( 'from %s', 'disable-json-api' ), Route_Names::prefix_name( $by[1] ) );
		} else {
			$why = self::inherited( $rules, $group )[1];
		}
		?>
		<div class="dra-ep<?php echo self::$target === $route ? ' is-target" id="' . esc_attr( self::TARGET ) : ''; ?>">
			<span class="dra-path"><?php echo Route_Names::route_name( $route, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Route_Names::route_name(). ?></span>
			<?php
			$data = array( 'level' => 'route' );
			if ( '' !== $family ) {
				$data['in'] = $family;
			}
			self::render_seg(
				'dra_routes[' . self::field( $route ) . ']',
				$id,
				/* translators: %s: endpoint, e.g. /wp/v2/users/[id] */
				sprintf( __( 'Rule for %s', 'disable-json-api' ), Route_Names::route_name( $route ) ),
				Route_Names::route_name( $route ),
				self::three_way(),
				is_bool( $value ) ? ( $value ? 'allow' : 'block' ) : 'default',
				$data,
				$hidden
			);
			echo self::status( Rule_Evaluator::is_allowed( $rules, $route, $group ), $why, $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in status().
			?>
		</div>
		<?php
	}

	/**
	 * What a family without its own rule gets: the group's rule, or the default.
	 *
	 * @param array  $rules One role's rules.
	 * @param string $group Namespace.
	 * @return array array( allowed, why ).
	 */
	private static function inherited( array $rules, $group ) {
		$state = self::group_state( $rules, $group );
		/* translators: %s: group name, e.g. WordPress core */
		return array( $state[0], 'rule' === $state[1] ? sprintf( __( 'from %s', 'disable-json-api' ), Route_Names::group_name( $group ) ) : __( 'default', 'disable-json-api' ) );
	}

	/**
	 * Choices for family and endpoint rules.
	 *
	 * @return array
	 */
	private static function three_way() {
		return array(
			'default' => __( 'Default', 'disable-json-api' ),
			'allow'   => __( 'Allow', 'disable-json-api' ),
			'block'   => __( 'Block', 'disable-json-api' ),
		);
	}

	/**
	 * Prints a rule's segmented radio group. data-dra-change names it in the save bar's list.
	 *
	 * @param string $name    Field name.
	 * @param string $id      Fieldset id; each radio's id adds its value.
	 * @param string $legend  Accessible name.
	 * @param string $change  Name in the save bar.
	 * @param array  $choices Value => label.
	 * @param string $checked Saved choice.
	 * @param array  $data    More data-dra-* attributes for admin.js.
	 * @param bool   $hidden  Whether its group is hidden: disabled, so a save without JavaScript doesn't send it.
	 */
	private static function render_seg( $name, $id, $legend, $change, array $choices, $checked, array $data, $hidden ) {
		?>
		<fieldset class="dra-seg" id="<?php echo esc_attr( $id ); ?>" data-dra-change="<?php echo esc_attr( $change ); ?>"<?php echo $hidden ? ' disabled' : ''; ?>
			<?php
			foreach ( $data as $key => $value ) {
				echo ' data-dra-' . esc_attr( $key ) . '="' . esc_attr( $value ) . '"';
			}
			?>
		>
			<legend class="screen-reader-text"><?php echo esc_html( $legend ); ?></legend>
			<?php foreach ( $choices as $value => $label ) : ?>
				<input type="radio" id="<?php echo esc_attr( $id . '-' . $value ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $value, $checked ); ?>><label for="<?php echo esc_attr( $id . '-' . $value ); ?>"><?php echo esc_html( $label ); ?></label>
			<?php endforeach; ?>
		</fieldset>
		<?php
	}

	/**
	 * A status: "Allowed · rule". The same markup admin.js writes when a choice changes.
	 *
	 * @param bool   $allowed Whether it's allowed.
	 * @param string $why     Why, e.g. "rule", "from Users", "default"; '' for none.
	 * @param string $id      Radio group it belongs to, so admin.js can update it; '' for none.
	 * @return string Escaped HTML.
	 */
	private static function status( $allowed, $why, $id = '' ) {
		return sprintf(
			'<span class="dra-eff %1$s"%2$s>%3$s%4$s</span>',
			$allowed ? 'is-allow' : 'is-block',
			'' === $id ? '' : ' data-dra-eff="' . esc_attr( $id ) . '"',
			esc_html( $allowed ? __( 'Allowed', 'disable-json-api' ) : __( 'Blocked', 'disable-json-api' ) ),
			'' === $why ? '' : ' <span>· ' . esc_html( $why ) . '</span>'
		);
	}

	/**
	 * What several endpoints get, for a group or family: Allowed, Blocked, or Partly allowed when
	 * they differ. The same markup admin.js writes (summarize()).
	 *
	 * @param array  $rules  One role's rules.
	 * @param array  $routes The endpoints.
	 * @param string $ns     Their namespace.
	 * @return string Escaped HTML.
	 */
	private static function summary( array $rules, array $routes, $ns ) {
		$allowed = array();
		foreach ( $routes as $route ) {
			$allowed[ (int) Rule_Evaluator::is_allowed( $rules, $route, $ns ) ] = true;
		}
		if ( 1 === count( $allowed ) ) {
			return self::status( isset( $allowed[1] ), '' );
		}
		return '<span class="dra-eff is-mixed">' . esc_html__( 'Partly allowed', 'disable-json-api' ) . '</span>';
	}

	/**
	 * Prints the heading naming who the page shows. It comes from the server, so it confirms which
	 * role is loaded; the dropdown only shows what was picked.
	 *
	 * @param string $who Role name, or "Logged-out visitors".
	 */
	private static function render_heading( $who ) {
		?>
		<div class="dra-box-h"><h2 id="dra-role-h"><?php echo esc_html( $who ); ?></h2></div>
		<?php
	}

	/**
	 * Prints the "Rules for" dropdown and Switch button, tied to the GET form.
	 *
	 * @param array  $options Value => label.
	 * @param string $role    Who is shown, '' for no one yet.
	 */
	private static function render_chooser( array $options, $role ) {
		?>
		<label class="dra-lbl" for="dra-role"><?php esc_html_e( 'Rules for', 'disable-json-api' ); ?></label>
		<div class="dra-field">
			<select id="dra-role" name="role" form="dra-switch" required>
				<?php if ( '' === $role ) : ?>
					<option value="" disabled selected><?php esc_html_e( 'Choose which role to edit…', 'disable-json-api' ); ?></option>
				<?php endif; ?>
				<?php foreach ( $options as $slug => $label ) : ?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( (string) $slug, $role ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php // Without JavaScript only (core's hide-if-js); admin.js switches as soon as a role is picked. ?>
			<button type="submit" class="button dra-switch-button hide-if-js" form="dra-switch"><?php esc_html_e( 'Switch', 'disable-json-api' ); ?></button>
		</div>
		<?php
	}
}
