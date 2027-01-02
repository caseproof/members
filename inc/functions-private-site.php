<?php
/**
 * Handles the private site and private feed features of the plugin.  If private site is
 * selected in the plugin settings, the plugin will redirect all non-logged-in users to the
 * login page.  If private feed is selected, all content is blocked from feeds from the site.
 *
 * @package    Members
 * @subpackage Includes
 * @author     The MemberPress Team 
 * @copyright  Copyright (c) 2009 - 2018, The MemberPress Team
 * @link       https://members-plugin.com/
 * @license    http://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 */
if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

# Redirects users to the login page.
add_action( 'template_redirect', 'members_please_log_in', 0 );

# Disable content in feeds if the feed should be private.
add_filter( 'the_content_feed', 'members_private_feed', 95 );
add_filter( 'the_excerpt_rss',  'members_private_feed', 95 );
add_filter( 'comment_text_rss', 'members_private_feed', 95 );

# Filters for the feed error message.
if ( isset( $GLOBALS['wp_embed'] ) && $GLOBALS['wp_embed'] instanceof \WP_Embed ) {
	add_filter( 'members_feed_error_message', array( $GLOBALS['wp_embed'], 'run_shortcode' ),   5 );
	add_filter( 'members_feed_error_message', array( $GLOBALS['wp_embed'], 'autoembed'     ),   5 );
}
add_filter( 'members_feed_error_message',                              'wptexturize',       10 );
add_filter( 'members_feed_error_message',                              'convert_smilies',   15 );
add_filter( 'members_feed_error_message',                              'convert_chars',     20 );
add_filter( 'members_feed_error_message',                              'wpautop',           25 );
add_filter( 'members_feed_error_message',                              'do_shortcode',      30 );
add_filter( 'members_feed_error_message',                              'shortcode_unautop', 35 );

# Authenticate when accessing the REST API.
add_filter( 'rest_authentication_errors', 'members_private_rest_api', 95 );

# A private site keeps its content out of WordPress's own REST routes, even when the rest of
# the REST API is left open.
add_filter( 'rest_request_before_callbacks', 'members_private_site_rest_content', 95, 3 );

# Also first thing on `rest_pre_dispatch`, before any plugin (such as a REST response cache)
# answers the request from there.
add_filter( 'rest_pre_dispatch', 'members_private_site_rest_pre_dispatch', PHP_INT_MIN, 3 );

# WooCommerce answers `?wc-ajax=` requests on `template_redirect` too, at the same priority as
# the Private Site redirect, so check those first whatever order the plugins load in.
add_action( 'template_redirect', 'members_private_site_block_wc_ajax', -1 );

# It answers the same requests through `admin-ajax.php`, which never reaches `template_redirect`.
add_action( 'admin_init', 'members_private_site_block_wc_ajax', -1 );

# BuddyPress loads activity, members, and groups through `admin-ajax.php` as well.
add_action( 'admin_init', 'members_private_site_block_bp_ajax', -1 );

# Visitors who can't see a private site can't comment on it either.
add_action( 'pre_comment_on_post', 'members_private_site_block_comment' );

# Nor add WooCommerce products to a cart, which would show product names on exempt pages.
add_filter( 'woocommerce_add_to_cart_validation', 'members_private_site_block_add_to_cart', 1 );

/**
 * Conditional tag to see if we have a private blog.
 *
 * @since  1.0.0
 * @access public
 * @return bool
 */
function members_is_private_blog() {

	return apply_filters( 'members_is_private_blog', members_get_setting( 'private_blog' ) );
}

/**
 * Conditional tag to see if we have a private feed.
 *
 * @since  1.0.0
 * @access public
 * @return bool
 */
function members_is_private_feed() {

	return apply_filters( 'members_is_private_feed', members_get_setting( 'private_feed' ) );
}

/**
 * Conditional tag to see if we have a private REST API
 *
 * @since  2.0.0
 * @access public
 * @return bool
 */
