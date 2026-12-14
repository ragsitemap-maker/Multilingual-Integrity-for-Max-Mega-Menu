<?php
/**
 * Share primary-language Max Mega Menu widgets across Polylang menus.
 *
 * @package Multilingual_Integrity_Max_Mega_Menu
 */

namespace Multilingual_Integrity_Max_Mega_Menu;

defined( 'ABSPATH' ) || exit;

/**
 * Projects primary-language Standard and Grid Layout data onto translated
 * Mega Menu subtrees whose item identities can be proven without copying or
 * deleting widget instances.
 */
final class Shared_Mega_Menu_Widgets {

	/** Max Mega Menu post-meta key. */
	const META_KEY = '_megamenu';

	/** Max Mega Menu internal widget sidebar ID. */
	const SIDEBAR_ID = 'mega-menu';

	/** Polylang separator used for temporary translated theme locations. */
	const LOCATION_SEPARATOR = '___';

	/** Saved base theme locations that participate in widget sharing. */
	const LOCATION_OPTION = 'mimmm_shared_locations';

	/** Rebuildable Widgets-screen projection index. */
	const INDEX_OPTION = 'mimmm_widget_index';

	/** Invalidation token compared with every stored projection index. */
	const INDEX_TOKEN_OPTION = 'mimmm_widget_index_token';

	/** Stored index schema version. */
	const INDEX_SCHEMA_VERSION = 2;

	/** Reserved custom menu-item CSS class prefix used as a manual identity. */
	const MANUAL_KEY_PREFIX = 'mimmm-map--';

	/**
	 * Transformed metadata keyed by target menu-item ID for one render pass.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static $runtime_metadata = array();

	/**
	 * Request-local widget option entries keyed by option name and instance number.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private static $runtime_widget_options = array();

	/**
	 * Dynamic option hooks registered for the active render pass.
	 *
	 * @var string[]
	 */
	private static $runtime_widget_option_hooks = array();

	/**
	 * Fully prepared projections keyed by exact menu identity for this request.
	 *
	 * @var array<string, array{metadata: array<int, array<string, mixed>>, widget_options: array<string, array<int, array<string, mixed>>>}>
	 */
	private static $runtime_projection_memo = array();

	/** Final Mega Menu HTML keyed by exact render identity for this request. */
	private static $runtime_menu_output_memo = array();

	/**
	 * In-flight wp_nav_menu calls keyed by their argument object identity.
	 *
	 * @var array<string, array{args: object, key: string, generation: int, projection_ready: bool}>
	 */
	private static $runtime_menu_candidates = array();

	/** Request-local mutation generation for safe final-output commits. */
	private static $runtime_menu_generation = 0;

	/**
	 * Target-only widget IDs hidden during one widgets.php request.
	 *
	 * @var array<string, bool>
	 */
	private static $hidden_widget_ids = array();

	/**
	 * Last-known proven IDs used only to preserve stored sidebar assignments.
	 *
	 * @var array<string, bool>
	 */
	private static $preserved_widget_ids = array();

	/** Whether the optional integration hooks were already registered. */
	private static $registered = false;

	/** Whether this request already scheduled one index rebuild. */
	private static $index_rebuild_scheduled = false;

	/** Prevent recursive index builds and index-option invalidation loops. */
	private static $index_building = false;

