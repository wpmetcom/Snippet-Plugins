<?php
/**
 * Plugin Name:       ElementsKit Mega Menu - UAE Compatibility
 * Description:       Stops Ultimate Addons for Elementor (UAE / Header Footer Elementor) from injecting its editor-bar and Pro-promotion scripts into the ElementsKit mega menu builder, which is the Elementor editor embedded in an iframe on Appearance > Menus (nav-menus.php). Every other Elementor editor screen is left untouched.
 * Version:           1.0.0
 * Requires at least: 5.6
 * Requires PHP:      7.0
 * Author:            Wpmet
 * License:           GPL-2.0-or-later
 *
 * ---------------------------------------------------------------------------
 * The problem
 * ---------------------------------------------------------------------------
 * ElementsKit's mega menu builder is not a normal editor page. Clicking the
 * mega menu edit button on `nav-menus.php` opens the Elementor editor for an
 * `elementskit_content` post inside `#elementskit-menu-builder-iframe`, i.e.
 * a full Elementor editor running in a modal on the menus screen.
 *
 * UAE / Header Footer Elementor hooks two scripts onto every editor load
 * (`admin/class-hfe-admin.php`, both on `elementor/editor/before_enqueue_scripts`):
 *
 *   - `hfe-elementor`      the UAE editor top-bar injector
 *   - `uae-pro-promotion`  the UAE Pro promotion widget
 *
 * Both assume a full-window editor. Inside the mega menu iframe they attach to
 * the wrong chrome and interfere with the builder modal.
 *
 * ---------------------------------------------------------------------------
 * The fix
 * ---------------------------------------------------------------------------
 * Drop those two handles, but only for the mega menu builder, so UAE keeps
 * working normally everywhere else - including on its own header/footer
 * templates and on regular pages.
 *
 * "Only the nav-menus.php screen" is matched two ways, either is enough:
 *
 *   1. The post is `elementskit_content` and its title starts with
 *      `dynamic-content-megamenu-`. ElementsKit names mega menu content
 *      `dynamic-content-megamenu-menuitem{ID}` (see
 *      `modules/dynamic-content/cpt-api.php`), and only the menus screen
 *      creates those - so this survives an iframe reload, where the referer
 *      is gone.
 *   2. The post is `elementskit_content` and the request that opened the
 *      editor was referred by `nav-menus.php` - the iframe navigation carries
 *      the parent menus page as its referer.
 *
 * The same handles are also dropped on `nav-menus.php` itself, so nothing
 * leaks into the outer page.
 *
 * @package Ekit_Uae_Megamenu_Fix
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Ekit_Uae_Megamenu_Fix' ) ) {

	/**
	 * UAE <-> ElementsKit mega menu builder compatibility.
	 */
	class Ekit_Uae_Megamenu_Fix {

		/**
		 * Post type ElementsKit stores builder content in.
		 */
		const CONTENT_POST_TYPE = 'elementskit_content';

		/**
		 * Title prefix ElementsKit gives mega menu builder content.
		 */
		const MEGAMENU_TITLE_PREFIX = 'dynamic-content-megamenu-';

		/**
		 * Cached result of the mega menu builder check for this request.
		 *
		 * @var bool|null
		 */
		private $is_megamenu_builder = null;

		/**
		 * Boot the plugin.
		 */
		public static function init() {
			$self = new self();

			// UAE registers both handles on `elementor/editor/before_enqueue_scripts`
			// at the default priority; PHP_INT_MAX puts us after it. The `after`
			// hook is covered too, in case a future version moves them there.
			add_action( 'elementor/editor/before_enqueue_scripts', array( $self, 'maybe_drop_uae_scripts' ), PHP_INT_MAX );
			add_action( 'elementor/editor/after_enqueue_scripts', array( $self, 'maybe_drop_uae_scripts' ), PHP_INT_MAX );

			// The menus screen itself, outside the builder iframe.
			add_action( 'admin_enqueue_scripts', array( $self, 'drop_uae_scripts_on_menus_screen' ), PHP_INT_MAX );
		}

		/**
		 * Remove the UAE editor scripts when this editor is the mega menu builder.
		 *
		 * @hooked 'elementor/editor/before_enqueue_scripts', PHP_INT_MAX
		 * @hooked 'elementor/editor/after_enqueue_scripts', PHP_INT_MAX
		 */
		public function maybe_drop_uae_scripts() {
			if ( ! $this->is_megamenu_builder() ) {
				return;
			}

			$this->drop_scripts();
		}

		/**
		 * Remove the UAE editor scripts from Appearance > Menus.
		 *
		 * @hooked 'admin_enqueue_scripts', PHP_INT_MAX
		 *
		 * @param string $hook_suffix Current admin page.
		 */
		public function drop_uae_scripts_on_menus_screen( $hook_suffix ) {
			if ( 'nav-menus.php' !== $hook_suffix ) {
				return;
			}

			$this->drop_scripts();
		}

		/**
		 * Dequeue and deregister the handles.
		 *
		 * Deregistering as well as dequeueing, so a later `wp_enqueue_script( $handle )`
		 * by handle alone cannot bring the script back.
		 */
		private function drop_scripts() {
			/**
			 * Script handles removed from the ElementsKit mega menu builder.
			 *
			 * @param string[] $handles Script handles.
			 */
			$handles = apply_filters(
				'ekit_uae_megamenu_blocked_scripts',
				array(
					'uae-pro-promotion',
					'hfe-elementor',
				)
			);

			foreach ( (array) $handles as $handle ) {
				wp_dequeue_script( $handle );
				wp_deregister_script( $handle );
			}
		}

		/**
		 * Is the current editor request the mega menu builder iframe?
		 *
		 * @return bool
		 */
		private function is_megamenu_builder() {
			if ( null !== $this->is_megamenu_builder ) {
				return $this->is_megamenu_builder;
			}

			$this->is_megamenu_builder = false;

			$post = get_post( $this->editor_post_id() );

			if ( ! $post || self::CONTENT_POST_TYPE !== $post->post_type ) {
				return $this->is_megamenu_builder;
			}

			$this->is_megamenu_builder = $this->is_megamenu_content( $post ) || $this->opened_from_menus_screen();

			return $this->is_megamenu_builder;
		}

		/**
		 * Resolve the post the Elementor editor was opened for.
		 *
		 * @return int Post id, or 0.
		 */
		private function editor_post_id() {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check, Elementor handles the editor's own auth.
			$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0;

			if ( $post_id || ! class_exists( '\Elementor\Plugin' ) ) {
				return $post_id;
			}

			try {
				return absint( \Elementor\Plugin::instance()->editor->get_post_id() );
			} catch ( \Throwable $e ) {
				return 0;
			}
		}

		/**
		 * Was this content created by the mega menu builder?
		 *
		 * @param WP_Post $post Builder content post.
		 * @return bool
		 */
		private function is_megamenu_content( $post ) {
			return 0 === strpos( $post->post_title, self::MEGAMENU_TITLE_PREFIX );
		}

		/**
		 * Did this editor load come from `nav-menus.php`?
		 *
		 * The builder iframe is navigated from the menus page, so its request
		 * carries that page as the referer.
		 *
		 * @return bool
		 */
		private function opened_from_menus_screen() {
			$referer = wp_get_referer();

			if ( ! $referer ) {
				return false;
			}

			$path = wp_parse_url( $referer, PHP_URL_PATH );

			return is_string( $path ) && 'nav-menus.php' === basename( $path );
		}
	}

	Ekit_Uae_Megamenu_Fix::init();
}