function members_is_private_rest_api() {

	return apply_filters( 'members_is_private_rest_api', members_get_setting( 'private_rest_api' ) );
}

/**
 * Whether a private site hides its content from WordPress's own REST routes for logged-out
 * visitors. On by default; only applies while Private Site is on.
 *
 * @access public
 * @return bool
 */
function members_is_private_rest_content() {

	return (bool) apply_filters( 'members_is_private_rest_content', members_get_setting( 'private_rest_content' ) );
}

/**
 * Redirects users that are not logged in to the 'wp-login.php' page.
 *
 * @since  0.1.0
 * @access public
 * @return void
 */
function members_please_log_in() {

	// If private blog is not enabled, bail.
	if ( ! members_is_private_blog() )
		return;

	// If this is a multisite instance and the user is logged into the network.
	if ( is_multisite() && is_user_logged_in() && ! is_user_member_of_blog() && ! is_super_admin() ) {
		members_ms_private_blog_die();
	}

	// Check if the private blog feature is active and if the user is not logged in.
	if ( ! is_user_logged_in() && members_is_private_page() ) {

		auth_redirect();
		exit;
	}

	// The page is exempt, but feeds are still private to logged-out visitors, so their links
	// are no use to them. They also give content away: on the BuddyPress registration screen
	// the main query still holds the latest posts, so the comments feed link carries the
	// newest post's title.
	if ( ! is_user_logged_in() ) {
		remove_action( 'wp_head', 'feed_links', 2 );
		remove_action( 'wp_head', 'feed_links_extra', 3 );
	}
}

/**
 * Function for determining whether a page should be public even though we're in private
 * site mode.  Plugin devs can filter this to make specific pages public.
 *
 * @since  2.0.0
 * @access public
 * @return bool
 */
function members_is_private_page() {

	$is_private = true;

	// The login page must stay reachable, or logged-out visitors loop back to it forever.
	if ( members_is_login_page_request() )
		$is_private = false;

	// BuddyPress registration and activation screens.
	if ( members_is_buddypress_signup_request() )
		$is_private = false;

	// WooCommerce support. The My Account page holds the login, registration, and lost password
	// forms, and its endpoints (e.g. `/my-account/lost-password/`) are query vars on that same
	// page, so they all pass the check below. `is_page()` alone does not: it reads the queried
	// object, which a `page_id` sent with the request leaves in place while the loop renders
	// another page.
	if ( class_exists( 'WooCommerce' ) ) {
		$page_id = get_option( 'woocommerce_myaccount_page_id' );

		// WooCommerce's own request handlers (cart fragments, AJAX add to cart) answer on any
		// page, and their output is not the My Account page.
		$wc_request = isset( $_GET['wc-ajax'] ) || isset( $_REQUEST['add-to-cart'] );

		if ( $page_id && ! $wc_request && is_page( $page_id ) && members_request_targets_only( $page_id ) && members_main_query_renders_only( $page_id ) )
			$is_private = false;
	}

	return apply_filters( 'members_is_private_page', $is_private );
}

/**
 * Returns the query vars WordPress uses to decide what a request shows: core's public query
 * vars, sitemaps, the REST route, and the query var of every post type and taxonomy.
 *
 * @access public
 * @return string[]
 */
function members_get_routing_query_vars() {

	$class_vars = get_class_vars( 'WP' );
	$vars       = isset( $class_vars['public_query_vars'] ) ? (array) $class_vars['public_query_vars'] : array();
	$vars       = array_merge( $vars, array( 'sitemap', 'sitemap-subtype', 'sitemap-stylesheet', 'rest_route' ) );

	foreach ( array_merge( get_post_types( array(), 'objects' ), get_taxonomies( array(), 'objects' ) ) as $object ) {
		if ( ! empty( $object->query_var ) && is_string( $object->query_var ) ) {
			$vars[] = $object->query_var;
		}
	}

	// Vars that only page through or sort what the URL already points at.
	$vars = array_diff( $vars, array( 'page', 'paged', 'cpage', 'more', 'order', 'orderby' ) );

	return array_values( array_unique( (array) apply_filters( 'members_private_site_routing_query_vars', $vars ) ) );
}