	/** Register the optional integration hooks. */
	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_filter( 'pre_wp_nav_menu', array( __CLASS__, 'reuse_runtime_menu_output' ), PHP_INT_MAX, 2 );
		add_filter( 'megamenu_nav_menu_objects_before', array( __CLASS__, 'prepare_runtime_context' ), 1, 2 );
		add_filter( 'get_post_metadata', array( __CLASS__, 'filter_post_metadata' ), 20, 5 );
		add_filter( 'megamenu_nav_menu_objects_after', array( __CLASS__, 'clear_runtime_context' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_nav_menu', array( __CLASS__, 'capture_runtime_menu_output' ), PHP_INT_MAX, 2 );
		add_action( 'load-widgets.php', array( __CLASS__, 'prepare_widget_screen' ) );
		add_filter( 'pre_update_option_sidebars_widgets', array( __CLASS__, 'preserve_hidden_sidebar_widgets' ), PHP_INT_MAX, 3 );

		add_action( 'wp_update_nav_menu', array( __CLASS__, 'invalidate_admin_index' ), 10, 1 );
		add_action( 'wp_delete_nav_menu', array( __CLASS__, 'invalidate_admin_index' ), 10, 1 );
		add_action( 'added_post_meta', array( __CLASS__, 'invalidate_admin_index_for_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'invalidate_admin_index_for_meta' ), 10, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'invalidate_admin_index_for_meta' ), 10, 4 );
		add_action( 'added_option', array( __CLASS__, 'invalidate_admin_index_for_added_option' ), 10, 2 );
		add_action( 'updated_option', array( __CLASS__, 'invalidate_admin_index_for_updated_option' ), 10, 3 );
		add_action( 'deleted_option', array( __CLASS__, 'invalidate_admin_index_for_deleted_option' ), 10, 1 );
	}

	/**
	 * Reuse a complete successful Shared Mega Menu render before WordPress does
	 * any menu, walker, or widget work for the repeated call.
	 *
	 * @param mixed $output Existing short-circuit output.
	 * @param mixed $args   Filtered wp_nav_menu arguments.
	 * @return mixed
	 */
	public static function reuse_runtime_menu_output( $output, $args ) {
		if ( null !== $output || ! self::is_runtime_menu_memo_request() ) {
			return $output;
		}

		$key = self::runtime_menu_output_key( $args );
		if ( false === $key ) {
			return $output;
		}
		if ( isset( self::$runtime_menu_output_memo[ $key ] ) ) {
			return self::$runtime_menu_output_memo[ $key ];
		}

		$identity = spl_object_hash( $args );
		self::$runtime_menu_candidates[ $identity ] = array(
			'args'             => $args,
			'key'              => $key,
			'generation'       => self::$runtime_menu_generation,
			'projection_ready' => false,
		);

		return $output;
	}

	/**
	 * Capture the final filtered menu HTML only after this exact call proved a
	 * complete Shared projection.
	 *
	 * @param mixed $output Final wp_nav_menu output.
	 * @param mixed $args   Filtered wp_nav_menu arguments.
	 * @return mixed
	 */
	public static function capture_runtime_menu_output( $output, $args ) {
		if ( ! is_object( $args ) ) {
			return $output;
		}

		$identity = spl_object_hash( $args );
		if ( ! isset( self::$runtime_menu_candidates[ $identity ] ) ) {
			return $output;
		}

		$candidate = self::$runtime_menu_candidates[ $identity ];
		unset( self::$runtime_menu_candidates[ $identity ] );

		// Upstream resource tags can be emitted only once per request. Keep that
		// render intact; a later resource-free output may still become reusable.
		if (
			$candidate['args'] === $args
			&& $candidate['projection_ready']
			&& $candidate['generation'] === self::$runtime_menu_generation
			&& is_string( $output )
			&& '' !== $output
			&& 0 === preg_match( '/<(?:style|script|link)\b/i', $output )
		) {
			self::$runtime_menu_output_memo[ $candidate['key'] ] = $output;
		}

		return $output;
	}

	/** Allow memoization only for an anonymous public frontend document request. */
	private static function is_runtime_menu_memo_request() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] )
			? strtoupper( $_SERVER['REQUEST_METHOD'] )
			: '';

		return in_array( $method, array( 'GET', 'HEAD' ), true )
			&& function_exists( 'is_admin' )
			&& ! is_admin()
			&& function_exists( 'is_user_logged_in' )
			&& ! is_user_logged_in()
			&& ( ! function_exists( 'is_customize_preview' ) || ! is_customize_preview() )
			&& ( ! function_exists( 'wp_doing_ajax' ) || ! wp_doing_ajax() )
			&& ( ! function_exists( 'wp_doing_cron' ) || ! wp_doing_cron() )
			&& ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST )
			&& ( ! defined( 'WP_CLI' ) || ! WP_CLI );
	}

	/** Build an exact, bounded identity from Max Mega Menu's filtered arguments. */
	private static function runtime_menu_output_key( $args ) {
		if (
			! is_object( $args )
			|| ! isset( $args->walker )
			|| ! is_object( $args->walker )
			|| 'Mega_Menu_Walker' !== get_class( $args->walker )
			|| ! function_exists( 'pll_current_language' )
			|| ! function_exists( 'pll_default_language' )
		) {
			return false;
		}

		try {
			$current_language = pll_current_language( 'slug' );
			$default_language = pll_default_language( 'slug' );
		} catch ( \Throwable $throwable ) {
			return false;
		}

		$location = isset( $args->theme_location ) && is_string( $args->theme_location )
			? $args->theme_location
			: '';
		$menu_id = self::menu_id_from_argument( $args->menu ?? 0 );
		if (
			! is_string( $current_language )
			|| '' === $current_language
			|| ! is_string( $default_language )
			|| '' === $default_language
			|| $current_language === $default_language
			|| ! self::is_location_selected( $location )
			|| 0 === $menu_id
		) {
			return false;
		}

		$menu_argument       = $args->menu ?? 0;
		$menu_args           = get_object_vars( $args );
		$menu_args['menu']   = is_object( $menu_argument )
			? array(
				'class'      => get_class( $menu_argument ),
				'properties' => get_object_vars( $menu_argument ),
			)
			: $menu_argument;
		$menu_args['walker'] = 'Mega_Menu_Walker';
		unset( $menu_args['echo'] );

		global $post, $wp_query;
		$current_post_id = is_object( $post ) && isset( $post->ID )
			? self::bare_positive_integer( $post->ID )
			: 0;
		$queried_object_id = function_exists( 'get_queried_object_id' )
			? self::bare_positive_integer( get_queried_object_id() )
			: 0;
		$query_vars = is_object( $wp_query ) && isset( $wp_query->query_vars ) && is_array( $wp_query->query_vars )
			? $wp_query->query_vars
			: array();

		$valid      = true;
		$normalized = self::normalize_runtime_menu_value(
			array(
				'blog_id'           => function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0,
				'current_language'   => $current_language,
				'default_language'   => $default_language,
				'locale'             => function_exists( 'get_locale' ) ? (string) get_locale() : '',
				'method'             => strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ),
				'request_uri'        => (string) ( $_SERVER['REQUEST_URI'] ?? '' ),
				'queried_object_id'  => $queried_object_id,
				'current_post_id'    => $current_post_id,
				'query_vars'         => $query_vars,
				'menu_args'          => $menu_args,
			),
			0,
			$valid
		);

		return $valid ? hash( 'sha256', serialize( $normalized ) ) : false;
	}

	/** Recursively admit only a bounded scalar/array identity. */
	private static function normalize_runtime_menu_value( $value, $depth, &$valid ) {
		if ( ! $valid || 6 < $depth ) {
			$valid = false;
			return null;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			if ( 65535 < strlen( $value ) ) {
				$valid = false;
				return null;
			}
			return $value;
		}
		if ( ! is_array( $value ) || 128 < count( $value ) ) {
			$valid = false;
			return null;
		}

		$normalized = array();
		foreach ( $value as $key => $item ) {
			if ( ! is_int( $key ) && ( ! is_string( $key ) || 191 < strlen( $key ) ) ) {
				$valid = false;
				return null;
			}
			$normalized[ $key ] = self::normalize_runtime_menu_value( $item, $depth + 1, $valid );
			if ( ! $valid ) {
				return null;
			}
		}

		return $normalized;
	}

	/** Mark the current wp_nav_menu call after its Shared projection succeeds. */
	private static function mark_runtime_menu_render_cacheable( $args ) {
		if ( ! is_object( $args ) ) {
			return;
		}
		$identity = spl_object_hash( $args );
		if (
			isset( self::$runtime_menu_candidates[ $identity ] )
			&& self::$runtime_menu_candidates[ $identity ]['args'] === $args
		) {
			self::$runtime_menu_candidates[ $identity ]['projection_ready'] = true;
		}
	}

	/**
	 * Prepare a strict source-to-target metadata projection for one menu render.
	 *
	 * @param mixed $items Current-language menu items.
	 * @param mixed $args  wp_nav_menu arguments prepared by Max Mega Menu.
	 * @return mixed
	 */
	public static function prepare_runtime_context( $items, $args ) {
		self::reset_runtime_context();

		if (
			! is_array( $items )
			|| ! is_object( $args )
			|| ! function_exists( 'pll_current_language' )
			|| ! function_exists( 'pll_default_language' )
			|| ! function_exists( 'wp_get_nav_menu_items' )
			|| ! function_exists( 'get_post_meta' )
		) {
			return $items;
		}

		try {
			$current_language = pll_current_language( 'slug' );
			$default_language = pll_default_language( 'slug' );
		} catch ( \Throwable $throwable ) {
			return $items;
		}

		if (
			! is_string( $current_language )
			|| '' === $current_language
			|| ! is_string( $default_language )
			|| '' === $default_language
			|| $current_language === $default_language
		) {
			return $items;
		}

		$location = isset( $args->theme_location ) && is_string( $args->theme_location )
			? $args->theme_location
			: '';
		if ( ! self::is_location_selected( $location ) ) {
			return $items;
		}

		$target_menu_id = self::menu_id_from_argument( $args->menu ?? 0 );
		$source_menu_id = self::get_primary_menu_id( $location );

		if ( 0 === $source_menu_id || 0 === $target_menu_id || $source_menu_id === $target_menu_id ) {
			return $items;
		}

		$memo_key = self::runtime_projection_memo_key(
			$current_language,
			$default_language,
			$location,
			$source_menu_id,
			$target_menu_id,
			$items
		);
		if ( false !== $memo_key && isset( self::$runtime_projection_memo[ $memo_key ] ) ) {
			if ( self::activate_runtime_projection( self::$runtime_projection_memo[ $memo_key ] ) ) {
				self::mark_runtime_menu_render_cacheable( $args );
				return $items;
			}
			unset( self::$runtime_projection_memo[ $memo_key ] );
		}

		try {
			$source_items = wp_get_nav_menu_items(
				$source_menu_id,
				array( 'update_post_term_cache' => false )
			);
		} catch ( \Throwable $throwable ) {
			return $items;
		}

		$projection = self::build_menu_projection( $source_items, $items, $current_language );
		if ( false === $projection ) {
			return $items;
		}

		$widget_options = self::build_runtime_widget_option_projection( $projection['standard_parent_map'] );
		if ( false === $widget_options ) {
			return $items;
		}

		$payload = array(
			'metadata'       => $projection['metadata'],
			'widget_options' => $widget_options,
		);
		if ( ! self::activate_runtime_projection( $payload ) ) {
			return $items;
		}
		if ( false !== $memo_key ) {
			self::$runtime_projection_memo[ $memo_key ] = $payload;
		}
		self::mark_runtime_menu_render_cacheable( $args );

		return $items;
	}

	/**
	 * Build a sibling-order-independent identity for one exact render pair.
	 *
	 * @param string $current_language Current Polylang language slug.
	 * @param string $default_language Primary Polylang language slug.
	 * @param string $location         Base theme location.
	 * @param int    $source_menu_id   Primary-language menu ID.
	 * @param int    $target_menu_id   Current-language menu ID.
	 * @param mixed  $items            Current-language menu items.
	 * @return string|false
	 */
	private static function runtime_projection_memo_key( $current_language, $default_language, $location, $source_menu_id, $target_menu_id, $items ) {
		$fingerprint = self::menu_items_semantic_fingerprint( $items );
		if ( false === $fingerprint ) {
			return false;
		}

		return hash(
			'sha256',
			serialize(
				array(
					'current_language' => $current_language,
					'default_language' => $default_language,
					'location'         => $location,
					'source_menu_id'   => $source_menu_id,
					'target_menu_id'   => $target_menu_id,
					'target_tree'      => $fingerprint,
				)
			)
		);
	}

	/**
	 * Describe only target-tree fields that can change projection semantics.
	 *
	 * Sibling order and unrelated CSS classes are intentionally excluded. An
	 * invalid reserved class is represented rather than rejected here so an
	 * unrelated malformed branch cannot become a stricter admission gate than
	 * the existing shared-subtree validator.
	 *
	 * @param mixed $items Current-language menu items.
	 * @return array<int, array<string, mixed>>|false
	 */
	private static function menu_items_semantic_fingerprint( $items ) {
		if ( ! is_array( $items ) ) {
			return false;
		}

		$fingerprint = array();
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				return false;
			}

			$item_id = self::bare_positive_integer( $item->ID ?? 0 );
			if ( 0 === $item_id || isset( $fingerprint[ $item_id ] ) ) {
				return false;
			}

			$raw_parent = $item->menu_item_parent ?? 0;
			$parent_id  = in_array( $raw_parent, array( 0, '0' ), true )
				? 0
				: self::bare_positive_integer( $raw_parent );
			if ( 0 !== $raw_parent && '0' !== $raw_parent && 0 === $parent_id ) {
				return false;
			}

			$type   = isset( $item->type ) && is_scalar( $item->type ) ? (string) $item->type : '';
			$object = isset( $item->object ) && is_scalar( $item->object ) ? (string) $item->object : '';
			$raw_object_id = $item->object_id ?? 0;
			$object_id = in_array( $raw_object_id, array( 0, '0' ), true )
				? 0
				: self::bare_positive_integer( $raw_object_id );
			if ( 0 !== $raw_object_id && '0' !== $raw_object_id && 0 === $object_id ) {
				$object_id = array( 'invalid', gettype( $raw_object_id ) );
			}

			$reserved_classes = array();
			if ( isset( $item->classes ) ) {
				if ( ! is_array( $item->classes ) ) {
					$reserved_classes[] = array( 'invalid', gettype( $item->classes ) );
				} else {
					foreach ( $item->classes as $class_name ) {
						if ( ! is_string( $class_name ) ) {
							$reserved_classes[] = array( 'invalid', gettype( $class_name ) );
						} elseif ( 0 === strpos( $class_name, self::MANUAL_KEY_PREFIX ) ) {
							$reserved_classes[] = $class_name;
						}
					}
				}
			}
			usort(
				$reserved_classes,
				static function ( $left, $right ) {
					return strcmp( serialize( $left ), serialize( $right ) );
				}
			);

			$fingerprint[ $item_id ] = array(
				'id'               => $item_id,
				'parent'           => $parent_id,
				'type'             => $type,
				'object'           => $object,
				'object_id'        => $object_id,
				'reserved_classes' => $reserved_classes,
			);
		}

		ksort( $fingerprint, SORT_NUMERIC );
		return $fingerprint;
	}

	/** Activate one already validated projection for the current render pass. */
	private static function activate_runtime_projection( $payload ) {
		if (
			! is_array( $payload )
			|| ! isset( $payload['metadata'], $payload['widget_options'] )
			|| ! is_array( $payload['metadata'] )
			|| ! is_array( $payload['widget_options'] )
		) {
			return false;
		}

		self::$runtime_metadata       = $payload['metadata'];
		self::$runtime_widget_options = $payload['widget_options'];
		foreach ( array_keys( self::$runtime_widget_options ) as $option_name ) {
			if ( ! is_string( $option_name ) || '' === $option_name ) {
				self::reset_runtime_context();
				return false;
			}
			$hook = 'option_' . $option_name;
			add_filter( $hook, array( __CLASS__, 'filter_widget_option' ), 20, 2 );
			self::$runtime_widget_option_hooks[] = $hook;
		}

		return true;
	}

	/**
	 * Supply projected Max Mega Menu metadata during the active render pass.
	 *
	 * @param mixed  $value     Short-circuit value.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Requested metadata key.
	 * @param bool   $single    Whether a single value was requested.
	 * @param string $meta_type Metadata type.
	 * @return mixed
	 */
	public static function filter_post_metadata( $value, $object_id, $meta_key, $single, $meta_type = 'post' ) {
		$object_id = self::bare_positive_integer( $object_id );

		if (
			'post' !== $meta_type
			|| self::META_KEY !== $meta_key
			|| 0 === $object_id
			|| ! array_key_exists( $object_id, self::$runtime_metadata )
		) {
			return $value;
		}

		$metadata = self::$runtime_metadata[ $object_id ];

		// Metadata filters return the raw value list. WordPress unwraps index 0
		// itself when get_post_meta() was called with $single = true.
		return array( $metadata );
	}

	/**
	 * Project Standard Layout widget parent/order values for one render pass.
	 *
	 * @param mixed  $value  Stored widget option.
	 * @param string $option Option name.
	 * @return mixed
	 */
	public static function filter_widget_option( $value, $option ) {
		if ( ! is_string( $option ) || ! isset( self::$runtime_widget_options[ $option ] ) || ! is_array( $value ) ) {
			return $value;
		}

		foreach ( self::$runtime_widget_options[ $option ] as $number => $settings ) {
			$value[ $number ] = $settings;
		}

		return $value;
	}

	/**
	 * Clear the render projection after Max Mega Menu has built walker items.
	 *
	 * @param mixed $items Menu items.
	 * @param mixed $args  Menu arguments.
	 * @return mixed
	 */
	public static function clear_runtime_context( $items, $args = null ) {
		unset( $args );
		self::reset_runtime_context();
		return $items;
	}

	/** Remove every request-local projection and dynamic option hook. */
	private static function reset_runtime_context() {
		if ( function_exists( 'remove_filter' ) ) {
			foreach ( self::$runtime_widget_option_hooks as $hook ) {
				remove_filter( $hook, array( __CLASS__, 'filter_widget_option' ), 20 );
			}
		}

		self::$runtime_metadata           = array();
		self::$runtime_widget_options     = array();
		self::$runtime_widget_option_hooks = array();
	}

	/**
	 * Build the widgets.php projection only after WordPress loaded that screen.
	 */
	public static function prepare_widget_screen() {
		self::ensure_admin_index();
		$index = self::read_admin_index( false );
		self::$hidden_widget_ids = false === $index
			? array()
			: array_fill_keys( $index['hidden_widget_ids'], true );

		if ( self::$hidden_widget_ids ) {
			add_filter( 'sidebars_widgets', array( __CLASS__, 'filter_sidebar_widgets' ), PHP_INT_MAX, 1 );
		}
	}

	/** Build a fresh index immediately after an authorized setting enable. */
	public static function activate_admin_index() {
		self::replace_index_token();
		return self::rebuild_admin_index();
	}

	/** Mark the index stale after a menu change and coalesce one rebuild. */
	public static function invalidate_admin_index( $unused = null ) {
		unset( $unused );
		self::$runtime_projection_memo  = array();
		self::$runtime_menu_output_memo = array();
		++self::$runtime_menu_generation;
		self::replace_index_token();
		self::$hidden_widget_ids = array();
		self::schedule_index_rebuild();
	}

	/** Invalidate only when Max Mega Menu's owned metadata changed. */
	public static function invalidate_admin_index_for_meta( $meta_id, $object_id, $meta_key, $meta_value ) {
		unset( $meta_id, $object_id, $meta_value );
		if ( self::META_KEY === $meta_key ) {
			self::invalidate_admin_index();
		}
	}

	/** Invalidate after a relevant option was added. */
	public static function invalidate_admin_index_for_added_option( $option, $value ) {
		unset( $value );
		if ( self::is_index_input_option( $option ) ) {
			self::invalidate_admin_index();
		}
	}

	/** Invalidate after a relevant option was updated. */
	public static function invalidate_admin_index_for_updated_option( $option, $old_value, $value ) {
		unset( $old_value, $value );
		if ( self::is_index_input_option( $option ) ) {
			self::invalidate_admin_index();
		}
	}

	/** Invalidate after a relevant option was deleted. */
	public static function invalidate_admin_index_for_deleted_option( $option ) {
		if ( self::is_index_input_option( $option ) ) {
			self::invalidate_admin_index();
		}
	}

	/** Run the one rebuild scheduled for this request. */
	public static function rebuild_scheduled_index() {
		if ( ! self::$index_rebuild_scheduled ) {
			return;
		}
		self::$index_rebuild_scheduled = false;
		if ( class_exists( Plugin::class, false ) && ! Plugin::is_shared_megamenu_widgets_enabled() ) {
			return;
		}
		self::rebuild_admin_index();
	}

	/**
	 * Read the saved base-location selection.
	 *
	 * Null retains legacy all-location behavior. False is malformed storage and
	 * therefore fails closed at both frontend and admin-index consumers.
	 *
	 * @return string[]|null|false
	 */
	public static function get_location_selection() {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}

		$missing = new \stdClass();
		$value   = get_option( self::LOCATION_OPTION, $missing );
		if ( $missing === $value ) {
			return null;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}

		$locations = array();
		foreach ( $value as $location ) {
			if ( ! is_string( $location ) || '' === $location || 191 < strlen( $location ) ) {
				return false;
			}
			$locations[] = $location;
		}
		$locations = array_values( array_unique( $locations ) );
		sort( $locations, SORT_STRING );

		return $locations;
	}

	/** Determine whether one base theme location participates in sharing. */
	public static function is_location_selected( $location ) {
		if ( ! is_string( $location ) || '' === $location ) {
			return false;
		}

		$selection = self::get_location_selection();
		if ( null === $selection ) {
			return true;
		}

		return is_array( $selection ) && in_array( $location, $selection, true );
	}

	/** Return a deterministic selection value for the admin-index signature. */
	public static function get_location_signature_value() {
		$selection = self::get_location_selection();
		if ( null === $selection ) {
			return 'legacy-all';
		}
		if ( false === $selection ) {
			return 'malformed';
		}
		return $selection;
	}

	/**
	 * Return source-only location choices for the settings screen.
	 *
	 * This intentionally reads only each primary-language source menu. Target
	 * trees and metadata remain part of the explicit index build.
	 *
	 * @return array<int, array<string, mixed>>|false
	 */
	public static function get_admin_location_choices() {
		$environment = self::get_admin_environment();
		if ( false === $environment ) {
			return false;
		}

		$groups         = self::group_translated_locations( $environment['locations'] );
		$widget_records = self::get_mega_menu_widget_records();
		if ( false === $widget_records ) {
			return false;
		}

		$choices = array();
		foreach ( $groups as $group ) {
			$source_items = self::get_menu_items( $group['source'] );
			$metadata     = false === $source_items ? false : self::load_menu_metadata( $source_items );
			$source_scope = false === $metadata ? false : self::build_shared_source_scope( $source_items, $metadata );
			$available    = false !== $source_items && false !== $metadata && false !== $source_scope;
			$widgets      = array();

			if ( $available ) {
				$standard_widgets = self::collect_standard_widget_ids(
					$widget_records,
					$source_scope['standard_parent_ids']
				);
				$widgets = array_values( array_unique( array_merge( $source_scope['grid_widgets'], $standard_widgets ) ) );
			}

			$choices[] = array(
				'location'            => $group['location'],
				'source_menu_id'       => $group['source'],
				'target_count'         => count( $group['targets'] ),
				'source_widget_count'  => count( $widgets ),
				'available'            => $available,
				'recommended'          => $available && ! empty( $widgets ),
			);
		}

		usort(
			$choices,
			static function ( $left, $right ) {
				return strcmp( $left['location'], $right['location'] );
			}
		);

		return $choices;
	}

	/** Return the current raw base-location allowlist without target scans. */
	public static function get_admin_location_keys() {
		$environment = self::get_admin_environment();
		if ( false === $environment ) {
			return false;
		}

		$keys = array();
		foreach ( self::group_translated_locations( $environment['locations'] ) as $group ) {
			$keys[] = $group['location'];
		}
		sort( $keys, SORT_STRING );

		return array_values( array_unique( $keys ) );
	}

	/** Return a bounded status payload for the settings screen. */
	public static function get_admin_index_status() {
		$index = self::read_admin_index( true );
		if ( false === $index ) {
			return array(
				'status'              => 'unavailable',
				'default_language'    => '',
				'valid_pair_count'    => 0,
				'mismatch_pair_count' => 0,
				'source_widget_count' => 0,
				'hidden_widget_count' => 0,
				'pairs'               => array(),
			);
		}

		$status = 'unavailable' === $index['status']
			? 'unavailable'
			: ( ! empty( $index['_fresh'] ) ? 'fresh' : 'stale' );

		return array(
			'status'              => $status,
			'default_language'    => $index['default_language'],
			'valid_pair_count'    => $index['valid_pair_count'],
			'mismatch_pair_count' => $index['mismatch_pair_count'],
			'source_widget_count' => count( $index['source_widget_ids'] ),
			'hidden_widget_count' => count( $index['hidden_widget_ids'] ),
			'pairs'               => $index['pairs'],
		);
	}

	/** Build the index once when an enabled upgraded site has no fresh snapshot. */
	private static function ensure_admin_index() {
		if ( false !== self::read_admin_index( false ) ) {
			return true;
		}
		return self::rebuild_admin_index();
	}

	/** Discover and publish one complete management index snapshot. */
	private static function rebuild_admin_index() {
		if ( self::$index_building || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return false;
		}

		self::$index_building = true;
		try {
			$previous_index = self::read_admin_index( true );
			$token = self::current_index_token();
			if ( '' === $token ) {
				$token = self::replace_index_token();
			}

			$environment = self::get_admin_environment();
			if ( false === $environment ) {
				$index = self::unavailable_index( $token, 'dependencies_unavailable' );
			} else {
				$index = self::discover_admin_index( $environment, $token );
			}

			// An unavailable rebuild must never hide controls, but retaining the
			// last proven IDs still protects stored assignments from a partial
			// Widgets REST/form update while dependencies are temporarily absent.
			if ( 'unavailable' === $index['status'] && false !== $previous_index ) {
				$index['hidden_widget_ids'] = $previous_index['hidden_widget_ids'];
			}

			update_option( self::INDEX_OPTION, $index, false );
			self::$preserved_widget_ids = array_fill_keys( $index['hidden_widget_ids'], true );

			return 'fresh' === $index['status'] && false !== self::read_admin_index( false );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			return false;
		} finally {
			self::$index_building = false;
		}
	}

	/** Convert the existing strict discovery into a complete index snapshot. */
	private static function discover_admin_index( $environment, $token ) {
		$groups = self::group_translated_locations( $environment['locations'] );
		if ( ! $groups ) {
			return self::unavailable_index( $token, 'no_translated_locations', $environment );
		}

		$groups = array_values(
			array_filter(
				$groups,
				static function ( $group ) {
					return self::is_location_selected( $group['location'] );
				}
			)
		);
		if ( ! $groups ) {
			return self::complete_index( $token, $environment, array(), array(), array() );
		}

		$widget_records = self::get_mega_menu_widget_records();
		if ( false === $widget_records ) {
			return self::unavailable_index( $token, 'widget_data_unavailable', $environment );
		}

		$source_widget_ids        = array();
		$target_widget_ids        = array();
		$verified_target_menu_ids = array();
		$pairs                    = array();

		foreach ( $groups as $group ) {
			$source_items = self::get_menu_items( $group['source'] );
			$source_metadata = false === $source_items ? false : self::load_menu_metadata( $source_items );
			$source_scope = false === $source_metadata
				? false
				: self::build_shared_source_scope( $source_items, $source_metadata );

			if ( false === $source_items || false === $source_metadata || false === $source_scope ) {
				foreach ( $group['targets'] as $target ) {
					$pairs[] = self::index_pair( $group, $target, 'mismatch', 'source_unavailable' );
				}
				continue;
			}

			$source_standard_widgets = self::collect_standard_widget_ids(
				$widget_records,
				$source_scope['standard_parent_ids']
			);
			$source_widgets = array_merge( $source_scope['grid_widgets'], $source_standard_widgets );

			foreach ( $group['targets'] as $target ) {
				$target_menu_id = $target['menu_id'];
				$target_items   = self::get_menu_items( $target_menu_id );
				if ( false === $target_items ) {
					$pairs[] = self::index_pair( $group, $target, 'mismatch', 'target_unavailable' );
					continue;
				}

				$projection = self::build_menu_projection(
					$source_items,
					$target_items,
					$target['language'],
					$source_metadata
				);
				$target_meta = self::load_menu_metadata( $target_items );
				$target_shared_meta = false === $projection || false === $target_meta
					? false
					: array_intersect_key( $target_meta, array_fill_keys( $projection['target_shared_ids'], true ) );
				$target_grid_widgets = false === $target_shared_meta
					? false
					: self::validate_and_collect_grid_widgets( $target_shared_meta );

				if ( false === $projection || false === $target_grid_widgets ) {
					$pairs[] = self::index_pair( $group, $target, 'mismatch', 'identity_or_metadata' );
					continue;
				}

				$target_standard_widgets = self::collect_standard_widget_ids(
					$widget_records,
					array_values( $projection['standard_parent_map'] )
				);

				$source_widget_ids        = array_merge( $source_widget_ids, $source_widgets );
				$target_widget_ids        = array_merge( $target_widget_ids, $target_grid_widgets, $target_standard_widgets );
				$verified_target_menu_ids[] = $target_menu_id;
				$pairs[] = self::index_pair( $group, $target, 'valid', '' );
			}
		}

		$source_widget_ids        = array_fill_keys( array_values( array_unique( $source_widget_ids ) ), true );
		$target_widget_ids        = array_fill_keys( array_values( array_unique( $target_widget_ids ) ), true );
		$verified_target_menu_ids = array_fill_keys( array_map( 'intval', array_unique( $verified_target_menu_ids ) ), true );
		$hidden_widget_ids        = array();

		if ( $target_widget_ids ) {
			$usage = self::get_widget_usage( $widget_records );
			if ( false === $usage ) {
				return self::unavailable_index( $token, 'widget_usage_unavailable', $environment, $pairs );
			}

			foreach ( array_keys( $target_widget_ids ) as $widget_id ) {
				if ( isset( $source_widget_ids[ $widget_id ] ) || empty( $usage[ $widget_id ] ) ) {
					continue;
				}

				$only_verified_targets = true;
				foreach ( array_keys( $usage[ $widget_id ] ) as $menu_id ) {
					if ( ! isset( $verified_target_menu_ids[ $menu_id ] ) ) {
						$only_verified_targets = false;
						break;
					}
				}

				if ( $only_verified_targets ) {
					$hidden_widget_ids[] = $widget_id;
				}
			}
		}

		return self::complete_index(
			$token,
			$environment,
			$pairs,
			array_keys( $source_widget_ids ),
			$hidden_widget_ids
		);
	}

	/** Build one bounded per-language status row. */
	private static function index_pair( $group, $target, $status, $reason ) {
		return array(
			'location'       => $group['location'],
			'language'       => $target['language'],
			'source_menu_id' => $group['source'],
			'target_menu_id' => $target['menu_id'],
			'status'         => $status,
			'reason'         => $reason,
		);
	}

	/** Build a complete fresh index. */
	private static function complete_index( $token, $environment, $pairs, $source_widget_ids, $hidden_widget_ids ) {
		$valid_pairs = array_filter(
			$pairs,
			static function ( $pair ) {
				return is_array( $pair ) && 'valid' === ( $pair['status'] ?? '' );
			}
		);

		return array(
			'schema'              => self::INDEX_SCHEMA_VERSION,
			'token'               => $token,
			'environment'         => $environment['signature'],
			'status'              => 'fresh',
			'reason'              => '',
			'default_language'    => $environment['default_language'],
			'valid_pair_count'    => count( $valid_pairs ),
			'mismatch_pair_count' => count( $pairs ) - count( $valid_pairs ),
			'source_widget_ids'   => array_values( array_unique( $source_widget_ids ) ),
			'hidden_widget_ids'   => array_values( array_unique( $hidden_widget_ids ) ),
			'pairs'               => array_values( $pairs ),
			'built_at'            => time(),
		);
	}

	/** Build a complete but non-effective diagnostic snapshot. */
	private static function unavailable_index( $token, $reason, $environment = array(), $pairs = array() ) {
		return array(
			'schema'              => self::INDEX_SCHEMA_VERSION,
			'token'               => $token,
			'environment'         => is_array( $environment ) ? ( $environment['signature'] ?? '' ) : '',
			'status'              => 'unavailable',
			'reason'              => $reason,
			'default_language'    => is_array( $environment ) ? ( $environment['default_language'] ?? '' ) : '',
			'valid_pair_count'    => 0,
			'mismatch_pair_count' => count( $pairs ),
			'source_widget_ids'   => array(),
			'hidden_widget_ids'   => array(),
			'pairs'               => array_values( $pairs ),
			'built_at'            => time(),
		);
	}

	/** Read the cheap environment facts that determine index freshness. */
	private static function get_admin_environment() {
		if (
			! class_exists( 'Mega_Menu', false )
			|| ! function_exists( 'pll_default_language' )
			|| ! function_exists( 'get_nav_menu_locations' )
			|| ! function_exists( 'wp_get_nav_menus' )
			|| ! function_exists( 'wp_get_nav_menu_items' )
			|| ! function_exists( 'get_post_meta' )
			|| ! function_exists( 'get_option' )
		) {
			return false;
		}

		try {
			$default_language = pll_default_language( 'slug' );
			$locations        = get_nav_menu_locations();
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			return false;
		}

		$stylesheet = get_option( 'stylesheet', '' );
		if (
			! is_string( $default_language )
			|| '' === $default_language
			|| ! is_string( $stylesheet )
			|| '' === $stylesheet
			|| ! is_array( $locations )
		) {
			return false;
		}

		$normalized_locations = array();
		foreach ( $locations as $location => $menu_id ) {
			if ( ! is_string( $location ) ) {
				return false;
			}
			$normalized_locations[ $location ] = self::bare_positive_integer( $menu_id );
		}
		ksort( $normalized_locations );

		$theme_mods    = get_option( 'theme_mods_' . $stylesheet, array() );
		$raw_locations = is_array( $theme_mods ) && isset( $theme_mods['nav_menu_locations'] ) && is_array( $theme_mods['nav_menu_locations'] )
			? $theme_mods['nav_menu_locations']
			: array();
		ksort( $raw_locations );

		return array(
			'default_language' => $default_language,
			'locations'        => $normalized_locations,
			'signature'        => hash(
				'sha256',
				serialize(
					array(
						'schema'           => self::INDEX_SCHEMA_VERSION,
						'stylesheet'       => $stylesheet,
						'default_language' => $default_language,
						'locations'        => $normalized_locations,
						'raw_locations'    => $raw_locations,
						'selected_locations' => self::get_location_signature_value(),
					)
				)
			),
		);
	}

	/** Read and strictly validate the stored index. */
	private static function read_admin_index( $allow_stale ) {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}

		$index = get_option( self::INDEX_OPTION, false );
		if (
			! is_array( $index )
			|| self::INDEX_SCHEMA_VERSION !== ( $index['schema'] ?? null )
			|| ! is_string( $index['token'] ?? null )
			|| '' === $index['token']
			|| ! is_string( $index['environment'] ?? null )
			|| ! in_array( $index['status'] ?? null, array( 'fresh', 'unavailable' ), true )
			|| ! is_string( $index['default_language'] ?? null )
			|| ! is_int( $index['valid_pair_count'] ?? null )
			|| ! is_int( $index['mismatch_pair_count'] ?? null )
			|| ! is_array( $index['source_widget_ids'] ?? null )
			|| ! is_array( $index['hidden_widget_ids'] ?? null )
			|| ! is_array( $index['pairs'] ?? null )
		) {
			return false;
		}

		$source_widget_ids = self::normalize_widget_id_list( $index['source_widget_ids'] );
		$hidden_widget_ids = self::normalize_widget_id_list( $index['hidden_widget_ids'] );
		$pairs             = self::normalize_index_pairs( $index['pairs'] );
		if ( false === $source_widget_ids || false === $hidden_widget_ids || false === $pairs ) {
			return false;
		}

		$environment = self::get_admin_environment();
		$fresh       = 'fresh' === $index['status']
			&& is_array( $environment )
			&& hash_equals( self::current_index_token(), $index['token'] )
			&& hash_equals( $environment['signature'], $index['environment'] );

		if ( ! $allow_stale && ! $fresh ) {
			return false;
		}

		$index['source_widget_ids'] = $source_widget_ids;
		$index['hidden_widget_ids'] = $hidden_widget_ids;
		$index['pairs']             = $pairs;
		$index['_fresh']            = $fresh;

		return $index;
	}

	/** Normalize a stored list of widget IDs without inventing values. */
	private static function normalize_widget_id_list( $widget_ids ) {
		$normalized = array();
		foreach ( $widget_ids as $widget_id ) {
			if ( ! is_string( $widget_id ) || '' === $widget_id || 191 < strlen( $widget_id ) ) {
				return false;
			}
			$normalized[] = $widget_id;
		}
		return array_values( array_unique( $normalized ) );
	}

	/** Normalize bounded per-pair diagnostics before admin output. */
	private static function normalize_index_pairs( $pairs ) {
		$normalized = array();
		foreach ( $pairs as $pair ) {
			if (
				! is_array( $pair )
				|| ! is_string( $pair['location'] ?? null )
				|| ! is_string( $pair['language'] ?? null )
				|| ! in_array( $pair['status'] ?? null, array( 'valid', 'mismatch' ), true )
				|| ! is_string( $pair['reason'] ?? null )
			) {
				return false;
			}
			$source_menu_id = self::bare_positive_integer( $pair['source_menu_id'] ?? 0 );
			$target_menu_id = self::bare_positive_integer( $pair['target_menu_id'] ?? 0 );
			if ( 0 === $source_menu_id || 0 === $target_menu_id ) {
				return false;
			}
			$normalized[] = array(
				'location'       => substr( $pair['location'], 0, 191 ),
				'language'       => substr( $pair['language'], 0, 32 ),
				'source_menu_id' => $source_menu_id,
				'target_menu_id' => $target_menu_id,
				'status'         => $pair['status'],
				'reason'         => substr( $pair['reason'], 0, 64 ),
			);
		}
		return $normalized;
	}

	/** Return the current invalidation token. */
	private static function current_index_token() {
		$token = function_exists( 'get_option' ) ? get_option( self::INDEX_TOKEN_OPTION, '' ) : '';
		return is_string( $token ) ? $token : '';
	}

	/** Replace and return the invalidation token without touching source data. */
	private static function replace_index_token() {
		$token = function_exists( 'wp_generate_uuid4' )
			? wp_generate_uuid4()
			: hash( 'sha256', uniqid( 'mimmm-index-', true ) );

		if ( function_exists( 'update_option' ) ) {
			update_option( self::INDEX_TOKEN_OPTION, $token, false );
		}
		return $token;
	}

	/** Add one shutdown rebuild callback for this request. */
	private static function schedule_index_rebuild() {
		if ( self::$index_rebuild_scheduled || ! function_exists( 'add_action' ) ) {
			return;
		}
		self::$index_rebuild_scheduled = true;
		add_action( 'shutdown', array( __CLASS__, 'rebuild_scheduled_index' ), PHP_INT_MAX, 0 );
	}

	/** Determine whether an option participates in the management index. */
	private static function is_index_input_option( $option ) {
		if ( ! is_string( $option ) || in_array( $option, array( self::INDEX_OPTION, self::INDEX_TOKEN_OPTION ), true ) ) {
			return false;
		}
		return 'sidebars_widgets' === $option
			|| 0 === strpos( $option, 'widget_' )
			|| 0 === strpos( $option, 'theme_mods_' );
	}
	/**
	 * Hide only proven translated duplicate widgets from the widgets.php view.
	 *
	 * @param mixed $sidebars Sidebar-to-widget map.
	 * @return mixed
	 */
	public static function filter_sidebar_widgets( $sidebars ) {
		if (
			! is_array( $sidebars )
			|| ! isset( $sidebars[ self::SIDEBAR_ID ] )
			|| ! is_array( $sidebars[ self::SIDEBAR_ID ] )
			|| ! self::$hidden_widget_ids
		) {
			return $sidebars;
		}

		$sidebars[ self::SIDEBAR_ID ] = array_values(
			array_filter(
				$sidebars[ self::SIDEBAR_ID ],
				static function ( $widget_id ) {
					return ! is_string( $widget_id ) || ! isset( self::$hidden_widget_ids[ $widget_id ] );
				}
			)
		);

		return $sidebars;
	}

	/**
	 * Preserve hidden assignments if WordPress updates sidebars_widgets.
	 *
	 * @param mixed  $new_value Proposed option value.
	 * @param mixed  $old_value Stored option value.
	 * @param string $option    Option name.
	 * @return mixed
	 */
	public static function preserve_hidden_sidebar_widgets( $new_value, $old_value, $option = 'sidebars_widgets' ) {
		if ( 'sidebars_widgets' === $option && ! self::$preserved_widget_ids ) {
			$index = self::read_admin_index( true );
			if ( false !== $index ) {
				self::$preserved_widget_ids = array_fill_keys( $index['hidden_widget_ids'], true );
			}
		}

		if (
			'sidebars_widgets' !== $option
			|| ! is_array( $new_value )
			|| ! is_array( $old_value )
			|| ! isset( $old_value[ self::SIDEBAR_ID ] )
			|| ! is_array( $old_value[ self::SIDEBAR_ID ] )
			|| ! self::$preserved_widget_ids
		) {
			return $new_value;
		}

		if ( ! isset( $new_value[ self::SIDEBAR_ID ] ) || ! is_array( $new_value[ self::SIDEBAR_ID ] ) ) {
			$new_value[ self::SIDEBAR_ID ] = array();
		}

		foreach ( $old_value[ self::SIDEBAR_ID ] as $widget_id ) {
			if (
				is_string( $widget_id )
				&& isset( self::$preserved_widget_ids[ $widget_id ] )
				&& ! in_array( $widget_id, $new_value[ self::SIDEBAR_ID ], true )
			) {
				$new_value[ self::SIDEBAR_ID ][] = $widget_id;
			}
		}

		return $new_value;
	}

	/** Resolve a positive menu ID from a wp_nav_menu argument. */
	private static function menu_id_from_argument( $menu ) {
		if ( is_object( $menu ) && isset( $menu->term_id ) ) {
			$menu = $menu->term_id;
		}

		return self::bare_positive_integer( $menu );
	}

	/** Resolve the primary-language menu from the unfiltered theme-mod option. */
	private static function get_primary_menu_id( $location ) {
		if ( '' === $location || ! function_exists( 'get_option' ) ) {
			return 0;
		}

		$stylesheet = get_option( 'stylesheet', '' );
		if ( ! is_string( $stylesheet ) || '' === $stylesheet ) {
			return 0;
		}

		$theme_mods = get_option( 'theme_mods_' . $stylesheet, array() );
		if (
			! is_array( $theme_mods )
			|| ! isset( $theme_mods['nav_menu_locations'] )
			|| ! is_array( $theme_mods['nav_menu_locations'] )
			|| ! array_key_exists( $location, $theme_mods['nav_menu_locations'] )
		) {
			return 0;
		}

		return self::bare_positive_integer( $theme_mods['nav_menu_locations'][ $location ] );
	}

	/**
	 * Build one identity-proven metadata projection for shared Mega Menu roots.
	 *
	 * @param mixed      $source_items    Primary-language items.
	 * @param mixed      $target_items    Current-language items.
	 * @param string     $target_language Current Polylang language slug.
	 * @param array|null $source_metadata Optional already-loaded source metadata.
	 * @return array{metadata: array<int, array<string, mixed>>, source_widgets: string[], standard_parent_map: array<int, int>, target_shared_ids: int[]}|false
	 */
	private static function build_menu_projection( $source_items, $target_items, $target_language, $source_metadata = null ) {
		if ( ! is_string( $target_language ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,32}$/D', $target_language ) ) {
			return false;
		}

		if ( null === $source_metadata ) {
			$source_metadata = self::load_menu_metadata( $source_items );
		}
		if ( ! is_array( $source_metadata ) ) {
			return false;
		}

		$source_scope = self::build_shared_source_scope( $source_items, $source_metadata );
		if ( false === $source_scope ) {
			return false;
		}

		$mapping = self::map_shared_menu_subtrees( $source_scope, $target_items, $target_language );
		if ( false === $mapping ) {
			return false;
		}

		$metadata = array();
		$standard_parent_map = array();
		foreach ( $mapping['source_to_target'] as $source_id => $target_id ) {
			$source_meta = $source_scope['metadata'][ $source_id ] ?? array();
			$transformed = self::transform_metadata( $source_meta, $mapping['source_to_target'] );
			if ( false === $transformed ) {
				return false;
			}
			$metadata[ $target_id ] = $transformed;
			if ( in_array( $source_id, $source_scope['standard_parent_ids'], true ) ) {
				$standard_parent_map[ $source_id ] = $target_id;
			}
		}

		return array(
			'metadata'            => $metadata,
			'source_widgets'      => $source_scope['grid_widgets'],
			'standard_parent_map' => $standard_parent_map,
			'target_shared_ids'   => array_values( $mapping['source_to_target'] ),
		);
	}

	/** Build the exact source item scope owned by active Standard/Grid roots. */
	private static function build_shared_source_scope( $source_items, $source_metadata ) {
		$index = self::index_menu_items( $source_items );
		if ( false === $index || ! is_array( $source_metadata ) ) {
			return false;
		}

		$roots = array();
		foreach ( $source_metadata as $item_id => $meta ) {
			$item_id = self::bare_positive_integer( $item_id );
			if ( 0 === $item_id || ! is_array( $meta ) ) {
				return false;
			}

			$type = isset( $meta['type'] ) && is_string( $meta['type'] ) ? $meta['type'] : '';
			if ( 'grid' === $type && ! array_key_exists( 'grid', $meta ) ) {
				return false;
			}
			if ( 'megamenu' === $type || array_key_exists( 'grid', $meta ) ) {
				if ( ! isset( $index['items'][ $item_id ] ) || 0 !== $index['parents'][ $item_id ] ) {
					return false;
				}
				$roots[] = $item_id;
			}
		}

		$required    = array();
		$root_scopes = array();
		foreach ( array_values( array_unique( $roots ) ) as $root_id ) {
			$scope = self::collect_subtree_ids( $root_id, $index );
			if ( false === $scope ) {
				return false;
			}
			$root_scopes[ $root_id ] = $scope;
			foreach ( $scope as $item_id ) {
				$required[ $item_id ] = true;
			}

			$root_meta = $source_metadata[ $root_id ] ?? array();
			if ( isset( $root_meta['grid'] ) ) {
				$references = self::collect_grid_menu_item_ids( $root_meta['grid'] );
				if ( false === $references ) {
					return false;
				}
				$scope_lookup = array_fill_keys( $scope, true );
				foreach ( $references as $reference ) {
					if ( ! isset( $scope_lookup[ $reference ] ) ) {
						return false;
					}
				}
			}
		}

		$metadata = array_intersect_key( $source_metadata, $required );
		$grid_widgets = self::validate_and_collect_grid_widgets( $metadata );
		if ( false === $grid_widgets ) {
			return false;
		}

		$standard_parent_ids = array();
		foreach ( array_keys( $root_scopes ) as $root_id ) {
			if ( 'megamenu' === ( $source_metadata[ $root_id ]['type'] ?? '' ) ) {
				$standard_parent_ids[] = $root_id;
			}
		}

		return array(
			'index'               => $index,
			'root_scopes'         => $root_scopes,
			'required_ids'        => array_map( 'intval', array_keys( $required ) ),
			'metadata'            => $metadata,
			'grid_widgets'        => $grid_widgets,
			'standard_parent_ids' => $standard_parent_ids,
		);
	}

	/** Index menu items without making sibling order an identity authority. */
	private static function index_menu_items( $items ) {
		if ( ! is_array( $items ) ) {
			return false;
		}

		$indexed  = array();
		$parents  = array();
		$children = array();
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				return false;
			}
			$item_id = self::bare_positive_integer( $item->ID ?? 0 );
			if ( 0 === $item_id || isset( $indexed[ $item_id ] ) ) {
				return false;
			}

			$raw_parent = $item->menu_item_parent ?? 0;
			$parent_id  = in_array( $raw_parent, array( 0, '0' ), true )
				? 0
				: self::bare_positive_integer( $raw_parent );
			if ( 0 !== $raw_parent && '0' !== $raw_parent && 0 === $parent_id ) {
				return false;
			}

			$indexed[ $item_id ]    = $item;
			$parents[ $item_id ]    = $parent_id;
			$children[ $parent_id ][] = $item_id;
		}

		return array(
			'items'    => $indexed,
			'parents'  => $parents,
			'children' => $children,
		);
	}

	/** Return one complete descendant scope, including its root. */
	private static function collect_subtree_ids( $root_id, $index ) {
		if ( ! isset( $index['items'][ $root_id ] ) ) {
			return false;
		}

		$queue   = array( $root_id );
		$visited = array();
		while ( $queue ) {
			$item_id = array_shift( $queue );
			if ( isset( $visited[ $item_id ] ) ) {
				return false;
			}
			$visited[ $item_id ] = true;
			foreach ( $index['children'][ $item_id ] ?? array() as $child_id ) {
				$queue[] = $child_id;
			}
		}

		return array_map( 'intval', array_keys( $visited ) );
	}

	/** Map every required source item by proven content identity or manual key. */
	private static function map_shared_menu_subtrees( $source_scope, $target_items, $target_language ) {
		$target_index = self::index_menu_items( $target_items );
		if ( false === $target_index ) {
			return false;
		}
		if ( ! $source_scope['required_ids'] ) {
			return array( 'source_to_target' => array(), 'target_to_source' => array() );
		}

		$source_keys = array();
		foreach ( $source_scope['required_ids'] as $source_id ) {
			$key = self::manual_item_key( $source_scope['index']['items'][ $source_id ] );
			if ( false === $key || ( null !== $key && isset( $source_keys[ $key ] ) ) ) {
				return false;
			}
			if ( null !== $key ) {
				$source_keys[ $key ] = $source_id;
			}
		}

		$source_to_target = array();
		$target_to_source = array();
		foreach ( $source_scope['root_scopes'] as $source_root => $source_ids ) {
			$top_level_targets = array();
			foreach ( $target_index['items'] as $target_id => $target_item ) {
				if ( 0 === $target_index['parents'][ $target_id ] ) {
					$top_level_targets[ $target_id ] = $target_item;
				}
			}

			$target_root = self::match_source_item(
				$source_scope['index']['items'][ $source_root ],
				$top_level_targets,
				$target_language
			);
			if ( false === $target_root || isset( $target_to_source[ $target_root ] ) ) {
				return false;
			}

			$target_scope = self::collect_subtree_ids( $target_root, $target_index );
			if ( false === $target_scope || count( $source_ids ) !== count( $target_scope ) ) {
				return false;
			}
			$target_candidates = array_intersect_key(
				$target_index['items'],
				array_fill_keys( $target_scope, true )
			);

			foreach ( $source_ids as $source_id ) {
				$target_id = $source_root === $source_id
					? $target_root
					: self::match_source_item(
						$source_scope['index']['items'][ $source_id ],
						$target_candidates,
						$target_language
					);
				if ( false === $target_id || isset( $target_to_source[ $target_id ] ) ) {
					return false;
				}
				$source_to_target[ $source_id ] = $target_id;
				$target_to_source[ $target_id ] = $source_id;
			}
		}

		foreach ( $source_to_target as $source_id => $target_id ) {
			$source_parent = $source_scope['index']['parents'][ $source_id ];
			$target_parent = $target_index['parents'][ $target_id ];
			$expected_parent = 0 === $source_parent
				? 0
				: ( $source_to_target[ $source_parent ] ?? -1 );
			if ( $target_parent !== $expected_parent ) {
				return false;
			}
		}

		foreach ( $source_scope['root_scopes'] as $source_root => $source_ids ) {
			$target_root  = $source_to_target[ $source_root ] ?? 0;
			$target_scope = self::collect_subtree_ids( $target_root, $target_index );
			if ( false === $target_scope ) {
				return false;
			}
			$expected = array();
			foreach ( $source_ids as $source_id ) {
				if ( ! isset( $source_to_target[ $source_id ] ) ) {
					return false;
				}
				$expected[] = $source_to_target[ $source_id ];
			}
			sort( $expected, SORT_NUMERIC );
			sort( $target_scope, SORT_NUMERIC );
			if ( $expected !== $target_scope ) {
				return false;
			}
		}

		return compact( 'source_to_target', 'target_to_source' );
	}

	/** Match one source item within a caller-defined candidate scope. */
	private static function match_source_item( $source_item, $target_items, $target_language ) {
		$source_key = self::manual_item_key( $source_item );
		$identity   = self::source_item_identity( $source_item, $target_language );
		if ( false === $source_key || false === $identity || ! is_array( $target_items ) ) {
			return false;
		}

		$candidates = array();
		foreach ( $target_items as $target_id => $target_item ) {
			if ( ! self::items_have_matching_kind( $source_item, $target_item ) ) {
				continue;
			}

			if ( 'object' === $identity['mode'] ) {
				if ( $identity['object_id'] !== self::bare_positive_integer( $target_item->object_id ?? 0 ) ) {
					continue;
				}
				$target_key = self::manual_item_key( $target_item );
				if ( false === $target_key ) {
					return false;
				}
				$candidates[ $target_id ] = $target_key;
				continue;
			}

			$target_key = self::manual_item_key( $target_item );
			if ( false !== $target_key && null !== $source_key && $source_key === $target_key ) {
				$candidates[ $target_id ] = $target_key;
			}
		}

		if ( 1 < count( $candidates ) ) {
			if ( null === $source_key ) {
				return false;
			}
			$candidates = array_filter(
				$candidates,
				static function ( $candidate_key ) use ( $source_key ) {
					return $candidate_key === $source_key;
				}
			);
		}

		return 1 === count( $candidates ) ? (int) array_key_first( $candidates ) : false;
	}

	/** Resolve the target object identity for one source item. */
	private static function source_item_identity( $source_item, $target_language ) {
		$type      = isset( $source_item->type ) && is_string( $source_item->type ) ? $source_item->type : '';
		$object    = isset( $source_item->object ) && is_string( $source_item->object ) ? $source_item->object : '';
		$object_id = self::bare_positive_integer( $source_item->object_id ?? 0 );

		if ( 'post_type' === $type ) {
			if ( 0 === $object_id || ! function_exists( 'pll_is_translated_post_type' ) || ! function_exists( 'pll_get_post' ) ) {
				return false;
			}
			try {
				$translated = pll_is_translated_post_type( $object );
				$target_id  = $translated ? pll_get_post( $object_id, $target_language ) : $object_id;
			} catch ( \Throwable $throwable ) {
				return false;
			}
			$target_id = self::bare_positive_integer( $target_id );
			return 0 < $target_id ? array( 'mode' => 'object', 'object_id' => $target_id ) : false;
		}

		if ( 'taxonomy' === $type ) {
			if ( 0 === $object_id || ! function_exists( 'pll_is_translated_taxonomy' ) || ! function_exists( 'pll_get_term' ) ) {
				return false;
			}
			try {
				$translated = pll_is_translated_taxonomy( $object );
				$target_id  = $translated ? pll_get_term( $object_id, $target_language ) : $object_id;
			} catch ( \Throwable $throwable ) {
				return false;
			}
			$target_id = self::bare_positive_integer( $target_id );
			return 0 < $target_id ? array( 'mode' => 'object', 'object_id' => $target_id ) : false;
		}

		return null === self::manual_item_key( $source_item )
			? false
			: array( 'mode' => 'manual', 'object_id' => 0 );
	}

	/** Read one strictly formatted, stored custom CSS identity class. */
	private static function manual_item_key( $item ) {
		if ( ! isset( $item->classes ) ) {
			return null;
		}
		if ( ! is_array( $item->classes ) ) {
			return false;
		}

		$key = null;
		foreach ( $item->classes as $class_name ) {
			if ( ! is_string( $class_name ) ) {
				return false;
			}
			if ( 0 !== strpos( $class_name, self::MANUAL_KEY_PREFIX ) ) {
				continue;
			}
			if ( 1 !== preg_match( '/^mimmm-map--[a-z0-9](?:[a-z0-9_-]{0,62})$/D', $class_name ) || null !== $key ) {
				return false;
			}
			$key = $class_name;
		}

		return $key;
	}

	/** Confirm paired items represent the same WordPress item kind. */
	private static function items_have_matching_kind( $source, $target ) {
		foreach ( array( 'type', 'object' ) as $property ) {
			$source_value = isset( $source->{$property} ) && is_scalar( $source->{$property} ) ? (string) $source->{$property} : '';
			$target_value = isset( $target->{$property} ) && is_scalar( $target->{$property} ) ? (string) $target->{$property} : '';
			if ( '' === $source_value || $source_value !== $target_value ) {
				return false;
			}
		}

		return true;
	}

	/** Load raw Max Mega Menu metadata for every real item in a menu. */
	private static function load_menu_metadata( $items ) {
		$metadata = array();

		foreach ( $items as $item ) {
			$item_id = is_object( $item ) && isset( $item->ID )
				? self::bare_positive_integer( $item->ID )
				: 0;
			if ( 0 === $item_id ) {
				continue;
			}

			try {
				$value = get_post_meta( $item_id, self::META_KEY, true );
			} catch ( \Throwable $throwable ) {
				return false;
			}

			if ( '' === $value || null === $value || false === $value ) {
				$value = array();
			}
			if ( ! is_array( $value ) ) {
				return false;
			}

			$metadata[ $item_id ] = $value;
		}

		return $metadata;
	}

	/** Validate supported menu layouts and return every active Grid widget ID. */
	private static function validate_and_collect_grid_widgets( $metadata ) {
		$widgets = array();

		foreach ( $metadata as $meta ) {
			if ( ! is_array( $meta ) ) {
				return false;
			}

			$type = isset( $meta['type'] ) && is_string( $meta['type'] ) ? $meta['type'] : '';
			if ( ! in_array( $type, array( '', 'flyout', 'grid', 'tabbed', 'megamenu' ), true ) ) {
				return false;
			}

			if ( 'grid' === $type && ( ! isset( $meta['grid'] ) || ! is_array( $meta['grid'] ) ) ) {
				return false;
			}

			if ( 'megamenu' !== $type && isset( $meta['grid'] ) ) {
				$grid_widgets = self::collect_grid_widget_ids( $meta['grid'] );
				if ( false === $grid_widgets ) {
					return false;
				}
				$widgets = array_merge( $widgets, $grid_widgets );
			}
		}

		return array_values( array_unique( $widgets ) );
	}

	/** Parse widget IDs from the exact Max Mega Menu Grid grammar. */
	private static function collect_grid_widget_ids( $grid ) {
		if ( ! is_array( $grid ) ) {
			return false;
		}

		$widgets = array();
		foreach ( $grid as $row ) {
			if ( ! is_array( $row ) || ( isset( $row['columns'] ) && ! is_array( $row['columns'] ) ) ) {
				return false;
			}
			foreach ( $row['columns'] ?? array() as $column ) {
				if ( ! is_array( $column ) || ( isset( $column['items'] ) && ! is_array( $column['items'] ) ) ) {
					return false;
				}
				foreach ( $column['items'] ?? array() as $item ) {
					if ( ! is_array( $item ) || ! isset( $item['type'], $item['id'] ) || ! is_string( $item['type'] ) ) {
						return false;
					}
					if ( 'widget' === $item['type'] ) {
						if ( ! is_string( $item['id'] ) || '' === $item['id'] ) {
							return false;
						}
						$widgets[] = $item['id'];
					} elseif ( 'item' === $item['type'] ) {
						if ( 0 === self::bare_positive_integer( $item['id'] ) ) {
							return false;
						}
					} else {
						return false;
					}
				}
			}
		}

		return $widgets;
	}

	/** Parse menu-item IDs from the exact Max Mega Menu Grid grammar. */
	private static function collect_grid_menu_item_ids( $grid ) {
		if ( ! is_array( $grid ) ) {
			return false;
		}

		$item_ids = array();
		foreach ( $grid as $row ) {
			if ( ! is_array( $row ) || ( isset( $row['columns'] ) && ! is_array( $row['columns'] ) ) ) {
				return false;
			}
			foreach ( $row['columns'] ?? array() as $column ) {
				if ( ! is_array( $column ) || ( isset( $column['items'] ) && ! is_array( $column['items'] ) ) ) {
					return false;
				}
				foreach ( $column['items'] ?? array() as $item ) {
					if ( ! is_array( $item ) || ! isset( $item['type'], $item['id'] ) || ! is_string( $item['type'] ) ) {
						return false;
					}
					if ( 'item' === $item['type'] ) {
						$item_id = self::bare_positive_integer( $item['id'] );
						if ( 0 === $item_id ) {
							return false;
						}
						$item_ids[] = $item_id;
					} elseif ( 'widget' === $item['type'] ) {
						if ( ! is_string( $item['id'] ) || '' === $item['id'] ) {
							return false;
						}
					} else {
						return false;
					}
				}
			}
		}

		return array_values( array_unique( $item_ids ) );
	}

	/** Transform source metadata to the target menu-item identity map. */
	private static function transform_metadata( $metadata, $source_to_target ) {
		if ( ! is_array( $metadata ) ) {
			return false;
		}

		if ( isset( $metadata['mega_menu_order'] ) ) {
			if ( ! is_array( $metadata['mega_menu_order'] ) ) {
				return false;
			}
			$order = array();
			foreach ( $metadata['mega_menu_order'] as $parent_id => $position ) {
				$source_parent_id = self::bare_positive_integer( $parent_id );
				if ( 0 === $source_parent_id || ! isset( $source_to_target[ $source_parent_id ] ) ) {
					return false;
				}
				$order[ $source_to_target[ $source_parent_id ] ] = $position;
			}
			$metadata['mega_menu_order'] = $order;
		}

		if ( 'megamenu' === ( $metadata['type'] ?? '' ) || ! isset( $metadata['grid'] ) ) {
			return $metadata;
		}

		$grid = $metadata['grid'];
		if ( ! is_array( $grid ) ) {
			return false;
		}

		foreach ( $grid as $row_index => $row ) {
			if ( ! is_array( $row ) || ( isset( $row['columns'] ) && ! is_array( $row['columns'] ) ) ) {
				return false;
			}
			foreach ( $row['columns'] ?? array() as $column_index => $column ) {
				if ( ! is_array( $column ) || ( isset( $column['items'] ) && ! is_array( $column['items'] ) ) ) {
					return false;
				}
				foreach ( $column['items'] ?? array() as $item_index => $item ) {
					if ( ! is_array( $item ) || ! isset( $item['type'], $item['id'] ) ) {
						return false;
					}
					if ( 'item' === $item['type'] ) {
						$source_item_id = self::bare_positive_integer( $item['id'] );
						if ( 0 === $source_item_id || ! isset( $source_to_target[ $source_item_id ] ) ) {
							return false;
						}
						$grid[ $row_index ]['columns'][ $column_index ]['items'][ $item_index ]['id'] = $source_to_target[ $source_item_id ];
					} elseif ( 'widget' !== $item['type'] ) {
						return false;
					}
				}
			}
		}

		$metadata['grid'] = $grid;
		return $metadata;
	}

	/**
	 * Build request-local Standard Layout widget option entries.
	 *
	 * @param array<int, int> $standard_parent_map Source-to-target parent IDs.
	 * @return array<string, array<int, array<string, mixed>>>|false
	 */
	private static function build_runtime_widget_option_projection( $standard_parent_map ) {
		if ( ! is_array( $standard_parent_map ) ) {
			return false;
		}
		if ( ! $standard_parent_map ) {
			return array();
		}

		$records = self::get_mega_menu_widget_records();
		if ( false === $records ) {
			return false;
		}

		$projection        = array();
		$source_widget_ids = array();
		$target_parent_ids = array_fill_keys( array_values( $standard_parent_map ), true );

		foreach ( $records as $widget_id => $record ) {
			$settings = $record['settings'];
			$parent_id = self::bare_positive_integer( $settings['mega_menu_parent_menu_id'] ?? 0 );

			if (
				0 < $parent_id
				&& ! isset( $settings['mega_menu_is_grid_widget'] )
				&& isset( $standard_parent_map[ $parent_id ] )
			) {
				$settings = self::transform_standard_widget_settings(
					$settings,
					$parent_id,
					$standard_parent_map[ $parent_id ]
				);
				if ( false === $settings ) {
					return false;
				}

				$projection[ $record['option_name'] ][ $record['number'] ] = $settings;
				$source_widget_ids[ $widget_id ] = true;
			}
		}

		foreach ( $records as $widget_id => $record ) {
			if ( isset( $source_widget_ids[ $widget_id ] ) ) {
				continue;
			}

			$settings  = $record['settings'];
			$parent_id = self::bare_positive_integer( $settings['mega_menu_parent_menu_id'] ?? 0 );
			if ( 0 < $parent_id && isset( $target_parent_ids[ $parent_id ] ) ) {
				$settings['mega_menu_is_grid_widget'] = '1';
				$projection[ $record['option_name'] ][ $record['number'] ] = $settings;
			}
		}

		return $projection;
	}

	/** Rewrite one Standard widget's parent and parent-keyed order. */
	private static function transform_standard_widget_settings( $settings, $source_parent_id, $target_parent_id ) {
		if ( ! is_array( $settings ) || 0 === self::bare_positive_integer( $target_parent_id ) ) {
			return false;
		}

		$settings['mega_menu_parent_menu_id'] = $target_parent_id;

		if ( isset( $settings['mega_menu_order'] ) ) {
			if ( ! is_array( $settings['mega_menu_order'] ) || ! array_key_exists( $source_parent_id, $settings['mega_menu_order'] ) ) {
				return false;
			}

			$order = $settings['mega_menu_order'];
			$position = $order[ $source_parent_id ];
			unset( $order[ $source_parent_id ] );
			$order[ $target_parent_id ] = $position;
			$settings['mega_menu_order'] = $order;
		}

		return $settings;
	}

	/**
	 * Read every valid widget assigned to Max Mega Menu's internal sidebar.
	 *
	 * @return array<string, array{option_name: string, number: int, settings: array<string, mixed>}>|false
	 */
	private static function get_mega_menu_widget_records() {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}

		$sidebars = get_option( 'sidebars_widgets', array() );
		if ( ! is_array( $sidebars ) ) {
			return false;
		}
		if ( ! isset( $sidebars[ self::SIDEBAR_ID ] ) ) {
			return array();
		}
		if ( ! is_array( $sidebars[ self::SIDEBAR_ID ] ) ) {
			return false;
		}

		$records = array();
		foreach ( $sidebars[ self::SIDEBAR_ID ] as $widget_id ) {
			$descriptor = self::widget_option_descriptor( $widget_id );
			if ( false === $descriptor ) {
				continue;
			}

			$options = get_option( $descriptor['option_name'], array() );
			if (
				! is_array( $options )
				|| ! isset( $options[ $descriptor['number'] ] )
				|| ! is_array( $options[ $descriptor['number'] ] )
			) {
				continue;
			}

			$records[ $widget_id ] = array(
				'option_name' => $descriptor['option_name'],
				'number'      => $descriptor['number'],
				'settings'    => $options[ $descriptor['number'] ],
			);
		}

		return $records;
	}

	/** Resolve a widget ID into its WordPress option name and instance number. */
	private static function widget_option_descriptor( $widget_id ) {
		if ( ! is_string( $widget_id ) || 1 !== preg_match( '/^(.+)-([0-9]+)$/D', $widget_id, $matches ) ) {
			return false;
		}

		$number = (int) $matches[2];
		if ( '' === $matches[1] || 0 > $number ) {
			return false;
		}

		return array(
			'option_name' => 'widget_' . $matches[1],
			'number'      => $number,
		);
	}

	/** Collect Standard widget IDs bound to the supplied parent menu items. */
	private static function collect_standard_widget_ids( $records, $parent_ids ) {
		$parents = array_fill_keys( array_map( 'intval', $parent_ids ), true );
		$widgets = array();

		foreach ( $records as $widget_id => $record ) {
			$settings  = $record['settings'];
			$parent_id = self::bare_positive_integer( $settings['mega_menu_parent_menu_id'] ?? 0 );
			if ( 0 < $parent_id && isset( $parents[ $parent_id ] ) && ! isset( $settings['mega_menu_is_grid_widget'] ) ) {
				$widgets[] = $widget_id;
			}
		}

		return $widgets;
	}

	/** Group Polylang's temporary translated locations by their base location. */
	private static function group_translated_locations( $locations ) {
		$sources = array();
		$targets = array();

		foreach ( $locations as $location => $menu_id ) {
			if ( ! is_string( $location ) ) {
				continue;
			}
			$menu_id = self::bare_positive_integer( $menu_id );
			if ( 0 === $menu_id ) {
				continue;
			}

			$separator_position = strpos( $location, self::LOCATION_SEPARATOR );
			if ( false === $separator_position ) {
				$sources[ $location ] = $menu_id;
			} else {
				$base     = substr( $location, 0, $separator_position );
				$language = substr( $location, $separator_position + strlen( self::LOCATION_SEPARATOR ) );
				if ( '' !== $base && '' !== $language ) {
					$targets[ $base ][ $menu_id ] = array(
						'menu_id'  => $menu_id,
						'language' => substr( $language, 0, 32 ),
					);
				}
			}
		}

		$groups = array();
		foreach ( $targets as $base => $target_menus ) {
			if ( ! isset( $sources[ $base ] ) ) {
				continue;
			}
			unset( $target_menus[ $sources[ $base ] ] );
			if ( $target_menus ) {
				$groups[] = array(
					'location' => $base,
					'source'  => $sources[ $base ],
					'targets' => array_values( $target_menus ),
				);
			}
		}

		return $groups;
	}

	/** Safely obtain one menu's items. */
	private static function get_menu_items( $menu_id ) {
		try {
			$items = wp_get_nav_menu_items(
				$menu_id,
				array( 'update_post_term_cache' => false )
			);
		} catch ( \Throwable $throwable ) {
			return false;
		}

		return is_array( $items ) && $items ? $items : false;
	}


	/**
	 * Collect Grid widget IDs for the usage scan without treating unrelated
	 * Standard Layout menus as a reason to disable every verified group.
	 */
	private static function collect_grid_widgets_for_usage( $metadata ) {
		$widgets = array();

		foreach ( $metadata as $meta ) {
			if ( ! is_array( $meta ) ) {
				return false;
			}

			if ( 'megamenu' === ( $meta['type'] ?? '' ) || ! isset( $meta['grid'] ) ) {
				continue;
			}

			$grid_widgets = self::collect_grid_widget_ids( $meta['grid'] );
			if ( false === $grid_widgets ) {
				return false;
			}

			$widgets = array_merge( $widgets, $grid_widgets );
		}

		return array_values( array_unique( $widgets ) );
	}

	/** Build a menu-ID usage map for active Grid and Standard widget references. */
	private static function get_widget_usage( $widget_records ) {
		try {
			$menus = wp_get_nav_menus();
		} catch ( \Throwable $throwable ) {
			return false;
		}

		if ( ! is_array( $menus ) ) {
			return false;
		}

		$usage        = array();
		$item_to_menu = array();
		foreach ( $menus as $menu ) {
			$menu_id = self::menu_id_from_argument( $menu );
			if ( 0 === $menu_id ) {
				return false;
			}

			try {
				$items = wp_get_nav_menu_items(
					$menu_id,
					array( 'update_post_term_cache' => false )
				);
			} catch ( \Throwable $throwable ) {
				return false;
			}

			if ( false === $items || array() === $items ) {
				continue;
			}
			if ( ! is_array( $items ) ) {
				return false;
			}

			foreach ( $items as $item ) {
				$item_id = is_object( $item ) && isset( $item->ID )
					? self::bare_positive_integer( $item->ID )
					: 0;
				if ( 0 === $item_id || isset( $item_to_menu[ $item_id ] ) ) {
					return false;
				}
				$item_to_menu[ $item_id ] = $menu_id;
			}

			$meta    = self::load_menu_metadata( $items );
			$widgets = false === $meta ? false : self::collect_grid_widgets_for_usage( $meta );

			if ( false === $widgets ) {
				return false;
			}

			foreach ( $widgets as $widget_id ) {
				$usage[ $widget_id ][ $menu_id ] = true;
			}
		}

		foreach ( $widget_records as $widget_id => $record ) {
			$settings  = $record['settings'];
			$parent_id = self::bare_positive_integer( $settings['mega_menu_parent_menu_id'] ?? 0 );
			if (
				0 < $parent_id
				&& ! isset( $settings['mega_menu_is_grid_widget'] )
				&& isset( $item_to_menu[ $parent_id ] )
			) {
				$usage[ $widget_id ][ $item_to_menu[ $parent_id ] ] = true;
			}
		}

		return $usage;
	}
	/** Validate an exact positive integer without coercing malformed input. */
	private static function bare_positive_integer( $value ) {
		if ( is_int( $value ) ) {
			return 0 < $value ? $value : 0;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]+$/D', $value ) ) {
			$value = (int) $value;
			return 0 < $value ? $value : 0;
		}
		return 0;
	}
}
