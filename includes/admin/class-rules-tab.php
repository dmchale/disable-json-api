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
 * One role at a time, picked from a dropdown, with its default always on top
 * ("Admin screen: structure", Rules tab details). The page is one
 * form, saved from the bar at the bottom. Group and endpoint rules come later.
 */
final class Rules_Tab {

	/**
	 * Form action (and nonce action) for "Save changes".
	 */
	const SAVE = 'disable_rest_api_save_rules';

	/**
	 * The `role` value for logged-out visitors: sanitize_key() strips `*`, so no role slug can match it.
	 */
	const VISITORS = '*';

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
			'rules-saved' => array( __( 'Changes saved.', 'disable-json-api' ), 'success' ),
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
		// Adding one role to a malformed list would leave every other role unmanaged, with full access (6.7).
		if ( ! $visitors && ! is_array( $settings['roles'] ?? null ) ) {
			wp_die( esc_html__( 'The stored settings are damaged, so this change was not saved.', 'disable-json-api' ), 500 );
		}

		$rules = $visitors ? ( $settings['logged_out'] ?? null ) : ( $settings['roles'][ $role ] ?? null );
		$rules = is_array( $rules ) ? $rules : array();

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
		// shortcut: no History entry yet; record one here when revisions land (6.6).
		update_option( Settings::OPTION, $settings, true );
		Admin::redirect( 'rules-saved', 'rules', array( 'role' => $role ) );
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

		// Logged-out visitors are always managed (a missing entry denies them, 6.7); an unconfigured role has no default picked.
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
		<form class="dra-rules" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>">
			<input type="hidden" name="role" value="<?php echo esc_attr( $role ); ?>">
			<?php wp_nonce_field( self::SAVE ); ?>

			<section class="dra-box dra-role" aria-labelledby="dra-role-h">
				<?php self::render_heading( $who ); ?>
				<div class="dra-top">
					<span class="dra-lbl" aria-hidden="true"><?php esc_html_e( 'Default behavior:', 'disable-json-api' ); ?></span>
					<?php // data-dra-change names this setting in the save bar's list of pending changes (admin.js). ?>
					<fieldset class="dra-defrow" data-dra-change="<?php esc_attr_e( 'Default behavior', 'disable-json-api' ); ?>" data-dra-none="<?php esc_attr_e( 'Full access, not managed', 'disable-json-api' ); ?>">
						<legend class="screen-reader-text"><?php esc_html_e( 'Default behavior', 'disable-json-api' ); ?></legend>
						<?php foreach ( self::modes() as $key => $label ) : ?>
							<input type="radio" id="dra-d-<?php echo esc_attr( $key ); ?>" name="default" value="<?php echo esc_attr( $key ); ?>" required <?php checked( $key, $mode ); ?>><label for="dra-d-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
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
		</form>
		<?php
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
