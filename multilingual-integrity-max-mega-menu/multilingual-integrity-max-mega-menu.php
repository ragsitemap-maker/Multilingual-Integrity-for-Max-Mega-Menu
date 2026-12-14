<?php
/**
 * Plugin Name: Multilingual Integrity for Max Mega Menu
 * Description: Shares primary-language Max Mega Menu widgets across verified Polylang translated menus.
 * Version: 1.0.1
 * Author: ragsitemap-maker
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Text Domain: multilingual-integrity-max-mega-menu
 */

namespace Multilingual_Integrity_Max_Mega_Menu;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/class-shared-mega-menu-widgets.php';

/**
 * Own the plugin bootstrap, settings, and administrator revalidation request.
 */
final class Plugin {

	const VERSION = '1.0.1';

	const OPTION_SHARED_MEGA_MENU_WIDGETS   = 'mimmm_enable_shared_widgets';
	const OPTION_SHARED_MEGA_MENU_LOCATIONS = 'mimmm_shared_locations';

	const SHARED_MEGAMENU_EMPTY_LOCATION_VALUE = '';
	const SETTINGS_GROUP                      = 'mimmm_settings';
	const SETTINGS_PAGE                       = 'multilingual-integrity-max-mega-menu';
	const SETTINGS_SECTION                    = 'mimmm_integration';

	const ADMIN_ACTION_REVALIDATE_SHARED_MEGAMENU = 'mimmm_revalidate_widget_index';
	const SHARED_MEGAMENU_REVALIDATE_NONCE_ACTION = 'mimmm_revalidate_widget_index';
	const SHARED_MEGAMENU_REVALIDATE_NONCE_FIELD  = 'mimmm_revalidation_nonce';
	const SHARED_MEGAMENU_REVALIDATE_NOTICE_QUERY_ARG = 'mimmm_revalidation_status';
	const SHARED_MEGAMENU_REVALIDATE_FORM_ID = 'mimmm-revalidation-form';

