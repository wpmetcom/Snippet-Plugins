<?php
/**
 * Plugin Name:       ElementsKit ThemeREX Header/Footer Fix
 * Description:       Keeps the ThemeREX page wrappers (.body_wrap, .page_wrap, .page_content_wrap, .content_wrap) intact when an ElementsKit header or footer template is active. Fixes the broken layout on Otaku and other ThemeREX themes.
 * Version:           1.0.0
 * Requires at least: 5.6
 * Requires PHP:      7.0
 * Author:            Wpmet
 * License:           GPL-2.0-or-later
 *
 * ---------------------------------------------------------------------------
 * The problem
 * ---------------------------------------------------------------------------
 * ThemeREX themes open their page wrappers in `header.php`
 * (.body_wrap > .page_wrap > header.top_panel > .page_content_wrap > .content_wrap > .content)
 * and close them again in `footer.php`. The whole stylesheet is written against
 * that nesting.
 *
 * ThemeREX is not in ElementsKit's supported-theme list, so ElementsKit falls
 * back to its generic `Theme_Support` hook. That one is a wholesale replacement:
 * it prints its own doctype/head/body plus the ElementsKit template, then runs
 * the theme's real header.php inside an output buffer and throws the buffer
 * away. Every wrapper the theme opened is discarded with it, and the layout
 * collapses.
 *
 * ---------------------------------------------------------------------------
 * The fix
 * ---------------------------------------------------------------------------
 * ThemeREX renders its header and footer through a template part that runs
 * between `{prefix}_action_before_header` / `{prefix}_action_after_header` (and
 * the footer equivalents), and every template part path passes through the
 * `{prefix}_filter_get_template_part` filter.
 *
 * So instead of replacing the theme templates, this plugin lets them run
 * untouched and swaps out only the header/footer template part:
 *
 *   1. Unhooks ElementsKit's `Theme_Support` from `get_header` / `get_footer`.
 *   2. Prints the ElementsKit template on the theme's own before_header /
 *      before_footer hook, i.e. exactly where the theme header/footer belongs.
 *   3. While inside that region, points the theme's own header/footer template
 *      part at a non-existent file so it renders nothing.
 *
 * Everything else - the wrappers, wp_head(), wp_footer(), the theme's inline
 * CSS - keeps working the way it does with the ElementsKit header switched off.
 *
 * @package Ekit_Themerex_HF_Fix
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Ekit_Themerex_HF_Fix' ) ) {

	/**
	 * ThemeREX <-> ElementsKit header/footer bridge.
	 */
	class Ekit_Themerex_HF_Fix {

		/**
		 * ElementsKit's generic full-replacement hook, the one we take over from.
		 */
		const THEME_SUPPORT_CLASS = 'ElementsKit_Lite\\Modules\\Header_Footer\\Theme_Hooks\\Theme_Support';

		/**
		 * ElementsKit's header/footer activator, source of the active template ids.
		 */
		const ACTIVATOR_CLASS = 'ElementsKit_Lite\\Modules\\Header_Footer\\Activator';

		/**
		 * ElementsKit's Elementor content renderer.
		 */
		const UTILS_CLASS = 'ElementsKit_Lite\\Utils';

		/**
		 * Function/hook prefix of the active theme, eg. `otaku`.
		 *
		 * @var string
		 */
		private $prefix = '';

		/**
		 * Active ElementsKit header template id, or null.
		 *
		 * @var int|null
		 */
		private $header = null;

		/**
		 * Active ElementsKit footer template id, or null.
		 *
		 * @var int|null
		 */
		private $footer = null;

		/**
		 * Boot the plugin.
		 */
		public static function init() {
			// ElementsKit registers its header/footer hooks on `wp` at priority 10,
			// so we have to run after that to be able to unhook them.
			add_action( 'wp', array( new self(), 'maybe_take_over' ), 999 );
		}

		/**
		 * Replace ElementsKit's full-page takeover with an in-place template swap.
		 *
		 * @hooked 'wp', 999
		 */
		public function maybe_take_over() {
			if ( is_admin() || ! class_exists( self::ACTIVATOR_CLASS ) ) {
				return;
			}

			$this->prefix = $this->theme_prefix();

			if ( '' === $this->prefix ) {
				return;
			}

			// Only act on what ElementsKit actually took over. It hooks `get_header`
			// only when a header template is active and `get_footer` only for a
			// footer, and it skips both on Elementor Canvas pages - so a successful
			// unhook doubles as the "ElementsKit wants to render this" check.
			$has_header = $this->unhook_elementskit( 'get_header' );
			$has_footer = $this->unhook_elementskit( 'get_footer' );

			if ( ! $has_header && ! $has_footer ) {
				return;
			}

			// Cached by ElementsKit earlier in the request; also registers the
			// template CSS, so the header/footer styles are enqueued as usual.
			$templates = call_user_func( array( self::ACTIVATOR_CLASS, 'template_ids' ) );

			$this->header = $has_header && isset( $templates[0] ) ? $templates[0] : null;
			$this->footer = $has_footer && isset( $templates[1] ) ? $templates[1] : null;

			if ( null !== $this->header ) {
				add_action( $this->prefix . '_action_before_header', array( $this, 'render_header' ) );
				add_action( $this->prefix . '_action_after_header', array( $this, 'restore_theme_header' ) );
			}

			if ( null !== $this->footer ) {
				add_action( $this->prefix . '_action_before_footer', array( $this, 'render_footer' ) );
				add_action( $this->prefix . '_action_after_footer', array( $this, 'restore_theme_footer' ) );
			}
		}

		/**
		 * Resolve the function/hook prefix used by the active ThemeREX theme.
		 *
		 * ThemeREX derives every hook and helper name from the parent theme folder,
		 * so `otaku` gives `otaku_get_theme_option()`, `otaku_action_before_header`
		 * and `otaku_filter_get_template_part`. Both helpers checked below are part
		 * of the shared framework, which is what identifies the theme family - the
		 * fix therefore works on any ThemeREX theme, not just Otaku.
		 *
		 * @return string Prefix, or an empty string when this is not a ThemeREX theme.
		 */
		private function theme_prefix() {
			$prefix = str_replace( '-', '_', sanitize_key( get_template() ) );

			if ( '' === $prefix ) {
				return '';
			}

			if ( ! function_exists( $prefix . '_get_theme_option' ) || ! function_exists( $prefix . '_storage_get' ) ) {
				return '';
			}

			return $prefix;
		}

		/**
		 * Detach ElementsKit's `Theme_Support` callbacks from a hook.
		 *
		 * @param string $tag Hook name, `get_header` or `get_footer`.
		 * @return bool True when something was detached.
		 */
		private function unhook_elementskit( $tag ) {
			global $wp_filter;

			if ( empty( $wp_filter[ $tag ] ) || ! is_object( $wp_filter[ $tag ] ) || empty( $wp_filter[ $tag ]->callbacks ) ) {
				return false;
			}

			$found = array();

			// Collected first: removing while iterating the callback list is not safe.
			foreach ( $wp_filter[ $tag ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( is_array( $callback['function'] )
						&& isset( $callback['function'][0] )
						&& is_object( $callback['function'][0] )
						&& is_a( $callback['function'][0], self::THEME_SUPPORT_CLASS )
					) {
						$found[] = array( $callback['function'], $priority );
					}
				}
			}

			foreach ( $found as $callback ) {
				remove_action( $tag, $callback[0], $callback[1] );
			}

			return ! empty( $found );
		}

		// -------------------------------------------------------------------
		// Header
		// -------------------------------------------------------------------

		/**
		 * Print the ElementsKit header where the theme header would have been.
		 *
		 * @hooked '{prefix}_action_before_header'
		 */
		public function render_header() {
			// Priority 20: after the skin filter (10) that prefixes the path with
			// the active skin folder, eg. `skins/default/templates/header-custom`.
			add_filter( $this->prefix . '_filter_get_template_part', array( $this, 'remove_theme_header' ), 20 );

			do_action( 'elementskit/template/before_header' );
			echo '<div class="ekit-template-content-markup ekit-template-content-header">';
				echo $this->render( $this->header ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Displaying with Elementor content rendering
			echo '</div>';
			do_action( 'elementskit/template/after_header' );
		}

		/**
		 * Point the theme header template part at a non-existent file, so it prints nothing.
		 *
		 * The off-canvas side and mobile menus (`header-navi-*`) are deliberately
		 * left alone: they are hidden fixed panels that take no part in the layout.
		 *
		 * @param string $slug Template part path.
		 * @return string
		 */
		public function remove_theme_header( $slug ) {
			if ( is_string( $slug ) && preg_match( '#(^|/)templates/header-(?!navi-)#', $slug ) ) {
				return $this->blank_template_part();
			}

			return $slug;
		}

		/**
		 * Stop suppressing template parts once the header region is done.
		 *
		 * @hooked '{prefix}_action_after_header'
		 */
		public function restore_theme_header() {
			remove_filter( $this->prefix . '_filter_get_template_part', array( $this, 'remove_theme_header' ), 20 );
		}

		// -------------------------------------------------------------------
		// Footer
		// -------------------------------------------------------------------

		/**
		 * Print the ElementsKit footer where the theme footer would have been.
		 *
		 * @hooked '{prefix}_action_before_footer'
		 */
		public function render_footer() {
			add_filter( $this->prefix . '_filter_get_template_part', array( $this, 'remove_theme_footer' ), 20 );

			do_action( 'elementskit/template/before_footer' );
			echo '<div class="ekit-template-content-markup ekit-template-content-footer">';
				echo $this->render( $this->footer ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Displaying with Elementor content rendering
			echo '</div>';
			do_action( 'elementskit/template/after_footer' );
		}

		/**
		 * Point the theme footer template part at a non-existent file, so it prints nothing.
		 *
		 * @param string $slug Template part path.
		 * @return string
		 */
		public function remove_theme_footer( $slug ) {
			if ( is_string( $slug ) && preg_match( '#(^|/)templates/footer-#', $slug ) ) {
				return $this->blank_template_part();
			}

			return $slug;
		}

		/**
		 * Stop suppressing template parts once the footer region is done.
		 *
		 * @hooked '{prefix}_action_after_footer'
		 */
		public function restore_theme_footer() {
			remove_filter( $this->prefix . '_filter_get_template_part', array( $this, 'remove_theme_footer' ), 20 );
		}

		// -------------------------------------------------------------------
		// Helpers
		// -------------------------------------------------------------------

		/**
		 * Render an ElementsKit template through Elementor.
		 *
		 * @param int $template_id Template post id.
		 * @return string
		 */
		private function render( $template_id ) {
			if ( ! class_exists( self::UTILS_CLASS ) ) {
				return '';
			}

			return (string) call_user_func( array( self::UTILS_CLASS, 'render_elementor_content' ), $template_id );
		}

		/**
		 * A template part path that resolves to nothing, so `get_template_part()` prints nothing.
		 *
		 * @return string
		 */
		private function blank_template_part() {
			return 'elementskit/replaced-by-elementskit-template';
		}
	}

	Ekit_Themerex_HF_Fix::init();
}