/**
 * Whether the request URL alone decides what is shown, so the path can be trusted.
 *
 * Private Site lets a few pages through, such as the login page, by looking at the URL. Query
 * vars sent with the request, in the query string or a POST body, override the ones the URL's
 * rewrite rule produces, so `/login/?p=123` would keep the exempt path while WordPress serves
 * post 123, a feed, or a sitemap. Rather than trying to spot each of those after the fact, an
 * exempt request must not carry any query var that picks content. Login and registration
 * screens never need one: their own parameters (`action`, `redirect_to`, `key`, `login`, and
 * so on) are not WordPress routing vars.
 *
 * On sites without pretty permalinks the page itself is addressed by ID, so a lone `page_id`
 * or `p` equal to the exempt page is allowed.
 *
 * @access public
 * @param  int  $post_id  The exempt page, when it is a real page.
 * @return bool
 */
function members_request_targets_only( $post_id = 0 ) {

	$found = array();

	foreach ( members_get_routing_query_vars() as $var ) {

		if ( isset( $_POST[ $var ] ) ) {
			$found[ $var ] = wp_unslash( $_POST[ $var ] );
		} elseif ( isset( $_GET[ $var ] ) ) {
			$found[ $var ] = wp_unslash( $_GET[ $var ] );
		}
	}

	if ( empty( $found ) ) {
		return true;
	}

	if ( $post_id && 1 === count( $found ) ) {

		$var   = key( $found );
		$value = current( $found );

		if ( in_array( $var, array( 'page_id', 'p' ), true ) && is_scalar( $value ) && (string) (int) $post_id === (string) $value ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether WordPress answers the current request itself, without going through the main loop.
 *
 * robots.txt, the favicon, feeds, trackbacks, and sitemaps are all served either from
 * `template_redirect` or straight after it. A query var sent with the request is enough to turn
 * any URL into one of them, and neither the queried object nor the posts in the main query
 * show what they return, so no page exemption should cover them.
 *
 * @since  3.3.3
 * @access public
 * @return bool
 */
function members_is_loop_free_request() {

	// The conditional tags below only work once the main query has run.
	if ( ! did_action( 'wp' ) ) {
		return false;
	}

	return is_robots() || is_favicon() || is_feed() || is_trackback() || get_query_var( 'sitemap' ) || get_query_var( 'sitemap-stylesheet' );
}

/**
 * Whether the current request is a plain BuddyPress registration or activation request.
 *
 * BuddyPress decides it is on the registration or activation screen from public query vars
 * (`bp_register`, `bp_activate`, `bp_activate_key`) that any URL can carry, and at
 * `template_redirect` the main query still holds whatever the other query vars selected:
 * BuddyPress only swaps in its own screen later, at `template_include`. Embeds, feeds, and
 * sitemaps never reach that screen at all. So `bp_is_current_component()` alone can be paired
 * with `p`, `embed`, `s`, and the like to have WordPress render other content while the
 * request still counts as the registration page.
 *
 * Only exempt the request when it carries nothing but the BuddyPress query vars for those
 * screens. Sites that serve them from a regular page (the legacy URL parser) must request that
 * page and nothing else.
 *
 * @since  3.3.5
 * @access public
 * @return bool
 */
function members_is_buddypress_signup_request() {

	if ( ! function_exists( 'bp_is_current_component' ) || ! function_exists( 'buddypress' ) ) {
		return false;
	}

	if ( ! bp_is_current_component( 'register' ) && ! bp_is_current_component( 'activate' ) ) {
		return false;
	}

	// The conditional tags below only work once the main query has run.
	if ( ! did_action( 'wp' ) || members_is_loop_free_request() || is_embed() ) {
		return false;
	}

	global $wp;

	$query_vars = array_keys( array_filter( (array) $wp->query_vars, static function ( $value ) {
		return '' !== $value && null !== $value && array() !== $value;
	} ) );

	// BuddyPress 12+ routes these screens through its own rewrite rules and query vars.
	$members     = buddypress()->members ?? null;
	$rewrite_ids = isset( $members->rewrite_ids ) && is_array( $members->rewrite_ids ) ? $members->rewrite_ids : array();
	$allowed     = array_filter( array(
		$rewrite_ids['member_register']     ?? '',
		$rewrite_ids['member_activate']     ?? '',
		$rewrite_ids['member_activate_key'] ?? '',
	) );

	if ( $allowed && $query_vars && ! array_diff( $query_vars, $allowed ) ) {
		return true;
	}

	// The legacy URL parser serves them from regular WordPress pages instead.
	$pages = function_exists( 'bp_core_get_directory_page_ids' ) ? bp_core_get_directory_page_ids() : array();

	foreach ( array( 'register', 'activate' ) as $component ) {

		if ( ! bp_is_current_component( $component ) || empty( $pages[ $component ] ) ) {
			continue;
		}

		if ( ! array_diff( $query_vars, array( 'pagename', 'page_id' ) ) && members_main_query_renders_only( $pages[ $component ] ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Whether the main query renders the given post or page and nothing else.
 *
 * Conditional tags such as `is_page( $id )` only look at the queried object. Query vars sent
 * with the request, in the query string or in a POST body, take precedence over the ones the
 * rewrite rules produce, so a request can keep an exempt page as its queried object while
 * WordPress renders something else in its place. This applies the same checks that
 * `members_is_login_page_request()` applies to a login page that is a real page on the site:
 *
 * - Requests that WordPress answers itself without the main loop, such as feeds and sitemaps,
 *   are refused, because nothing they return can be seen in the main query.
 * - 404s and empty loops are refused. `WP_Query::set_404()` resets only the `is_` flags, so the
 *   queried object and the loop can still point at the page while the theme renders its 404
 *   template instead. A real page is never a 404 when it is requested normally, so unlike a
 *   virtual login path there is no legitimate request to keep working here.
 * - The queried object and every post in the loop must be the given post.
 *
 * @since  3.3.3
 * @access public
 * @param  int   $post_id
 * @return bool
 */
function members_main_query_renders_only( $post_id ) {

	global $wp_query;

	$post_id = (int) $post_id;

	// Without a post to compare against, or before the main query has run, nothing is confirmed.
	if ( ! $post_id || ! did_action( 'wp' ) ) {
		return false;
	}

	if ( members_is_loop_free_request() ) {
		return false;
	}

	if ( is_404() || empty( $wp_query->posts ) ) {
		return false;
	}

	if ( get_queried_object_id() !== $post_id ) {
		return false;
	}

	foreach ( (array) $wp_query->posts as $queried_post ) {

		$queried_post_id = is_object( $queried_post ) ? $queried_post->ID : $queried_post;

		if ( (int) $queried_post_id !== $post_id ) {
			return false;
		}
	}

	return true;
}

/**
 * Whether the current request is for the site's login, lost password, or registration page.
 *
 * Plugins that move the login page (e.g. WP Ghost, WPS Hide Login) or sites that use a regular
 * page for it serve it through a normal front-end request, so private site mode would otherwise
 * redirect the login page to itself. Those plugins report the new URL through the core
 * `login_url`, `lostpassword_url`, and `register_url` filters, so compare against those.
 *
 * Matching the request path on its own is not enough. Query vars sent with the request take
 * precedence over the ones the rewrite rules produce, whether they arrive in the query string
 * or in a POST body, so a request such as `/login/?pagename=some-page` keeps the exempt path
 * while the main query resolves to other content. Once the main query has run, also confirm
 * that the request really did land on the login page, and that nothing else was rendered in
 * its place, before exempting it. Requests that WordPress answers itself without the main
 * loop, such as feeds and sitemaps, are refused before those checks, because nothing they
 * return can be seen there.
 *
 * @since  3.2.28
 * @access public
 * @return bool
 */
function members_is_login_page_request() {

	if ( empty( $_SERVER['REQUEST_URI'] ) ) {
		return false;
	}

	$request_path = untrailingslashit( rawurldecode( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) ) );

	$matched_url = '';

	foreach ( array( wp_login_url(), wp_lostpassword_url(), wp_registration_url() ) as $url ) {
		$path = untrailingslashit( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );

		if ( '' !== $path && $path === $request_path ) {
			$matched_url = $url;
			break;
		}
	}

	// The path is not one of the login paths, so nothing is exempt.
	if ( '' === $matched_url ) {
		return false;
	}

	// Query vars that pick content would let the login path serve something else.
	if ( ! members_request_targets_only( url_to_postid( $matched_url ) ) ) {
		return false;
	}

	// The main query has not run yet, so there is nothing else to check against.
	if ( ! did_action( 'wp' ) ) {
		return true;
	}

	// WordPress answers robots.txt, the favicon, feeds, trackbacks, and sitemaps itself, either
	// from `template_redirect` or straight after it, and none of them goes through the main
	// loop, so the checks below cannot see what they return. None of them is the login page.
	if ( is_robots() || is_favicon() || is_feed() || is_trackback() || get_query_var( 'sitemap' ) || get_query_var( 'sitemap-stylesheet' ) ) {
		return false;
	}

	global $wp_query;

	$login_page_id = url_to_postid( $matched_url );

	// The login URL belongs to a real page on the site, so the request must have resolved to
	// that page and the loop must hold nothing else. The queried object is not enough on its
	// own: a query var such as `page_id` leaves it pointing at the login page while the loop
	// renders other content, and `WP_Query::set_404()` resets only the `is_` flags, leaving
	// both of them in place while the theme renders its 404 template instead.
	//
	// A login page that is also the posts page is refused here, because the loop holds the blog
	// posts rather than the page. That leaves such a site redirecting to itself, which is the
	// lesser of the two: exempting it would serve the whole blog to logged-out visitors.
	if ( $login_page_id ) {

		if ( is_404() || empty( $wp_query->posts ) ) {
			return false;
		}

		if ( get_queried_object_id() !== $login_page_id ) {
			return false;
		}

		foreach ( (array) $wp_query->posts as $queried_post ) {

			$queried_post_id = is_object( $queried_post ) ? $queried_post->ID : $queried_post;

			if ( (int) $queried_post_id !== $login_page_id ) {
				return false;
			}
		}

		return true;
	}

	// No page of our own sits behind the login URL, which is how login plugins that serve a
	// virtual page behave. Keep the exemption, but only while the request has not resolved to
	// real content of any kind.
	//
	// Start with the loop, because that is what the theme renders. A post that came out of the
	// database always has an ID, so one in the loop means the request was pointed at real
	// content, whatever the `is_` flags and the queried object say.
	foreach ( (array) $wp_query->posts as $queried_post ) {

		$queried_post_id = is_object( $queried_post ) ? $queried_post->ID : $queried_post;

		if ( 0 !== (int) $queried_post_id ) {
			return false;
		}
	}

	if ( is_archive() || is_search() || is_home() || get_queried_object_id() ) {
		return false;
	}

	// Some login plugins (e.g. Theme My Login) serve the virtual page as a made-up page: they
	// flag the main query as singular and swap the loop for a single post that is not in the
	// database and has no ID. That is the login page itself, so it stays exempt. A singular
	// request can only get this far with such a post, because a real one was refused above.
	if ( is_singular() ) {
		return ! empty( $wp_query->posts );
	}

	// Unlike the branch above, a 404 stays exempt here on purpose. A login path that WordPress
	// cannot route is a 404 to the main query, so the login page itself arrives in that state;
	// refusing it would redirect the login page to itself, which is the loop from #154.
	return true;
}

/**
 * Blocks feed items if the user has selected the private feed feature.
 *
 * @since  0.2.0
 * @access public
 * @param  string  $content
 * @return string
 */
function members_private_feed( $content ) {

	return members_is_private_feed() ? members_get_private_feed_message() : $content;
}

/**
 * Returns the private feed error message.
 *
 * @since  1.0.0
 * @access public
 * @return string
 */
function members_get_private_feed_message() {

	return apply_filters( 'members_feed_error_message', members_get_setting( 'private_feed_error' ) );
}

/**
 * Returns an error if the REST API is accessed by an unauthenticated user.
 *
 * @link   https://developer.wordpress.org/rest-api/using-the-rest-api/frequently-asked-questions/#require-authentication-for-all-requests
 * @since  2.0.0
 * @access public
 * @param  object  $result
 * @return object
 */
function members_private_rest_api( $result ) {

	if ( empty( $result ) && members_is_private_rest_api() && ! is_user_logged_in() ) {

		return new WP_Error(
			'rest_not_logged_in',
			esc_html(
				apply_filters(
					'members_rest_api_error_message',
					__( 'You are not currently logged in.', 'members' )
				)
			),
			array( 'status' => 401 )
		);
	}

	return $result;
}

/**
 * Returns the REST namespaces that serve a private site's content. Logged-out visitors are
 * kept out of these while Private Site and its "Hide site content" REST option are on,
 * whether or not the whole REST API requires a login. Other plugins' namespaces are left alone, since
 * they include things like payment webhooks and login forms with their own authentication.
 *
 * @access public
 * @return string[]
 */
function members_get_private_site_rest_namespaces() {

	return (array) apply_filters( 'members_private_site_rest_namespaces', array( 'wp/v2', 'oembed/1.0', 'wp-block-editor/v1', 'wc/store', 'wc/ucp', 'buddypress/v1' ) );
}

/**
 * Refuses logged-out REST requests for content on a private site. Runs for every request,
 * including each request inside a batch, and whichever way the route was reached
 * (`/wp-json/...` or `?rest_route=`).
 *
 * @access public
 * @param  mixed            $response  Response so far.
 * @param  array            $handler   Matched route handler.
 * @param  WP_REST_Request  $request   The request.
 * @return mixed
 */
function members_private_site_rest_content( $response, $handler, $request ) {

	if ( is_wp_error( $response ) || ! members_is_private_blog() || ! members_is_private_rest_content() || ! $request instanceof \WP_REST_Request ) {
		return $response;
	}

	if ( members_user_can_see_private_site( get_current_user_id() ) ) {
		return $response;
	}

	// Only requests that came in over HTTP. Code on the site calling `rest_do_request()` itself
	// (themes, cron, WP-CLI) is already past Private Site.
	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
		return $response;
	}

	// Core matches routes case-insensitively, so `/WP/v2/posts` reaches the same endpoint.
	$route = strtolower( trim( $request->get_route(), '/' ) );

	foreach ( members_get_private_site_rest_namespaces() as $namespace ) {

		$namespace = strtolower( trim( (string) $namespace, '/' ) );

		if ( '' !== $namespace && ( $route === $namespace || str_starts_with( $route, $namespace . '/' ) ) ) {

			// Core treats a logged-in visitor whose request has no REST nonce as logged out. They
			// can see the site anyway, so don't lock them out of reading it from the site's own
			// scripts. The nonce is what stops other sites from reading through a member's
			// browser, so this only applies to same-origin requests and never to JSONP. Only
			// check a cookie that's there: core reports a missing one as malformed.
			$cookie      = isset( $_COOKIE[ LOGGED_IN_COOKIE ] ) ? (string) $_COOKIE[ LOGGED_IN_COOKIE ] : '';
			$cookie_user = '' !== $cookie ? wp_validate_auth_cookie( $cookie, 'logged_in' ) : false;

			if ( $cookie_user && members_user_can_see_private_site( $cookie_user ) && ! isset( $_GET['_jsonp'] ) && members_is_same_origin_request() ) {
				return $response;
			}

			return new WP_Error(
				'rest_not_logged_in',
				esc_html( apply_filters( 'members_rest_api_error_message', __( 'You are not currently logged in.', 'members' ) ) ),
				array( 'status' => 401 )
			);
		}
	}

	return $response;
}

/**
 * Runs the private site REST check before dispatch. See `members_private_site_rest_content()`.
 *
 * @access public
 * @param  mixed            $result   Response so far (null to let the request through).
 * @param  WP_REST_Server   $server   REST server.
 * @param  WP_REST_Request  $request  The request.
 * @return mixed
 */
function members_private_site_rest_pre_dispatch( $result, $server, $request ) {

	// CORS preflights carry no login and core answers them with the route's schema only.
	if ( null !== $result || ! $request instanceof \WP_REST_Request || 'OPTIONS' === $request->get_method() ) {
		return $result;
	}

	$error = members_private_site_rest_content( null, array(), $request );

	// A response, not a WP_Error: batch requests pass this result on without converting it.
	return is_wp_error( $error ) ? rest_convert_error_to_response( $error ) : $result;
}

/**
 * Stops visitors who can't see a private site from making WooCommerce AJAX requests, through
 * `admin-ajax.php` or through `?wc-ajax=` on any page, including exempt ones such as the login
 * page. Also covers checkout links and back-in-stock signups, which WooCommerce answers on any
 * page with the product's name. Logged-out visitors are sent to the login page; logged-in
 * multisite users who aren't members of the site get the "no access" page.
 *
 * @access public
 * @return void
 */
function members_private_site_block_wc_ajax() {

	$action        = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
	$is_wc_request = isset( $_GET['wc-ajax'] )
		|| ( wp_doing_ajax() && str_starts_with( $action, 'woocommerce_' ) )
		|| get_query_var( 'checkout-link' )
		|| isset( $_POST['wc_bis_register'] );

	if ( ! $is_wc_request || ! members_is_private_blog() || members_user_can_see_private_site( get_current_user_id() ) ) {
		return;
	}

	// Sites that keep their shop public with `members_is_private_page` can let these through.
	if ( ! apply_filters( 'members_private_site_block_wc_ajax', true ) ) {
		return;
	}

	members_private_site_refuse_request();
}

/**
 * Stops visitors who can't see a private site from making BuddyPress AJAX requests. Covers every
 * action BuddyPress registers as its own, which it does since version 12.0, and the two for
 * logged-in users that show community content but that it leaves out of that list.
 *
 * @access public
 * @return void
 */
function members_private_site_block_bp_ajax() {

	if ( ! wp_doing_ajax() || ! members_is_private_blog() || members_user_can_see_private_site( get_current_user_id() ) ) {
		return;
	}

	// Sites that keep their community public with `members_is_private_page` can let these through.
	if ( ! apply_filters( 'members_private_site_block_bp_ajax', true ) ) {
		return;
	}

	// WordPress uses the heartbeat too, to notice expired logins, so only take BuddyPress's
	// activity out of it.
	remove_filter( 'heartbeat_received', 'bp_activity_heartbeat_last_recorded' );
	remove_filter( 'heartbeat_nopriv_received', 'bp_activity_heartbeat_last_recorded' );

	$action = $_REQUEST['action'] ?? '';
	$is_bp  = in_array( $action, array( 'bp_get_suggestions', 'notifications_filter' ), true )
		|| ( function_exists( 'bp_ajax_action_is_registered' ) && bp_ajax_action_is_registered( $action ) );

	if ( $is_bp && 'heartbeat' !== $action ) {
		members_private_site_refuse_request();
	}
}

/**
 * Ends a request from a visitor who can't see a private site.
 *
 * @access public
 * @return void
 */
function members_private_site_refuse_request() {

	// Logged in to the network but not a member of this site: same answer as the front end.
	// Sending them to the login page would clear their login.
	if ( is_user_logged_in() ) {
		members_ms_private_blog_die();
	}

	auth_redirect();
	exit;
}

/**
 * Stops logged-out visitors from commenting on a private site, since they can't see it.
 *
 * @access public
 * @return void
 */
function members_private_site_block_comment( $post_id = 0 ) {

	if ( ! members_is_private_blog() || members_user_can_see_private_site( get_current_user_id() ) ) {
		return;
	}

	// Sites that keep some posts public with `members_is_private_page` can let guests comment.
	if ( apply_filters( 'members_private_site_block_comment', true, (int) $post_id ) ) {
		wp_die( esc_html( is_user_logged_in() ? __( 'You do not have access to comment on this site.', 'members' ) : __( 'You must be logged in to comment.', 'members' ) ), 403 );
	}
}

/**
 * Refuses WooCommerce add-to-cart for visitors who can't see a private site.
 *
 * @access public
 * @param  bool  $valid  Whether the product can be added.
 * @return bool
 */
function members_private_site_block_add_to_cart( $valid ) {

	// Sites that keep their shop public with `members_is_private_page` can allow it.
	if ( members_is_private_blog() && ! members_user_can_see_private_site( get_current_user_id() ) && apply_filters( 'members_private_site_block_add_to_cart', true ) ) {
		return false;
	}

	return $valid;
}

/**
 * Whether a user can see the private site: logged in and, on multisite, a member of this site
 * or a super admin. Matches the check `members_please_log_in()` makes on the front end.
 *
 * @access public
 * @param  int  $user_id  User ID.
 * @return bool
 */
function members_user_can_see_private_site( $user_id ) {

	$user_id = (int) $user_id;

	if ( ! $user_id ) {
		return false;
	}

	return ! is_multisite() || is_user_member_of_blog( $user_id ) || is_super_admin( $user_id );
}

/**
 * Whether the request has no `Origin` header, or one that belongs to the site itself. Browsers
 * send `Origin` on cross-origin requests, so this tells the site's own scripts apart from
 * other sites reading through a visitor's browser.
 *
 * @access public
 * @return bool
 */
function members_is_same_origin_request() {

	$origin = get_http_origin();

	if ( ! $origin ) {
		return true;
	}

	// Core's own list of the site's origins, which sites with extra hostnames (or a proxy in
	// front) can extend through `allowed_http_origins`. It leaves out ports, so also compare
	// against the site's own address exactly.
	if ( '' !== is_allowed_http_origin( $origin ) ) {
		return true;
	}

	$to_origin = function( $url ) {
		$parts = wp_parse_url( (string) $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		return strtolower( $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
	};

	$origin = $to_origin( $origin );

	return '' !== $origin && in_array( $origin, array( $to_origin( home_url() ), $to_origin( site_url() ) ), true );
}

/**
 * Outputs an error message if a user attempts to access a site that they do not have
 * access to on multisite.
 *
 * @since  2.0.0
 * @access public
 * @return void
 */
function members_ms_private_blog_die() {

	$blogs = get_blogs_of_user( get_current_user_id() );

	$blogname = get_bloginfo( 'name' );

	$message = __( 'You do not currently have access to the "%s" site. If you believe you should have access, please contact your network administrator.', 'members' );

	if ( empty( $blogs ) )
		wp_die( sprintf( $message, $blogname ), 403 );

	$output = '<p>' . sprintf( $message, $blogname ) . '</p>';

	$output .= sprintf( '<p>%s</p>', __( 'If you reached this page by accident and meant to visit one of your own sites, try one of the following links.', 'members' ) );

	$output .= '<ul>';

	foreach ( $blogs as $blog )
		$output .= sprintf( '<li><a href="%s">%s</a></li>', esc_url( get_home_url( $blog->userblog_id ) ), esc_html( $blog->blogname ) );

	$output .= '</ul>';

	wp_die( $output, 403 );
}