	/** Register the optional runtime integration and administrator controls. */
	public static function boot() {
		if ( self::is_shared_megamenu_widgets_enabled() ) {
			Shared_Mega_Menu_Widgets::register();
		}

		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
			add_action( 'admin_menu', array( __CLASS__, 'register_settings_page' ) );
			add_action( 'updated_option', array( __CLASS__, 'handle_shared_megamenu_setting_update' ), 20, 3 );
			add_action(
				'admin_post_' . self::ADMIN_ACTION_REVALIDATE_SHARED_MEGAMENU,
				array( __CLASS__, 'handle_revalidate_shared_megamenu_index' )
			);
			add_filter(
				'plugin_action_links_' . plugin_basename( __FILE__ ),
				array( __CLASS__, 'add_settings_action_link' )
			);
		}
	}

	/** Determine whether the multilingual Max Mega Menu integration is enabled. */
	public static function is_shared_megamenu_widgets_enabled() {
		$value = get_option( self::OPTION_SHARED_MEGA_MENU_WIDGETS, 0 );

		return 1 === $value || '1' === $value;
	}

	/**
	 * Read the saved base-location selection.
	 *
	 * Null means the administrator has not saved the control yet. False means
	 * malformed storage and fails closed at consumers.
	 *
	 * @return string[]|null|false
	 */
	public static function get_shared_megamenu_location_selection() {
		return Shared_Mega_Menu_Widgets::get_location_selection();
	}

	/** Determine whether one base theme location participates in sharing. */
	public static function is_shared_megamenu_location_selected( $location ) {
		return Shared_Mega_Menu_Widgets::is_location_selected( $location );
	}

	/** Return a deterministic selection value for the index signature. */
	public static function get_shared_megamenu_location_signature_value() {
		return Shared_Mega_Menu_Widgets::get_location_signature_value();
	}

	/** Normalize the enable checkbox. */
	public static function sanitize_shared_megamenu_widgets_option( $value ) {
		return in_array( $value, array( 1, '1', true ), true ) ? 1 : 0;
	}

	/** Strictly admit base theme locations owned by the current menu map. */
	public static function sanitize_shared_megamenu_locations_option( $value ) {
		$stored   = get_option( self::OPTION_SHARED_MEGA_MENU_LOCATIONS, false );
		$fallback = is_array( $stored ) ? $stored : false;

		if ( ! is_array( $value ) ) {
			self::add_shared_megamenu_location_error();
			return $fallback;
		}

		$allowed = Shared_Mega_Menu_Widgets::get_admin_location_keys();
		if ( false === $allowed ) {
			self::add_shared_megamenu_location_error();
			return $fallback;
		}
		$allowed = array_fill_keys( $allowed, true );

		$locations = array();
		foreach ( $value as $location ) {
			if ( self::SHARED_MEGAMENU_EMPTY_LOCATION_VALUE === $location ) {
				continue;
			}
			if ( ! is_string( $location ) || ! isset( $allowed[ $location ] ) ) {
				self::add_shared_megamenu_location_error();
				return $fallback;
			}
			$locations[] = $location;
		}

		$locations = array_values( array_unique( $locations ) );
		sort( $locations, SORT_STRING );

		return $locations;
	}

	/** Register one bounded Settings API error without exposing the payload. */
	private static function add_shared_megamenu_location_error() {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				self::OPTION_SHARED_MEGA_MENU_LOCATIONS,
				'mimmm_invalid_locations',
				__( 'The menu location selection was not saved because it did not match the current menu locations.', 'multilingual-integrity-max-mega-menu' ),
				'error'
			);
		}
	}

	/**
	 * Rebuild the derived index after an authorized settings change.
	 *
	 * The Settings API owns capability and nonce admission. This callback runs
	 * only after WordPress commits a normalized preference.
	 */
	public static function handle_shared_megamenu_setting_update( $option, $old_value, $value ) {
		unset( $old_value );
		if (
			self::OPTION_SHARED_MEGA_MENU_WIDGETS === $option
			&& in_array( $value, array( 1, '1', true ), true )
		) {
			Shared_Mega_Menu_Widgets::invalidate_admin_index();
			return;
		}

		if (
			self::OPTION_SHARED_MEGA_MENU_LOCATIONS === $option
			&& self::is_shared_megamenu_widgets_enabled()
		) {
			Shared_Mega_Menu_Widgets::invalidate_admin_index();
		}
	}

	/** Rebuild the derived index on an explicit administrator request. */
	public static function handle_revalidate_shared_megamenu_index() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You are not allowed to revalidate the multilingual Mega Menu index.', 'multilingual-integrity-max-mega-menu' ),
				esc_html__( 'Forbidden', 'multilingual-integrity-max-mega-menu' ),
				array( 'response' => 403 )
			);
		}

		if (
			! isset( $_SERVER['REQUEST_METHOD'] )
			|| 'POST' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
		) {
			wp_die(
				esc_html__( 'Index revalidation requires a POST request.', 'multilingual-integrity-max-mega-menu' ),
				esc_html__( 'Method Not Allowed', 'multilingual-integrity-max-mega-menu' ),
				array( 'response' => 405 )
			);
		}

		check_admin_referer(
			self::SHARED_MEGAMENU_REVALIDATE_NONCE_ACTION,
			self::SHARED_MEGAMENU_REVALIDATE_NONCE_FIELD
		);

		$status = 'disabled';
		if ( self::is_shared_megamenu_widgets_enabled() ) {
			$status = Shared_Mega_Menu_Widgets::activate_admin_index()
				? 'refreshed'
				: 'unavailable';
		}

		set_transient(
			self::shared_megamenu_revalidation_transient_key(),
			array( 'status' => $status ),
			5 * MINUTE_IN_SECONDS
		);

		$redirect_url = add_query_arg(
			array( self::SHARED_MEGAMENU_REVALIDATE_NOTICE_QUERY_ARG => $status ),
			admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	/** Return the current administrator's one-time revalidation result key. */
	private static function shared_megamenu_revalidation_transient_key() {
		return 'mimmm_revalidation_result_' . get_current_user_id();
	}

	/** Register the integration settings and their single UI section. */
	public static function register_settings() {
		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_SHARED_MEGA_MENU_WIDGETS,
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( __CLASS__, 'sanitize_shared_megamenu_widgets_option' ),
				'default'           => 0,
				'show_in_rest'      => false,
			)
		);

		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_SHARED_MEGA_MENU_LOCATIONS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_shared_megamenu_locations_option' ),
				'show_in_rest'      => false,
			)
		);

		add_settings_section(
			self::SETTINGS_SECTION,
			esc_html__( 'Multilingual Integrity for Max Mega Menu', 'multilingual-integrity-max-mega-menu' ),
			array( __CLASS__, 'render_shared_megamenu_widgets_section' ),
			self::SETTINGS_PAGE
		);

		add_settings_field(
			self::OPTION_SHARED_MEGA_MENU_WIDGETS,
			esc_html__( 'Multilingual widget reuse', 'multilingual-integrity-max-mega-menu' ),
			array( __CLASS__, 'render_shared_megamenu_widgets_field' ),
			self::SETTINGS_PAGE,
			self::SETTINGS_SECTION
		);
	}

	/** Add the product page under WordPress Settings. */
	public static function register_settings_page() {
		add_options_page(
			esc_html__( 'Multilingual Integrity for Max Mega Menu', 'multilingual-integrity-max-mega-menu' ),
			esc_html__( 'Multilingual Max Mega', 'multilingual-integrity-max-mega-menu' ),
			'manage_options',
			self::SETTINGS_PAGE,
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/** Render the settings page. */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<?php self::render_shared_megamenu_revalidation_notice(); ?>
			<form action="options.php" method="post">
				<?php
				settings_fields( self::SETTINGS_GROUP );
				do_settings_sections( self::SETTINGS_PAGE );
				submit_button();
				?>
			</form>
			<?php self::render_shared_megamenu_revalidation_form(); ?>
		</div>
		<?php
	}

	/** Render the one-time result of an explicit index revalidation. */
	public static function render_shared_megamenu_revalidation_notice() {
		$status = '';
		if (
			isset( $_GET[ self::SHARED_MEGAMENU_REVALIDATE_NOTICE_QUERY_ARG ] )
			&& is_string( $_GET[ self::SHARED_MEGAMENU_REVALIDATE_NOTICE_QUERY_ARG ] )
		) {
			$status = sanitize_key( wp_unslash( $_GET[ self::SHARED_MEGAMENU_REVALIDATE_NOTICE_QUERY_ARG ] ) );
		}

		$stored = get_transient( self::shared_megamenu_revalidation_transient_key() );
		if ( ! is_array( $stored ) || ! isset( $stored['status'] ) || $status !== $stored['status'] ) {
			return;
		}

		$notices = array(
			'refreshed' => array(
				'class'   => 'notice notice-success',
				'message' => __( 'The multilingual Mega Menu index was revalidated successfully.', 'multilingual-integrity-max-mega-menu' ),
			),
			'unavailable' => array(
				'class'   => 'notice notice-warning',
				'message' => __( 'The multilingual Mega Menu index could not be verified from the current menu and widget data. No third-party data was changed.', 'multilingual-integrity-max-mega-menu' ),
			),
			'disabled' => array(
				'class'   => 'notice notice-warning',
				'message' => __( 'Enable and save the integration before revalidating its index.', 'multilingual-integrity-max-mega-menu' ),
			),
		);

		if ( ! isset( $notices[ $status ] ) ) {
			return;
		}

		delete_transient( self::shared_megamenu_revalidation_transient_key() );
		printf(
			'<div class="%1$s"><p>%2$s</p></div>',
			esc_attr( $notices[ $status ]['class'] ),
			esc_html( $notices[ $status ]['message'] )
		);
	}

	/** Render the external POST form targeted by the setting-field button. */
	public static function render_shared_megamenu_revalidation_form() {
		if ( ! self::is_shared_megamenu_widgets_enabled() ) {
			return;
		}
		?>
		<form
			id="<?php echo esc_attr( self::SHARED_MEGAMENU_REVALIDATE_FORM_ID ); ?>"
			action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
			method="post"
		>
			<input
				type="hidden"
				name="action"
				value="<?php echo esc_attr( self::ADMIN_ACTION_REVALIDATE_SHARED_MEGAMENU ); ?>"
			/>
			<?php
			wp_nonce_field(
				self::SHARED_MEGAMENU_REVALIDATE_NONCE_ACTION,
				self::SHARED_MEGAMENU_REVALIDATE_NONCE_FIELD
			);
			?>
		</form>
		<?php
	}

	/** Explain the integration's single responsibility. */
	public static function render_shared_megamenu_widgets_section() {
		echo '<p>' . esc_html__(
			'Share one primary-language set of Max Mega Menu widgets across verified Polylang translated menus without maintaining a separate widget set for every language.',
			'multilingual-integrity-max-mega-menu'
		) . '</p>';
	}

	/** Render the enable control, guide, location choices, and index status. */
	public static function render_shared_megamenu_widgets_field() {
		$enabled = self::is_shared_megamenu_widgets_enabled();
		?>
		<input
			type="hidden"
			name="<?php echo esc_attr( self::OPTION_SHARED_MEGA_MENU_WIDGETS ); ?>"
			value="0"
		/>
		<label for="<?php echo esc_attr( self::OPTION_SHARED_MEGA_MENU_WIDGETS ); ?>">
			<input
				type="checkbox"
				id="<?php echo esc_attr( self::OPTION_SHARED_MEGA_MENU_WIDGETS ); ?>"
				name="<?php echo esc_attr( self::OPTION_SHARED_MEGA_MENU_WIDGETS ); ?>"
				value="1"
				<?php checked( $enabled ); ?>
			/>
			<?php echo esc_html__( 'Render translated menus with the primary-language Max Mega Menu widgets.', 'multilingual-integrity-max-mega-menu' ); ?>
		</label>
		<p class="description">
			<?php echo esc_html__( 'Disabled by default. Widgets are shared only in the menu locations selected and saved below.', 'multilingual-integrity-max-mega-menu' ); ?>
		</p>
		<div class="mimmm-guide">
			<h4><?php echo esc_html__( 'How reuse is decided', 'multilingual-integrity-max-mega-menu' ); ?></h4>
			<p>
				<?php echo esc_html__( 'After a translated menu passes verification, its output may be reused within the same anonymous page request only when the language, menu location, menu, page context, and output settings are unchanged. Its placement or trigger method does not affect the decision.', 'multilingual-integrity-max-mega-menu' ); ?>
			</p>

			<h4><?php echo esc_html__( 'How menu items are matched', 'multilingual-integrity-max-mega-menu' ); ?></h4>
			<ul class="ul-disc">
				<li>
					<strong><?php echo esc_html__( 'Automatic Polylang matching:', 'multilingual-integrity-max-mega-menu' ); ?></strong>
					<?php echo esc_html__( 'Pages, posts, custom post types, and taxonomy terms are matched through their Polylang translations. They do not need a CSS class.', 'multilingual-integrity-max-mega-menu' ); ?>
				</li>
				<li>
					<strong><?php echo esc_html__( 'Manual matching:', 'multilingual-integrity-max-mega-menu' ); ?></strong>
					<?php echo esc_html__( 'Custom Links, post type archives, and other items that Polylang cannot translate automatically need the same CSS class in both menus.', 'multilingual-integrity-max-mega-menu' ); ?>
				</li>
			</ul>

			<h4><?php echo esc_html__( 'Custom Links: add a matching CSS class', 'multilingual-integrity-max-mega-menu' ); ?></h4>
			<ol>
				<li><?php echo esc_html__( 'Open the primary-language menu and its translated menu in Appearance > Menus.', 'multilingual-integrity-max-mega-menu' ); ?></li>
				<li><?php echo esc_html__( 'Expand the corresponding menu item in both menus.', 'multilingual-integrity-max-mega-menu' ); ?></li>
				<li><?php echo esc_html__( 'In CSS Classes, enter the same unique class on both items. If CSS Classes is hidden, enable it from Screen Options.', 'multilingual-integrity-max-mega-menu' ); ?></li>
			</ol>
			<p class="description">
				<strong><?php echo esc_html__( 'Class format:', 'multilingual-integrity-max-mega-menu' ); ?></strong>
				<code><?php echo esc_html( 'mimmm-map--' ); ?></code>
				<?php echo esc_html__( 'followed by lowercase letters, numbers, hyphens, or underscores.', 'multilingual-integrity-max-mega-menu' ); ?>
				<strong><?php echo esc_html__( 'Example:', 'multilingual-integrity-max-mega-menu' ); ?></strong>
				<code><?php echo esc_html( 'mimmm-map--products' ); ?></code>
			</p>

			<h4><?php echo esc_html__( 'What the shared Mega Menu must preserve', 'multilingual-integrity-max-mega-menu' ); ?></h4>
			<ul class="ul-disc">
				<li><?php echo esc_html__( 'Only menu branches with Standard or Grid Mega Menu enabled are checked. Standard, Grid, and mixed layouts are supported.', 'multilingual-integrity-max-mega-menu' ); ?></li>
				<li><?php echo esc_html__( 'Each source item must have exactly one translated counterpart under the corresponding translated parent.', 'multilingual-integrity-max-mega-menu' ); ?></li>
				<li><?php echo esc_html__( 'Items may be reordered, and menu branches outside the shared Mega Menu may differ between languages.', 'multilingual-integrity-max-mega-menu' ); ?></li>
			</ul>

			<h4><?php echo esc_html__( 'Editing and data safety', 'multilingual-integrity-max-mega-menu' ); ?></h4>
			<ul class="ul-disc">
				<li><?php echo esc_html__( 'Edit shared Max Mega Menu widget content from the primary-language menu.', 'multilingual-integrity-max-mega-menu' ); ?></li>
				<li><?php echo esc_html__( 'After successful verification, translated duplicate Max Mega Menu widgets are hidden from Appearance > Widgets to reduce editor load.', 'multilingual-integrity-max-mega-menu' ); ?></li>
				<li><?php echo esc_html__( 'The feature never deletes or rewrites stored widgets, menu items, or Max Mega Menu metadata.', 'multilingual-integrity-max-mega-menu' ); ?></li>
			</ul>
		</div>
		<?php self::render_shared_megamenu_location_choices(); ?>
		<?php self::render_shared_megamenu_index_status( $enabled ); ?>
		<?php
		if ( $enabled ) {
			submit_button(
				esc_html__( 'Revalidate now', 'multilingual-integrity-max-mega-menu' ),
				'secondary',
				'mimmm_revalidate_submit',
				false,
				array( 'form' => self::SHARED_MEGAMENU_REVALIDATE_FORM_ID )
			);
		}
	}

	/** Render source-only base-location choices without validating targets. */
	private static function render_shared_megamenu_location_choices() {
		echo '<h4>' . esc_html__( 'Choose menu locations', 'multilingual-integrity-max-mega-menu' ) . '</h4>';
		echo '<p class="description">' . esc_html__(
			'Select only the base menu locations that should use the primary-language Max Mega Menu widgets.',
			'multilingual-integrity-max-mega-menu'
		) . '</p>';

		$choices = Shared_Mega_Menu_Widgets::get_admin_location_choices();
		if ( false === $choices ) {
			echo '<p class="description">' . esc_html__(
				'The current Mega Menu locations could not be detected. The saved location selection will be preserved.',
				'multilingual-integrity-max-mega-menu'
			) . '</p>';
			return;
		}

		$selection = self::get_shared_megamenu_location_selection();
		$selected  = array();
		if ( is_array( $selection ) ) {
			$selected = array_fill_keys( $selection, true );
		} elseif ( null === $selection ) {
			foreach ( $choices as $choice ) {
				if ( ! empty( $choice['recommended'] ) ) {
					$selected[ $choice['location'] ] = true;
				}
			}
		}

		echo '<fieldset class="mimmm-locations">';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Shared Mega Menu locations', 'multilingual-integrity-max-mega-menu' ) . '</legend>';
		printf(
			'<input type="hidden" name="%1$s[]" value="%2$s" />',
			esc_attr( self::OPTION_SHARED_MEGA_MENU_LOCATIONS ),
			esc_attr( self::SHARED_MEGAMENU_EMPTY_LOCATION_VALUE )
		);

		if ( ! $choices ) {
			echo '<p class="description">' . esc_html__(
				'No translated base menu locations are currently available.',
				'multilingual-integrity-max-mega-menu'
			) . '</p>';
		}

		foreach ( $choices as $choice ) {
			$location = $choice['location'];
			printf(
				'<p><label><input type="checkbox" name="%1$s[]" value="%2$s" %3$s /> %4$s</label></p>',
				esc_attr( self::OPTION_SHARED_MEGA_MENU_LOCATIONS ),
				esc_attr( $location ),
				checked( isset( $selected[ $location ] ), true, false ),
				esc_html(
					! empty( $choice['available'] )
						? sprintf(
							/* translators: 1: theme location, 2: source menu ID, 3: translated menu count, 4: source Max Mega Menu widget count. */
							__( '%1$s — source menu %2$d; translated menus %3$d; source Max Mega Menu widgets %4$d', 'multilingual-integrity-max-mega-menu' ),
							$location,
							$choice['source_menu_id'],
							$choice['target_count'],
							$choice['source_widget_count']
						)
						: sprintf(
							/* translators: 1: theme location, 2: source menu ID, 3: translated menu count. */
							__( '%1$s — source menu %2$d; translated menus %3$d; source data unavailable', 'multilingual-integrity-max-mega-menu' ),
							$location,
							$choice['source_menu_id'],
							$choice['target_count']
						)
				)
			);
		}

		echo '<p class="description">' . esc_html__(
			'Opening this page inspects primary-language source menus only. Translated menus are fully checked after saving or revalidating. Suggested selections do not take effect until settings are saved.',
			'multilingual-integrity-max-mega-menu'
		) . '</p>';
		echo '</fieldset>';
	}

	/** Render a bounded distinction between the saved preference and verification. */
	private static function render_shared_megamenu_index_status( $enabled ) {
		if ( ! $enabled ) {
			return;
		}

		echo '<h4>' . esc_html__( 'Verification results', 'multilingual-integrity-max-mega-menu' ) . '</h4>';

		$status = Shared_Mega_Menu_Widgets::get_admin_index_status();
		if ( 'fresh' === $status['status'] ) {
			$message = sprintf(
				/* translators: 1: verified translated menus, 2: mismatched menus, 3: shared source Max Mega Menu widgets, 4: hidden legacy duplicate Max Mega Menu widgets. */
				__( 'Verified translated menus: %1$d; mismatched menus: %2$d; shared source Max Mega Menu widgets: %3$d; hidden legacy duplicate Max Mega Menu widgets: %4$d.', 'multilingual-integrity-max-mega-menu' ),
				$status['valid_pair_count'],
				$status['mismatch_pair_count'],
				$status['source_widget_count'],
				$status['hidden_widget_count']
			);
		} elseif ( 'stale' === $status['status'] ) {
			$message = __( 'The multilingual Mega Menu index is stale and will be rebuilt from current menu and widget data before it can hide duplicate controls.', 'multilingual-integrity-max-mega-menu' );
		} else {
			$message = __( 'The integration is enabled, but no verified management index is available yet. No widget data has been changed.', 'multilingual-integrity-max-mega-menu' );
		}

		echo '<p class="description"><strong>' . esc_html( $message ) . '</strong></p>';

		foreach ( $status['pairs'] as $pair ) {
			if ( 'mismatch' !== $pair['status'] ) {
				continue;
			}
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: language slug, 2: menu location, 3: translated menu ID. */
					__( 'Not shared: language %1$s, location %2$s, menu %3$d did not pass the shared-subtree identity and metadata check.', 'multilingual-integrity-max-mega-menu' ),
					$pair['language'],
					$pair['location'],
					$pair['target_menu_id']
				)
			) . '</p>';
		}
	}

	/** Add a direct link from the Plugins screen to this plugin's settings. */
	public static function add_settings_action_link( $links ) {
		$settings_link = sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( admin_url( 'options-general.php?page=' . self::SETTINGS_PAGE ) ),
			esc_html__( 'Settings', 'multilingual-integrity-max-mega-menu' )
		);

		array_unshift( $links, $settings_link );

		return $links;
	}
}

Plugin::boot();
