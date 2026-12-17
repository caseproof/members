<?php
/**
 * Handles permissions for post content, post excerpts, and post comments.  This is based on whether a user
 * has permission to view a post according to the settings provided by the plugin.
 *
 * @package Members
 * @subpackage Functions
 */
if (!defined('ABSPATH')) {
    die('You are not allowed to call this page directly.');
}

# Enable the content permissions features.
add_action( 'after_setup_theme', 'members_enable_content_permissions', 0 );

# Keep pages that differ per visitor out of shared caches.
add_action( 'template_redirect', 'members_do_not_cache_personal_content', 1 );

/**
 * Conditional check to determine if a post any permissions rules assigned
 * to it.
 *
 * @since  2.0.0
 * @access public
 * @param  $post_id
 * @return bool
 */
function members_has_post_permissions( $post_id = '' ) {

	return members_has_post_roles( $post_id );
}

/**
 * Returns an array of the roles for a given post.
 *
 * @since  1.0.0
 * @access public
 * @param  int    $post_id
 * @return array
 */
function members_get_post_roles( $post_id ) {
	return members_filter_blank_roles( get_post_meta( $post_id, '_members_access_role', false ) );
}

/**
 * Drops blank and non-string values from a list of stored role meta values. Old installs can
 * have empty rows saved before blanks were blocked, and an empty row is not a restriction.
 *
 * @since  3.3.6
 * @access public
 * @param  mixed  $roles  Raw meta values.
 * @return array
 */
function members_filter_blank_roles( $roles ) {

	return array_values( array_filter( (array) $roles, static function ( $role ) {
		return is_string( $role ) && '' !== trim( $role );
	} ) );
}

/**
 * Sanitizes a single `_members_access_role` meta value for storage.
 *
 * Registered meta uses `single => false`, so each value must be a string. Arrays are
 * rejected so REST saves never pass nested role lists into members_sanitize_role().
 *
 * @since  3.2.22
 * @access public
 * @param  mixed  $value  Meta value from the database or REST request.
 * @return string
 */
function members_sanitize_access_role_meta_value( $value ) {

	if ( is_array( $value ) || ! is_string( $value ) || '' === $value ) {
		return '';
	}

	$role = members_sanitize_role( $value );

	return '' !== $role ? $role : '';
}

/**
 * Sanitizes an array of `_members_access_role` values for REST and programmatic saves.
 *
 * @since  3.2.22
 * @access public
 * @param  mixed  $roles  Role slug list from a REST or form payload.
 * @return array
 */
function members_sanitize_access_role_meta_list( $roles ) {

	$sanitized = array();

	if ( ! is_array( $roles ) ) {
		return $sanitized;
	}

	foreach ( $roles as $role ) {
		if ( is_string( $role ) && '' !== $role ) {
			$role = members_sanitize_role( $role );

			if ( '' !== $role ) {
				$sanitized[] = $role;
			}
		}
	}

	return array_values( array_unique( $sanitized ) );
}

/**
 * Prevents empty `_members_access_role` rows from being stored.
 *
 * @since  3.2.22
 * @access public
 * @param  null|bool  $check       Short-circuit return value.
 * @param  int        $object_id   Post ID.
 * @param  string     $meta_key    Meta key.
 * @param  mixed      $meta_value  Meta value.
 * @return null|bool
 */
function members_skip_empty_access_role_post_meta( $check, $object_id, $meta_key, $meta_value ) {

	if ( '_members_access_role' !== $meta_key || ( is_string( $meta_value ) && '' !== $meta_value ) ) {
		return $check;
	}

	return true;
}

add_filter( 'add_post_metadata', 'members_skip_empty_access_role_post_meta', 10, 4 );
add_filter( 'update_post_metadata', 'members_skip_empty_access_role_post_meta', 10, 4 );

/**
 * Returns access roles for REST/block editor reads without writing to the database.
 *
 * @since  3.2.22
 * @access public
 * @param  int  $post_id  Post ID.
 * @return array
 */
function members_get_post_roles_for_rest( $post_id ) {

	$roles = members_get_post_roles( $post_id );

	if ( empty( $roles ) ) {
		$legacy = members_filter_blank_roles( get_post_meta( $post_id, '_role', false ) );

		if ( ! empty( $legacy ) ) {
			$roles = array();

			foreach ( (array) $legacy as $role ) {
				if ( is_string( $role ) && '' !== $role ) {
					$roles[] = members_sanitize_role( $role );
				}
			}

			$roles = array_values( array_unique( $roles ) );
		}
	}

	return is_array( $roles ) ? $roles : array();
}

/**
 * Conditional check to determine if a post has roles assigned to it.
 *
 * @since  2.0.0
 * @access public
 * @param  int     $post_id
 * @return bool
 */
function members_has_post_roles( $post_id = '' ) {

	if ( ! $post_id )
		$post_id = get_the_ID();

	$roles = members_get_post_roles( $post_id );

	return ! empty( $roles );
}

/**
 * Whether the current user can manage content permissions for a specific post.
 *
 * The single definition of the "manager" policy used by the REST read strip, the REST
 * write gate, and the protected-posts result filter. Keep them in sync by changing it here.
 *
 * @since  3.2.25
 * @access public
 * @param  int  $post_id  Post ID.
 * @return bool
 */
function members_current_user_can_manage_post_content_permissions( $post_id ) {

	return current_user_can( 'restrict_content' ) && current_user_can( 'edit_post', $post_id );
}

/**
 * Whether Content Permissions is enabled for a post type.
 *
 * @since  3.2.22
 * @access public
 * @param  string  $post_type  Post type slug.
 * @return bool
 */
function members_is_content_permissions_enabled_for_post_type( $post_type ) {

	if ( empty( $post_type ) ) {
		return false;
	}

	$type = get_post_type_object( $post_type );

	if ( ! $type ) {
		return false;
	}

	// Attachments are off by default, but still honor the filter so a site can opt them in
	// (an early return here previously broke sites using members_enable_attachment_content_permissions).
	$enable = 'attachment' === $post_type ? false : $type->public;

	return apply_filters( "members_enable_{$post_type}_content_permissions", $enable );
}

/**
 * Post types that support the Content Permissions UI and REST meta fields.
 *
 * @since  3.2.22
 * @access public
 * @return array Post type slugs.
 */
function members_get_content_permissions_post_types() {

	$post_types = array();

	foreach ( get_post_types( array(), 'names' ) as $post_type ) {
		if ( members_is_content_permissions_enabled_for_post_type( $post_type ) ) {
			$post_types[] = $post_type;
		}
	}

	return $post_types;
}

/**
 * Resolves the post for Content Permissions UI (classic meta box and block editor).
 *
 * @since  3.2.22
 * @access public
 * @param  \WP_Post|null  $post  Known post object, if available.
 * @return \WP_Post|null
 */
function members_get_post_for_content_permissions( $post = null ) {

	if ( $post instanceof \WP_Post ) {
		return $post;
	}

	$post = get_post();

	if ( ! $post && ! empty( $_GET['post'] ) ) {
		$post = get_post( absint( $_GET['post'] ) );
	}

	return $post instanceof \WP_Post ? $post : null;
}

/**
 * Adds a single role to a post's access roles.
 *
 * @since  1.0.0
 * @access public
 * @param  int        $post_id
 * @param  string     $role
 * @return int|false
 */
function members_add_post_role( $post_id, $role ) {

	return add_post_meta( $post_id, '_members_access_role', $role, false );
}

/**
 * Removes a single role from a post's access roles.
 *
 * @since  1.0.0
 * @access public
 * @param  int        $post_id
 * @param  string     $role
 * @return bool
 */
function members_remove_post_role( $post_id, $role ) {

	return delete_post_meta( $post_id, '_members_access_role', $role );
}

/**
 * Returns stored role slugs that are not registered WordPress roles (e.g. deleted custom roles).
 *
 * @since  3.2.22
 * @access public
 * @param  int  $post_id  Post ID.
 * @return array
 */
function members_get_orphan_post_roles( $post_id ) {
	global $wp_roles;

	$roles   = members_get_post_roles( $post_id );
	$orphans = array();

	if ( empty( $roles ) || ! is_array( $roles ) ) {
		return $orphans;
	}

	foreach ( $roles as $role ) {
		if ( is_string( $role ) && '' !== $role && ! isset( $wp_roles->role_names[ $role ] ) ) {
			$orphans[] = members_sanitize_role( $role );
		}
	}

	return array_values( array_unique( $orphans ) );
}

/**
 * Sets a post's access roles given an array of roles.
 *
 * @since  1.0.0
 * @access public
 * @param  int     $post_id
 * @param  array   $roles
 * @global object  $wp_roles
 * @return void
 */
function members_set_post_roles( $post_id, $roles ) {
	global $wp_roles;

	// Get the current roles.
	$current_roles = get_post_meta( $post_id, '_members_access_role', false );

	// Loop through new roles.
	foreach ( $roles as $role ) {

		// If new role is not already one of the current roles, add it.
		if ( ! in_array( $role, $current_roles ) )
			members_add_post_role( $post_id, $role );
	}

	// Loop through all WP roles.
	foreach ( $wp_roles->role_names as $role => $name ) {

		// If the WP role is one of the current roles but not a new role, remove it.
		if ( ! in_array( $role, $roles ) && in_array( $role, $current_roles ) )
			members_remove_post_role( $post_id, $role );
	}
}

/**
 * Deletes all of a post's access roles.
 *
 * @since  1.0.0
 * @access public
 * @param  int     $post_id
 * @return bool
 */
function members_delete_post_roles( $post_id ) {

	return delete_post_meta( $post_id, '_members_access_role' );
}

/**
 * Saves a post's Content Permissions (roles and custom error message). Shared by the classic
 * meta box and the block editor panel's REST route so both save exactly the same way.
 *
 * Callers are responsible for the capability check.
 *
 * @since  3.2.28
 * @access public
 * @param  int    $post_id  Post ID.
 * @param  mixed  $roles    Role slugs chosen in the UI.
 * @param  mixed  $message  Custom error message.
 * @return void
 */
function members_save_post_content_permissions( $post_id, $roles, $message ) {

	$post = get_post( $post_id );

	if ( ! $post instanceof \WP_Post ) {
		return;
	}

	// Migrate any legacy `_role` meta first so it isn't lost or left behind.
	members_convert_old_post_meta( $post_id );

	/* === Roles === */

	// The list sanitizer drops non-string entries, so a crafted nested-array payload cannot
	// fatal members_sanitize_role() on PHP 8.
	// Only registered roles can be newly added; the UI never offers anything else.
	$wp_role_names = wp_roles()->role_names;
	$new_roles     = array_values( array_intersect( members_sanitize_access_role_meta_list( $roles ), array_keys( $wp_role_names ) ) );
	$current_roles = members_get_post_roles( $post_id );

	// The UI only shows roles allowed by the members_wp_roles filter, so a stored role that was
	// hidden from it (registered but filtered out) would be silently deleted by
	// members_set_post_roles(). Carry those forward. Deleted custom roles (orphans) are already
	// retained by members_set_post_roles(), which only removes currently-registered roles.
	$displayed = array_keys( (array) apply_filters( 'members_wp_roles', $wp_role_names, $post ) );

	foreach ( (array) $current_roles as $stored ) {
		if ( is_string( $stored ) && '' !== $stored && isset( $wp_role_names[ $stored ] ) && ! in_array( $stored, $displayed, true ) ) {
			$new_roles[] = members_sanitize_role( $stored );
		}
	}

	// Set the merged role list (empty clears registered roles while leaving orphans intact).
	members_set_post_roles( $post_id, array_values( array_unique( $new_roles ) ) );

	/* === Error Message === */

	$old_message = members_get_post_access_message( $post_id );
	$new_message = is_string( $message ) ? wp_kses_post( $message ) : '';

	// If we don't have a new message but do have an old one, delete it.
	if ( '' === $new_message && $old_message )
		members_delete_post_access_message( $post_id );

	// If the new message doesn't match the old message, set it.
	else if ( $new_message !== $old_message )
		members_set_post_access_message( $post_id, $new_message );
}

/**
 * Adds required filters for the content permissions feature if it is active.
 *
 * @since  0.2.0
 * @access public
 * @global object  $wp_embed
 * @return void
 */
function members_enable_content_permissions() {
	global $wp_embed;

	// Lock restricted posts through WordPress's own "protected post" check. Core, themes, and
	// page builders already ask `post_password_required()` before showing a post's content,
	// excerpt, comments, comment form, block bindings, or footnotes, so every one of those paths
	// is covered without Members having to know about it. This applies everywhere, including
	// admin-ajax requests that render posts, because it only locks posts the user can't view.
	if ( members_content_permissions_enabled() ) {
		add_filter( 'post_password_required', 'members_lock_restricted_post', 10, 2 );
		add_filter( 'the_password_form', 'members_restricted_post_password_form', 95, 2 );

		// Paths that never ask `post_password_required()`, so the lock can't cover them.
		add_filter( 'rest_pre_insert_comment', 'members_restrict_rest_comment', 10, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', 'members_restrict_add_to_cart', 10, 2 );

		// Use WP formatting filters on the post error message. Everywhere the lock applies,
		// since it can show the message in admin-ajax too.
		add_filter( 'members_post_error_message', array( $wp_embed, 'run_shortcode' ),   5 );
		add_filter( 'members_post_error_message', array( $wp_embed, 'autoembed'     ),   5 );
		add_filter( 'members_post_error_message',                   'wptexturize',       10 );
		add_filter( 'members_post_error_message',                   'convert_smilies',   15 );
		add_filter( 'members_post_error_message',                   'convert_chars',     20 );
		add_filter( 'members_post_error_message',                   'wpautop',           25 );
		add_filter( 'members_post_error_message',                   'do_shortcode',      30 );
		add_filter( 'members_post_error_message',                   'shortcode_unautop', 35 );
	}

	// Only add filters if the content permissions feature is enabled and we're not in the admin.
	// admin-ajax counts as admin, but themes and builders use it to render posts and comments
	// on the front end ("load more" buttons and the like), so it gets them too.
	if ( members_content_permissions_enabled() && ( ! is_admin() || wp_doing_ajax() ) ) {

		// Filter the content and exerpts.
		add_filter( 'the_content',      'members_content_permissions_protect', 95 );
		add_filter( 'get_the_excerpt',  'members_content_permissions_protect', 95 );
		add_filter( 'the_excerpt',      'members_content_permissions_protect', 95 );
		add_filter( 'the_content_feed', 'members_content_permissions_protect', 95 );

		// Check comments against their own post, not the page showing them (e.g. Latest Comments block).
		add_filter( 'get_comment_text',    'members_content_permissions_protect_comment', 95, 2 );
		add_filter( 'get_comment_excerpt', 'members_content_permissions_protect_comment', 95, 2 );

		// The Latest Posts block's full-content mode renders posts without `the_content`.
		add_filter( 'register_block_type_args', 'members_protect_latest_posts_block', 10, 2 );

		// Filter the comments template to make sure comments aren't shown to users without access.
		add_filter( 'comments_template', 'members_content_permissions_comments', 95 );

		// Bricks Builder renders its pages without `the_content`.
		add_filter( 'bricks/render_with_bricks', 'members_bricks_render_with_bricks', 10, 2 );

	}
}

/**
 * Reports a post the current user can't view as protected, the same way core reports a post
 * whose password hasn't been entered. Posts that really need a password keep core's answer.
 *
 * Skipped for REST requests, which have their own handling (see
 * `members_filter_protected_posts_for_rest()`), and for the core Latest Posts block's own
 * check, where Members swaps in its message itself (see `members_protect_latest_posts_block()`).
 *
 * Set the `members_lock_restricted_posts` filter to false to turn this off.
 *
 * Core, themes, and builders call this for nearly every post they touch, so a post that has no
 * restriction on itself or any ancestor skips the full permission check (which loads the post's
 * meta) and only runs the `members_check_parent_post_permission` and `members_can_user_view_post`
 * filters, or nothing when no `members_can_user_view_post` filter is hooked; see
 * members_can_user_view_unrestricted_post().
 *
 * @access public
 * @param  bool              $required  Whether core requires a password.
 * @param  int|WP_Post|null  $post      The post.
 * @return bool
 */
function members_lock_restricted_post( $required, $post = null ) {

	if ( $required || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return $required;
	}

	$post = get_post( $post );

	if ( ! $post instanceof \WP_Post ) {
		return $required;
	}

	$restricted = members_post_or_ancestor_has_role_meta( $post->ID );

	// A restricted post looks different depending on who is looking, so the page must not be
	// cached for everyone, whether this visitor sees the post or the message. Feeds show
	// everyone the same thing.
	if ( $restricted && ! is_admin() && ! is_feed() ) {
		members_do_not_cache_page( 'content_permissions' );
	}

	if ( ! apply_filters( 'members_lock_restricted_posts', true, $post ) ) {
		return $required;
	}

	$can_view = $restricted
		? members_can_current_user_view_post( $post->ID )
		: members_can_user_view_unrestricted_post( get_current_user_id(), $post->ID );

	if ( $can_view ) {
		return $required;
	}

	// The Latest Posts block prints core's generic "password protected" text for a protected
	// post, while `members_protect_latest_posts_block()` already swaps in the Members message.
	// Only the block's own check is let through: blocks nested in the posts it renders still
	// ask on their own, and stay locked.
	if ( members_is_called_from( 'render_block_core_latest_posts' ) && has_filter( 'register_block_type_args', 'members_protect_latest_posts_block' ) ) {
		return false;
	}

	// `get_the_excerpt()` returns core's fixed "no excerpt" text for a protected post without
	// running its filter, which would drop the Members message. Leave the excerpt to the Members
	// `get_the_excerpt` filter, but only where that filter will catch it: it's hooked (on the
	// front end and in admin-ajax, not elsewhere in wp-admin) and it checks the current post, so the excerpt must be for that
	// post. Anywhere else, keep the post locked and let core's text show.
	if ( members_is_called_from( 'get_the_excerpt' ) && has_filter( 'get_the_excerpt', 'members_content_permissions_protect' ) && get_the_ID() === $post->ID ) {
		return false;
	}

	return true;
}

/**
 * What members_can_user_view_post() returns for a post with no role meta on itself or any
 * ancestor, without loading any meta.
 *
 * For such a post the full check finds no roles at any level, so its answer comes only from its
 * filters: it walks up the parents while `members_check_parent_post_permission` allows, starts
 * from true at the top, and runs `members_can_user_view_post` at each level on the way back down.
 * This does the same, in the same order, so code that restricts posts through those filters is
 * still honored.
 *
 * @since  3.3.6
 * @access public
 * @param  int  $user_id  User ID.
 * @param  int  $post_id  Post ID. Must have no role meta on itself or any ancestor.
 * @return bool
 */
function members_can_user_view_unrestricted_post( $user_id, $post_id ) {

	if ( ! has_filter( 'members_can_user_view_post' ) ) {
		return true;
	}

	$chain = array();
	$id    = (int) $post_id;

	while ( $id && ! isset( $chain[ $id ] ) ) {

		$chain[ $id ] = true;

		if ( ! apply_filters( 'members_check_parent_post_permission', true, $id, $user_id ) ) {
			break;
		}

		$post = get_post( $id );

		if ( ! $post instanceof \WP_Post ) {
			break;
		}

		$id = (int) $post->post_parent;
	}

	$can_view = true;

	foreach ( array_reverse( array_keys( $chain ) ) as $id ) {

		/** This filter is documented in inc/template.php */
		$can_view = apply_filters( 'members_can_user_view_post', $can_view, $user_id, $id );
	}

	return $can_view;
}

/**
 * Refuses REST comments on posts the current user can't view. Core's REST comment check only
 * asks `post_password_required()`, which the lock leaves alone during REST requests.
 *
 * @access public
 * @param  array|WP_Error   $prepared_comment  Comment data.
 * @param  WP_REST_Request  $request           The request.
 * @return array|WP_Error
 */
function members_restrict_rest_comment( $prepared_comment, $request ) {

	if ( is_wp_error( $prepared_comment ) || empty( $prepared_comment['comment_post_ID'] ) || ! apply_filters( 'members_lock_restricted_posts', true, get_post( (int) $prepared_comment['comment_post_ID'] ) ) ) {
		return $prepared_comment;
	}

	if ( ! members_can_current_user_view_post( (int) $prepared_comment['comment_post_ID'] ) ) {
		return new WP_Error( 'rest_cannot_create', __( 'Sorry, you are not allowed to comment on this post.', 'members' ), array( 'status' => rest_authorization_required_code() ) );
	}

	return $prepared_comment;
}

/**
 * Refuses adding a restricted WooCommerce product to the cart for users who can't view it,
 * including through WooCommerce's Store API, where the lock is skipped.
 *
 * @access public
 * @param  bool  $valid       Whether the product can be added.
 * @param  int   $product_id  Product ID.
 * @return bool
 */
function members_restrict_add_to_cart( $valid, $product_id ) {

	if ( $valid && $product_id && ! members_can_current_user_view_post( (int) $product_id ) && apply_filters( 'members_lock_restricted_posts', true, get_post( (int) $product_id ) ) ) {
		return false;
	}

	return $valid;
}

/**
 * Shows the Members error message instead of a password form for posts the current user
 * can't view, whether or not the post also has a password. Users who can view a post that
 * has a password still get core's password form.
 *
 * @access public
 * @param  string            $output  Password form HTML.
 * @param  int|WP_Post|null  $post    The post.
 * @return string
 */
function members_restricted_post_password_form( $output, $post = null ) {

	$post = get_post( $post );

	if ( $post instanceof \WP_Post && ! members_can_current_user_view_post( $post->ID ) ) {

		// Comment feeds show this form for a protected post's comments; a private feed keeps
		// its own message there, as it does for every other feed item.
		if ( is_feed() && members_is_private_feed() ) {
			return members_get_private_feed_message();
		}

		return members_get_post_error_message( $post->ID );
	}

	return $output;
}

/**
 * Whether the given function is the one that called `post_password_required()`.
 *
 * @access public
 * @param  string  $function  Function name.
 * @return bool
 */
function members_is_called_from( $function ) {

	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
	$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 10 );

	foreach ( $frames as $i => $frame ) {

		if ( 'post_password_required' === $frame['function'] && empty( $frame['class'] ) ) {
			return isset( $frames[ $i + 1 ] ) && $function === $frames[ $i + 1 ]['function'] && empty( $frames[ $i + 1 ]['class'] );
		}
	}

	return false;
}

/**
 * Before any output, marks the page as uncacheable when the main query shows content that differs
 * per visitor, so the no-cache headers can still be sent (output that's rendered later can only set
 * `DONOTCACHEPAGE`, which a CDN never sees). It looks for:
 *
 * - posts protected with Content Permissions, directly or through a protected parent;
 * - the Members access, logged-in/out, and login form shortcodes;
 * - blocks with Block Permissions, when that add-on is active.
 *
 * Covers single posts, archives, and feeds. In feeds, protected posts show everyone their error
 * message, a private feed shows everyone its message, and the access and logged-in shortcodes show
 * nothing, so only the remaining shortcodes and blocks are checked there, in the content and in
 * those messages. robots.txt, the favicon, sitemaps, and 404s are the same for everyone, so they're
 * skipped.
 *
 * @access public
 * @global \WP_Query $wp_query
 * @return void
 */
function members_do_not_cache_personal_content() {
	global $wp_query;

	if ( is_robots() || is_favicon() || is_404() || get_query_var( 'sitemap' ) || empty( $wp_query->posts ) ) {
		return;
	}

	$is_feed      = is_feed();
	$protects     = members_content_permissions_enabled();
	$check_roles  = ! $is_feed && $protects;
	$check_blocks = class_exists( '\Members\BlockPermissions\Block', false );
	$feed_message = $is_feed && members_is_private_feed() ? (string) members_get_setting( 'private_feed_error' ) : '';
	$shortcodes   = array( 'members_not_logged_in', 'members_login_form', 'login-form' );

	if ( ! $is_feed ) {
		$shortcodes = array_merge( $shortcodes, array( 'members_access', 'access', 'members_logged_in', 'is_user_logged_in' ) );
	}

	foreach ( $wp_query->posts as $post ) {

		if ( ! $post instanceof \WP_Post ) {
			continue;
		}

		$personal = $check_roles && members_post_or_ancestor_has_role_meta( $post->ID );
		$content  = members_get_content_with_synced_patterns( $post->post_content );

		// The feed messages run shortcodes, so a login form in one makes the feed differ by login.
		if ( $is_feed ) {

			if ( $protects && members_post_or_ancestor_has_role_meta( $post->ID ) ) {
				$message  = members_get_post_access_message( $post->ID );
				$content .= "\n" . ( $message ? $message : members_get_setting( 'content_permissions_error' ) );
			}

			$content .= "\n" . $feed_message;
		}

		foreach ( $shortcodes as $tag ) {
			$personal = $personal || has_shortcode( $content, $tag );
		}

		// Only the types that show a block to some visitors and not others.
		$personal = $personal || ( $check_blocks && preg_match( '/"blockPermissionsCondition":"(=|!=)"/', $content ) && preg_match( '/"blockPermissionsType":"(user-status|role|cap)"/', $content ) );

		if ( $personal ) {
			members_do_not_cache_page( 'content' );
			return;
		}
	}
}

/**
 * Returns the content with the content of any synced patterns it uses appended, since the post
 * itself only stores a `<!-- wp:block {"ref":123} /-->` pointer to them. Follows nested patterns,
 * and skips any pattern already on the current path so a pattern that includes itself can't loop.
 *
 * @access public
 * @param  string  $content  Post content.
 * @param  array   $seen     Pattern IDs already on the current path.
 * @return string
 */
function members_get_content_with_synced_patterns( $content, $seen = array() ) {

	if ( ! str_contains( $content, '<!-- wp:block' ) ) {
		return $content;
	}

	preg_match_all( '/<!-- wp:block \{[^}]*"ref":(\d+)/', $content, $matches );

	foreach ( array_unique( array_map( 'intval', $matches[1] ) ) as $ref ) {

		if ( isset( $seen[ $ref ] ) ) {
			continue;
		}

		$pattern = get_post( $ref );

		// Core only renders published patterns without a password.
		if ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type && 'publish' === $pattern->post_status && '' === $pattern->post_password ) {
			$content .= "\n" . members_get_content_with_synced_patterns( $pattern->post_content, $seen + array( $ref => true ) );
		}
	}

	return $content;
}

/**
 * Stops Bricks Builder from rendering a post's Bricks content for users who can't view the post.
 *
 * Bricks then falls back to the regular WordPress template, which runs `the_content` and shows
 * the Members error message. Bricks headers and footers are rendered separately and still show.
 * This is the same hook Bricks uses for its own Paid Memberships Pro integration, and it covers
 * Bricks templates applied to the post as well as pages built directly in Bricks.
 *
 * @since  3.2.28
 * @access public
 * @param  bool|null  $render   Whether to render with Bricks (null = let Bricks decide).
 * @param  int        $post_id  ID Bricks is checking.
 * @return bool|null
 */
function members_bricks_render_with_bricks( $render, $post_id ) {

	// Only act on the single post being viewed. Bricks also passes term IDs on archives, which
	// could match an unrelated post ID.
	if ( false === $render || ! is_singular() || (int) $post_id !== (int) get_queried_object_id() ) {
		return $render;
	}

	return members_can_current_user_view_post( (int) $post_id ) ? $render : false;
}

/**
 * Denies/Allows access to view post content depending on whether a user has permission to
 * view the content.
 *
 * @since  0.1.0
 * @access public
 * @param  string  $content
 * @return string
 */
function members_content_permissions_protect( $content ) {

	$post_id = get_the_ID();

	// Protected posts can appear in any loop (related posts, Query Loop blocks, widgets), not just
	// the main query that members_do_not_cache_personal_content() checks before output.
	if ( $post_id && ! is_feed() && members_post_or_ancestor_has_role_meta( $post_id ) ) {
		members_do_not_cache_page( 'content_permissions' );
	}

	return members_can_current_user_view_post( $post_id ) ? $content : members_get_post_error_message( $post_id );
}

/**
 * Denies/Allows access to a comment's text depending on whether the user can view the post the
 * comment was left on. Comments can be listed away from their post (e.g. the Latest Comments block),
 * so the check uses the comment's own post rather than the post being viewed.
 *
 * @since  3.3.1
 * @access public
 * @param  string               $text     Comment text or excerpt.
 * @param  WP_Comment|int|null  $comment  Comment object or ID.
 * @return string
 */
function members_content_permissions_protect_comment( $text, $comment = null ) {

	$comment = get_comment( $comment );
	$post_id = $comment ? (int) $comment->comment_post_ID : get_the_ID();

	if ( $post_id && members_post_or_ancestor_has_role_meta( $post_id ) ) {
		members_do_not_cache_page( 'content_permissions' );
	}

	return members_can_current_user_view_post( $post_id ) ? $text : members_get_post_error_message( $post_id );
}

/**
 * Wraps the core Latest Posts block's render callback so its full-content mode can't show posts
 * the user can't view. That mode renders each post's blocks without running `the_content`, so
 * while it renders, the top-level blocks of a protected post are swapped for the error message.
 *
 * @since  3.3.1
 * @access public
 * @param  array   $args  Block type arguments.
 * @param  string  $name  Block type name.
 * @return array
 */
function members_protect_latest_posts_block( $args, $name ) {

	if ( 'core/latest-posts' !== $name || empty( $args['render_callback'] ) || ! is_callable( $args['render_callback'] ) ) {
		return $args;
	}

	$render_callback = $args['render_callback'];

	$args['render_callback'] = function( $attributes, $content = '', $block = null ) use ( $render_callback ) {

		$full_content = ! empty( $attributes['displayPostContent'] )
		                && isset( $attributes['displayPostContentRadio'] )
		                && 'full_post' === $attributes['displayPostContentRadio'];

		if ( ! $full_content ) {
			return call_user_func( $render_callback, $attributes, $content, $block );
		}

		// Posts that already got the error message, so it shows once per post, not once per block.
		$protected = array();

		$protect = function( $pre_render, $parsed_block, $parent_block = null ) use ( &$protected ) {

			// Inner blocks never render once their top-level block is replaced.
			if ( null !== $parent_block ) {
				return $pre_render;
			}

			$post_id = get_the_ID();

			if ( $post_id && members_post_or_ancestor_has_role_meta( $post_id ) ) {
				members_do_not_cache_page( 'content_permissions' );
			}

			if ( members_can_current_user_view_post( $post_id ) ) {
				return $pre_render;
			}

			if ( isset( $protected[ $post_id ] ) ) {
				return '';
			}

			$protected[ $post_id ] = true;

			return members_get_post_error_message( $post_id );
		};

		add_filter( 'pre_render_block', $protect, 10, 3 );

		try {
			return call_user_func( $render_callback, $attributes, $content, $block );
		} finally {
			remove_filter( 'pre_render_block', $protect, 10 );
		}
	};

	return $args;
}

/**
 * Disables the comments template if a user doesn't have permission to view the post the
 * comments are associated with.
 *
 * @since  0.1.0
 * @param  string  $template
 * @return string
 */
function members_content_permissions_comments( $template ) {

	// Check if the current user has permission to view the comments' post.
	if ( ! members_can_current_user_view_post( get_the_ID() ) ) {

		// Look for a 'comments-no-access.php' template in the parent and child theme.
		$has_template = locate_template( array( 'comments-no-access.php' ) );

		// If the template was found, use it.  Otherwise, fall back to the Members comments.php template.
		$template = $has_template ? $has_template : members_plugin()->dir . 'templates/comments.php';

		// Allow devs to overwrite the comments template.
		$template = apply_filters( 'members_comments_template', $template );
	}

	// Return the comments template filename.
	return $template;
}

/**
 * Gets the error message to display for users who do not have access to view the given post.
 * The function first checks to see if a custom error message has been written for the
 * specific post.  If not, it loads the error message set on the plugins settings page.
 *
 * @since  0.2.0
 * @access public
 * @param  int     $post_id
 * @return string
 */
function members_get_post_error_message( $post_id ) {

	// Get the error message for the specific post.
	$message = members_get_post_access_message( $post_id );

	// Use default error message if we don't have one for the post.
	if ( ! $message )
		$message = members_get_setting( 'content_permissions_error' );

	// Return the error message.
	return apply_filters( 'members_post_error_message', sprintf( '<div class="members-access-error">%s</div>', $message ) );
}

/**
 * Returns the post access message.
 *
 * @since  1.0.0
 * @access public
 * @param  int     $post_id
 * @return string
 */
function members_get_post_access_message( $post_id ) {

	return get_post_meta( $post_id, '_members_access_error', true );
}

/**
 * Sets the post access message.
 *
 * @since  1.0.0
 * @access public
 * @param  int     $post_id
 * @param  string  $message
 * @return bool
 */
function members_set_post_access_message( $post_id, $message ) {

	return update_post_meta( $post_id, '_members_access_error', $message );
}

/**
 * Deletes the post access message.
 *
 * @since  1.0.0
 * @access public
 * @param  int     $post_id
 * @return bool
 */
function members_delete_post_access_message( $post_id ) {

	return delete_post_meta( $post_id, '_members_access_error' );
}

/**
 * Whether the current request is a read-only REST request (GET/HEAD).
 *
 * Used to keep read paths side-effect free — no database writes should happen while serving a
 * REST GET, including the legacy _role meta migration.
 *
 * @since  3.2.25
 * @access public
 * @return bool
 */
function members_is_rest_read_request() {

	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
		return false;
	}

	// Resolve the method exactly as WP_REST_Server::serve_request() does — ?_method= wins, then
	// the X-HTTP-Method-Override header, then the transport method — so this classification always
	// matches the verb core actually dispatches on (a POST ?_method=GET is a read).
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

	if ( isset( $_GET['_method'] ) ) {
		$method = strtoupper( sanitize_text_field( wp_unslash( $_GET['_method'] ) ) );
	} elseif ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) {
		$method = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) );
	}

	return in_array( $method, array( 'GET', 'HEAD' ), true );
}

/**
 * Converts the meta values of the old '_role' post meta key to the newer '_members_access_role' meta
 * key.  The reason for this change is to avoid any potential conflicts with other plugins/themes.  We're
 * now using a meta key that is extremely specific to the Members plugin.
 *
 * @since  0.2.0
 * @access public
 * @param  int         $post_id
 * @return array|bool
 */
function members_convert_old_post_meta( $post_id ) {

	// Check if there are any meta values for the '_role' meta key, ignoring blank ones.
	$old_roles = members_filter_blank_roles( get_post_meta( $post_id, '_role', false ) );

	// Never mutate the database during a REST read (e.g. the posts_results backstop and the
	// front-end permission checks run on unauthenticated GETs). Report the legacy roles read-only
	// so the view check still works; migration happens on a write or a normal front-end view.
	if ( ! empty( $old_roles ) && members_is_rest_read_request() ) {
		return $old_roles;
	}

	// If roles were found, let's convert them.
	if ( !empty( $old_roles ) ) {

		// Delete the old '_role' post meta.
		delete_post_meta( $post_id, '_role' );

		// Check if there are any roles for the '_members_access_role' meta key. Blank rows don't
		// count, or a real legacy role would be dropped without being converted.
		$new_roles = members_get_post_roles( $post_id );

		// If new roles were found, don't do any conversion.
		if ( empty( $new_roles ) ) {

			// Any rows left under the new key are blank or not text, so clear them out.
			delete_post_meta( $post_id, '_members_access_role' );

			// Loop through the old meta values for '_role' and add them to the new '_members_access_role' meta key.
			foreach ( $old_roles as $role )
				add_post_meta( $post_id, '_members_access_role', $role, false );

			// Return the array of roles.
			return $old_roles;
		}
	}

	// Return false if we get to this point.
	return false;
}

/**
 * Filters protected posts from being returned in the REST API.
 *
 * @since 3.2.11
 * @access public
 * @param array     $posts  The array of posts.
 * @param WP_Query  $query  The WP_Query object.
 * @return array
 */
function members_filter_protected_posts_for_rest( $posts, $query ) {

	if ( ! members_content_permissions_enabled() || ! members_is_hidden_protected_posts_enabled() ) {
		return $posts;
	}

	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST || ! is_array( $posts ) || empty( $posts ) ) {
		return $posts;
	}

	$removed = 0;

	foreach ( $posts as $key => $post ) {
		if ( members_can_current_user_view_post( $post->ID ) ) {
			continue;
		}

		// Permission managers may load protected posts they can edit (block editor list/detail).
		if ( members_current_user_can_manage_post_content_permissions( $post->ID ) ) {
			continue;
		}

		unset( $posts[ $key ] );
		$removed++;
	}

	// Recompute the query metadata so the REST pagination headers (X-WP-Total /
	// X-WP-TotalPages) reflect the filtered result set rather than the raw count.
	// This is a defense-in-depth backstop for any posts not already excluded at
	// the SQL level by members_exclude_protected_posts_from_rest_query().
	if ( $removed > 0 && $query instanceof \WP_Query ) {

		$query->found_posts = max( 0, (int) $query->found_posts - $removed );

		$per_page = (int) $query->get( 'posts_per_page' );

		if ( $per_page > 0 ) {
			$query->max_num_pages = (int) ceil( $query->found_posts / $per_page );
		}
	}

	return array_values( $posts );
}

/**
 * Whether the REST protected-post SQL exclusion should run for a query.
 *
 * Only paginated collection queries expose X-WP-Total / X-WP-TotalPages headers.
 * Single-item lookups and unbounded queries are skipped to avoid unnecessary work.
 *
 * @since 3.2.23
 * @access public
 * @param  WP_Query  $query  The WP_Query object.
 * @return bool
 */
function members_should_apply_rest_protected_posts_sql( $query ) {

	if ( ! $query instanceof \WP_Query ) {
		return false;
	}

	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST ) {
		return false;
	}

	// Single-item lookups do not expose collection pagination headers.
	if ( $query->get( 'p' ) || $query->get( 'page_id' ) || $query->get( 'name' ) || $query->get( 'pagename' ) ) {
		return false;
	}

	$per_page = (int) $query->get( 'posts_per_page' );

	return $per_page > 0;
}

/**
 * Whether a user can view a post that itself carries content-permission role meta.
 *
 * Mirrors the role, author, edit_post, and restrict_content checks from
 * members_can_user_view_post() — including its filter — but is safe to run in bulk on
 * read requests: it never triggers the legacy `_role` meta conversion (which deletes and
 * rewrites postmeta), and it guards against unregistered post types. Only meaningful for
 * restriction roots; it does not walk ancestors.
 *
 * @since 3.2.25
 * @access public
 * @param  int  $user_id  User ID (0 for logged-out visitors).
 * @param  int  $post_id  Post ID of a restriction root.
 * @return bool
 */
function members_rest_user_can_view_restricted_post( $user_id, $post_id ) {

	$post = get_post( $post_id );

	if ( ! $post instanceof \WP_Post ) {
		return true;
	}

	// Read-only lookup: resolves legacy `_role` values without converting them.
	$roles = members_get_post_roles_for_rest( $post_id );

	if ( empty( $roles ) ) {
		$can_view = true;
	} elseif ( ! $user_id ) {
		$can_view = false;
	} elseif ( (int) $post->post_author === (int) $user_id || user_can( $user_id, 'restrict_content' ) ) {
		$can_view = true;
	} else {
		$type     = get_post_type_object( $post->post_type );
		$can_view = $type && ! empty( $type->cap->edit_post ) && user_can( $user_id, $type->cap->edit_post, $post_id );

		if ( ! $can_view ) {
			$can_view = members_user_has_role( $user_id, $roles );
		}
	}

	/** This filter is documented in inc/template.php */
	return apply_filters( 'members_can_user_view_post', $can_view, $user_id, $post_id );
}

/**
 * Whether the post or any ancestor carries content-permission role meta.
 *
 * Cheap, read-only, meta-key based (the same signal members_get_hidden_protected_post_ids seeds
 * its restriction roots from). Lets single-item reads skip the full hidden-set computation for the
 * common case of an unrestricted post without ever disagreeing with the authoritative set.
 *
 * Reads the per-request list from members_get_role_meta_post_ids() rather than each post's meta,
 * since this runs for nearly every post a page touches and loading their meta adds up.
 *
 * @since 3.2.25
 * @access public
 * @param  int  $post_id  Post ID.
 * @return bool
 */
function members_post_or_ancestor_has_role_meta( $post_id ) {

	$restricted = members_get_role_meta_post_ids();
	$current    = (int) $post_id;
	$seen       = array();
	$guard      = 0;

	// The lookup failed, so we can't prove the post is unrestricted: send it to the full check.
	if ( false === $restricted ) {
		return true;
	}

	if ( empty( $restricted ) ) {
		return false;
	}

	while ( $current && ! isset( $seen[ $current ] ) ) {

		// Hierarchy deeper than we will walk: we cannot prove the post is unrestricted, so be
		// conservative and let the authoritative hidden-set check decide rather than fast-passing.
		if ( $guard++ >= 100 ) {
			return true;
		}

		$seen[ $current ] = true;

		if ( isset( $restricted[ $current ] ) ) {
			return true;
		}

		$post = get_post( $current );

		if ( ! $post instanceof \WP_Post ) {
			break;
		}

		$current = (int) $post->post_parent;
	}

	return false;
}

/**
 * IDs of every post on the current site carrying content-permission role meta
 * (`_members_access_role` or legacy `_role`), as a set keyed by ID.
 *
 * One indexed query per site per request, so checking whether a post is restricted never loads
 * the post's meta. Kept in a static, not the object cache: a persistent cache could go stale
 * after a direct database change and leave restricted posts unlocked. Cleared whenever role
 * meta is added, changed, or deleted. Rows with blank values are included, matching the
 * hidden-set roots in members_get_hidden_protected_post_ids(); the full check ignores them.
 *
 * Read straight from the postmeta table, so role meta that only exists through a
 * `get_post_metadata` filter isn't in it. Unless their IDs are added with the
 * `members_role_meta_post_ids` filter, such posts (and posts that inherit from them) are not
 * covered by members_lock_restricted_post(), so anything that relies only on
 * `post_password_required()` lets them through. For example: comments posted through
 * `wp-comments-post.php` (REST comments still run the full check), `get_the_content()` used
 * without `the_content`, the footnotes block, and post meta block bindings. Pages showing them
 * also aren't marked uncacheable. The `the_content`, excerpt, and comment text filters still run
 * the full check and hide them.
 *
 * Read in batches of 10,000 IDs, freeing each batch's query result before the next, since `wpdb`
 * holds one object per row until its next query. Per 100,000 restricted posts that's about 5 MB
 * kept and 11 MB at the peak, on each request that checks a post.
 *
 * @since  3.3.6
 * @access public
 * @param  bool  $reset  Clear the list for the current site.
 * @return array<int, true>|false  False if the query failed; nothing is stored, so the next call
 *                                 tries again.
 */
function members_get_role_meta_post_ids( $reset = false ) {

	global $wpdb;

	static $ids = array();

	$blog_id = get_current_blog_id();

	if ( $reset ) {
		unset( $ids[ $blog_id ] );
		return array();
	}

	if ( ! isset( $ids[ $blog_id ] ) ) {

		$set   = array();
		$after = 0;
		$batch = 10000;

		do {
			$chunk = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT post_id FROM {$wpdb->postmeta}
					WHERE meta_key IN ( '_members_access_role', '_role' ) AND post_id > %d
					ORDER BY post_id LIMIT %d",
					$after,
					$batch
				)
			);

			// An error also comes back as an empty list, which would read as "nothing is
			// restricted". Read it before flush() clears it.
			$failed = (bool) $wpdb->last_error;

			$wpdb->flush();

			if ( $failed ) {
				return false;
			}

			foreach ( $chunk as $id ) {
				$set[ (int) $id ] = true;
			}

			$after = $chunk ? (int) end( $chunk ) : $after;

		} while ( count( $chunk ) === $batch );

		if ( has_filter( 'members_role_meta_post_ids' ) ) {

			/**
			 * Filters the IDs of posts that carry content-permission role meta. Add IDs here if
			 * your code supplies `_members_access_role` without storing it in the postmeta table,
			 * so the lock and the no-cache marking cover them. This doesn't hide them from REST:
			 * members_get_hidden_protected_post_ids() reads the table on its own and has no
			 * filter. REST collections can add IDs with `members_rest_hidden_post_ids`; single
			 * REST reads can't be extended.
			 *
			 * @since 3.3.6
			 * @param int[]  $found  Post IDs.
			 */
			$found = (array) apply_filters( 'members_role_meta_post_ids', array_keys( $set ) );

			$set = array_fill_keys( array_map( 'intval', $found ), true );
		}

		$ids[ $blog_id ] = $set;
	}

	return $ids[ $blog_id ];
}

/**
 * Clears the restricted-post list when role meta changes, so the lock sees new restrictions
 * in the same request.
 *
 * @since  3.3.6
 * @access public
 * @param  int|int[]  $meta_ids  Meta ID(s).
 * @param  int        $post_id   Post ID.
 * @param  string     $meta_key  Meta key.
 * @return void
 */
function members_reset_role_meta_post_ids( $meta_ids, $post_id, $meta_key ) {

	if ( in_array( $meta_key, array( '_members_access_role', '_role' ), true ) ) {
		members_get_role_meta_post_ids( true );
	}
}

add_action( 'added_post_meta',   'members_reset_role_meta_post_ids', 10, 3 );
add_action( 'updated_post_meta', 'members_reset_role_meta_post_ids', 10, 3 );
add_action( 'deleted_post_meta', 'members_reset_role_meta_post_ids', 10, 3 );

/**
 * Whether a post is hidden from the current user for REST reads.
 *
 * Single source of truth shared by the collection exclusion, the single-item 404, and the
 * comment filters, so those decisions can never disagree (an earlier per-request ancestor-walk
 * helper diverged from the collection set and could embed a WP_Error into a comment collection).
 * Read-only and scoped to the post's own type.
 *
 * @since 3.2.25
 * @access public
 * @param  int  $post_id  Post ID.
 * @return bool
 */
function members_is_post_hidden_from_current_user_in_rest( $post_id ) {

	$post_id = (int) $post_id;

	if ( ! $post_id ) {
		return false;
	}

	// Fast negative for the hot single-item path: a post with no role meta on itself or any
	// ancestor cannot be restricted, so skip the full postmeta scan / descendant walk.
	if ( ! members_post_or_ancestor_has_role_meta( $post_id ) ) {
		return false;
	}

	$post_type = get_post_type( $post_id );
	$scope     = $post_type ? array( $post_type ) : array();

	return in_array( $post_id, members_get_hidden_protected_post_ids( $scope ), true );
}

/*
 * Known limitation (by design): REST hiding is role-meta based. A restriction root (a post with
 * its own effective roles) is evaluated per-post — honoring author/edit grants and the
 * `members_can_user_view_post` filter — but posts that merely INHERIT a restriction from an
 * ancestor (children with no effective roles of their own) are hidden structurally, without a
 * per-post evaluation. So a `members_can_user_view_post` filter that grants access to a specific
 * inheriting child, and the developer-only `members_check_parent_post_permission` filter that
 * disables inheritance, are NOT honored by the REST hidden-set — they remain front-end concerns.
 * Mirroring those per-post filters in the hidden-set is what caused repeated inheritance
 * regressions, and the cases only arise with custom code. Content Permissions comment visibility in
 * REST intentionally follows the `hide_posts_rest_api` setting (same switch as post bodies), so when
 * that setting is off both protected posts and their comments are exposed for headless use.
 */

/**
 * Returns the post IDs the current user cannot view, for REST collection exclusion.
 *
 * Earlier releases mirrored members_can_user_view_post() directly in SQL, walking the
 * post hierarchy with deeply nested correlated subqueries. On large sites that caused
 * severe database load, and it could exceed MySQL's join/subquery limits so the whole
 * query failed and returned zero posts. Instead we resolve the set of posts that carry
 * a role restriction, evaluate each with the vetted PHP permission logic (side-effect
 * free — see members_rest_user_can_view_restricted_post()), then expand to descendants
 * that inherit an unsatisfied restriction.
 *
 * Work is scoped to the queried post type(s): roots of those types are always checked,
 * while roots of other types are checked only when they have children — a queried-type
 * post can inherit a restriction from an ancestor of another type, but a childless root
 * of another type can never affect this query. The returned list contains only IDs of
 * the queried types, so the NOT IN clause stays as small as possible.
 *
 * @since 3.2.24
 * @access public
 * @param  WP_Query  $query  The query being filtered.
 * @return int[]  Post IDs to exclude from the collection (may be empty).
 */
function members_get_rest_hidden_post_ids( $query ) {

	// Queried post types scope the work. 'any' (or an unset type) means no scoping.
	$post_types = array_filter( array_map( 'strval', (array) $query->get( 'post_type' ) ) );

	if ( in_array( 'any', $post_types, true ) ) {
		$post_types = array();
	}

	return members_get_hidden_protected_post_ids( $post_types );
}

/**
 * Resolves the protected post IDs the current user cannot view.
 *
 * See members_get_rest_hidden_post_ids() for the strategy. Callers without a WP_Query
 * (e.g. REST comment queries) may pass an explicit post type list, or none for all types.
 *
 * @since 3.2.25
 * @access public
 * @param  array  $post_types  Post type slugs to scope the result to; empty for all.
 * @return int[]  Post IDs the current user cannot view (may be empty).
 */
function members_get_hidden_protected_post_ids( $post_types = array() ) {

	global $wpdb;

	$post_types = array_values( array_filter( array_map( 'strval', (array) $post_types ) ) );

	sort( $post_types );

	// The result depends only on the current user and the queried types, so compute it once
	// per request per combination. REST clients and the block editor commonly run several
	// collection queries in a single request.
	static $cache = array();

	$cache_key = get_current_blog_id() . ':' . get_current_user_id() . ':' . implode( ',', $post_types );

	if ( isset( $cache[ $cache_key ] ) ) {
		return $cache[ $cache_key ];
	}

	// Every post carrying role meta, with its type. Cross-type inheritance (a post whose
	// ancestor is another post type) means other-type roots cannot be ignored outright.
	$roots = $wpdb->get_results(
		"SELECT DISTINCT p.ID, p.post_type
		FROM {$wpdb->posts} p
		INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
		WHERE pm.meta_key IN ( '_members_access_role', '_role' )"
	);

	// No posts carry a restriction, so nothing is hidden.
	if ( empty( $roots ) ) {
		return $cache[ $cache_key ] = array();
	}

	$type_of = array();
	$direct  = array();
	$foreign = array();

	foreach ( $roots as $root ) {
		$root_id = (int) $root->ID;

		$type_of[ $root_id ] = $root->post_type;

		if ( empty( $post_types ) || in_array( $root->post_type, $post_types, true ) ) {
			$direct[] = $root_id;
		} else {
			$foreign[] = $root_id;
		}
	}

	// Other-type roots only matter as inheritance sources, so drop the childless ones
	// before paying for permission checks. This keeps the common case — one queried type,
	// restrictions concentrated on that type — as cheap as a type-scoped lookup.
	$seeds = $direct;

	if ( ! empty( $foreign ) ) {
		$placeholders = implode( ', ', array_fill( 0, count( $foreign ), '%d' ) );

		$with_children = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_parent FROM {$wpdb->posts}
				WHERE post_parent IN ( {$placeholders} ) AND post_type != 'revision'",
				$foreign
			)
		);

		$seeds = array_merge( $seeds, array_map( 'intval', (array) $with_children ) );
	}

	if ( empty( $seeds ) ) {
		return $cache[ $cache_key ] = array();
	}

	$user_id = get_current_user_id();
	$hidden  = array();

	// Chunked so cache priming stays bounded on sites with very large restricted sets.
	foreach ( array_chunk( $seeds, 500 ) as $chunk ) {

		_prime_post_caches( $chunk, false, true );

		foreach ( $chunk as $seed_id ) {
			if ( ! members_rest_user_can_view_restricted_post( $user_id, $seed_id ) ) {
				$hidden[ $seed_id ] = $seed_id;
			}
		}
	}

	if ( empty( $hidden ) ) {
		return $cache[ $cache_key ] = array();
	}

	// Expand to descendants that inherit an unsatisfied restriction. A descendant that
	// carries its own restriction is governed independently, so descent stops at any post
	// that is itself a restriction root. Revisions link to their post via post_parent but
	// never appear in REST collections, so walking them would only bloat the list.
	$root_lookup = $type_of;
	$parents     = array_values( $hidden );
	$guard       = 0;

	while ( ! empty( $parents ) && $guard++ < 100 ) {

		$placeholders = implode( ', ', array_fill( 0, count( $parents ), '%d' ) );

		$children = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_type FROM {$wpdb->posts}
				WHERE post_parent IN ( {$placeholders} ) AND post_type != 'revision'",
				$parents
			)
		);

		// Prime meta for the children that are themselves restriction roots — the only ones whose
		// effective roles we read below — so it is one batched query per level instead of a lazy
		// get_post_meta() query each.
		$root_child_ids = array();

		foreach ( (array) $children as $child ) {
			if ( isset( $root_lookup[ (int) $child->ID ] ) ) {
				$root_child_ids[] = (int) $child->ID;
			}
		}

		if ( ! empty( $root_child_ids ) ) {
			_prime_post_caches( $root_child_ids, false, true );
		}

		$parents = array();

		foreach ( (array) $children as $child ) {

			$child_id = (int) $child->ID;

			// Already hidden — skip.
			if ( isset( $hidden[ $child_id ] ) ) {
				continue;
			}

			// A root with its own effective roles is governed independently, so it does not
			// inherit the ancestor's restriction and stops the walk. A "root" whose meta is empty
			// (e.g. a blank legacy _role row) imposes no restriction of its own, so it must still
			// inherit from above — otherwise it would shield its descendants from a real
			// ancestor restriction and leak them.
			if ( isset( $root_lookup[ $child_id ] ) && ! empty( members_get_post_roles_for_rest( $child_id ) ) ) {
				continue;
			}

			$type_of[ $child_id ] = $child->post_type;
			$hidden[ $child_id ]  = $child_id;
			$parents[]            = $child_id;
		}
	}

	// Only IDs of the queried types can appear in this query; the walk may pass through
	// other types to reach them, but those intermediate IDs have no business in NOT IN.
	if ( ! empty( $post_types ) ) {
		$hidden = array_filter(
			$hidden,
			function ( $hidden_id ) use ( $type_of, $post_types ) {
				return isset( $type_of[ $hidden_id ] ) && in_array( $type_of[ $hidden_id ], $post_types, true );
			}
		);
	}

	return $cache[ $cache_key ] = array_values( $hidden );
}

/**
 * Excludes protected posts from REST API collection queries so pagination stays accurate.
 *
 * Filtering the results after the query runs (see members_filter_protected_posts_for_rest())
 * hides the post bodies but leaves the row count intact, so the X-WP-Total / X-WP-TotalPages
 * headers and per-page "empty array" responses can be used as a side channel to infer the
 * existence of hidden posts. Excluding the row IDs in the query itself keeps the counts
 * accurate and closes that side channel.
 *
 * The excluded IDs are resolved in PHP via members_get_rest_hidden_post_ids(), which reuses
 * members_can_user_view_post(); custom filters on that function are therefore honored. Use
 * the members_rest_hidden_post_ids filter to adjust the excluded set directly.
 *
 * @since 3.2.23
 * @access public
 * @param  string    $where  The WHERE clause of the query.
 * @param  WP_Query  $query  The WP_Query object.
 * @return string
 */
function members_exclude_protected_posts_from_rest_query( $where, $query ) {

	global $wpdb;

	if ( ! members_content_permissions_enabled() || ! members_is_hidden_protected_posts_enabled() ) {
		return $where;
	}

	if ( ! members_should_apply_rest_protected_posts_sql( $query ) ) {
		return $where;
	}

	// Permission managers may legitimately load protected posts (e.g. in the block
	// editor). The posts_results filter still vets each one per-post.
	if ( current_user_can( 'restrict_content' ) ) {
		return $where;
	}

	$hidden = members_get_rest_hidden_post_ids( $query );

	/**
	 * Filters the post IDs excluded from REST collections for the current user.
	 *
	 * @since 3.2.24
	 *
	 * @param int[]    $hidden  Post IDs to exclude.
	 * @param WP_Query $query   The WP_Query object.
	 */
	$hidden = apply_filters( 'members_rest_hidden_post_ids', $hidden, $query );

	$hidden = array_filter( array_map( 'intval', (array) $hidden ) );

	if ( ! empty( $hidden ) ) {
		$where .= " AND {$wpdb->posts}.ID NOT IN ( " . implode( ', ', $hidden ) . ' )';
	}

	/**
	 * Filters the SQL WHERE clause used to exclude protected posts from REST collections.
	 *
	 * @since 3.2.23
	 *
	 * @param string   $where  The WHERE clause of the query.
	 * @param WP_Query $query  The WP_Query object.
	 */
	return apply_filters( 'members_rest_protected_posts_where', $where, $query );
}

# Exclude protected posts from REST API queries at the SQL level so pagination headers stay accurate.
add_filter( 'posts_where', 'members_exclude_protected_posts_from_rest_query', 10, 2 );

# Filter protected posts from being returned in the REST API.
add_filter( 'posts_results', 'members_filter_protected_posts_for_rest', 10, 2 );

/**
 * Excludes comments on protected posts from REST comment collections.
 *
 * The front end blocks the whole comment template on protected posts, but the REST
 * comments controller queries with WP_Comment_Query — untouched by the posts_where /
 * posts_results filters — and renders bodies through `comment_text`, not the
 * `get_comment_text` filter this plugin protects. Without this, GET /wp/v2/comments?post=N
 * returns the full discussion of a role-protected post to anonymous visitors.
 *
 * @since 3.2.25
 * @access public
 * @param  array            $args     WP_Comment_Query arguments.
 * @param  \WP_REST_Request $request  REST request object.
 * @return array
 */
function members_exclude_protected_post_comments_from_rest( $args, $request ) {

	if ( ! members_content_permissions_enabled() || ! members_is_hidden_protected_posts_enabled() || current_user_can( 'restrict_content' ) ) {
		return $args;
	}

	$hidden = members_get_hidden_protected_post_ids();

	if ( empty( $hidden ) ) {
		return $args;
	}

	$not_in = isset( $args['post__not_in'] ) ? array_map( 'intval', (array) $args['post__not_in'] ) : array();

	$args['post__not_in'] = array_values( array_unique( array_merge( $not_in, $hidden ) ) );

	return $args;
}

# Exclude comments on protected posts from REST comment collections.
add_filter( 'rest_comment_query', 'members_exclude_protected_post_comments_from_rest', 10, 2 );

/**
 * Denies single-comment REST reads for comments on posts the user cannot view.
 *
 * Collections are excluded by members_exclude_protected_post_comments_from_rest(); this
 * covers GET /wp/v2/comments/<id> and acts as defense in depth for embedded responses.
 *
 * @since 3.2.25
 * @access public
 * @param  \WP_REST_Response|mixed  $response  REST response object.
 * @param  \WP_Comment              $comment   Comment object.
 * @param  \WP_REST_Request         $request   REST request object.
 * @return \WP_REST_Response|\WP_Error|mixed
 */
function members_hide_protected_post_comment_in_rest( $response, $comment, $request ) {

	if ( ! members_content_permissions_enabled() || ! members_is_hidden_protected_posts_enabled() || ! $comment instanceof \WP_Comment ) {
		return $response;
	}

	$post_id = (int) $comment->comment_post_ID;

	if ( ! $post_id || members_current_user_can_manage_post_content_permissions( $post_id ) ) {
		return $response;
	}

	// Same source of truth as the collection filter, so a comment that passed rest_comment_query
	// is never turned into a WP_Error here — which prepare_response_for_collection() would
	// otherwise embed as a garbled collection item.
	if ( ! members_is_post_hidden_from_current_user_in_rest( $post_id ) ) {
		return $response;
	}

	// Match core's WP_REST_Comments_Controller::get_comment() invalid-ID error verbatim (no text
	// domain: core's own translation applies), so a hidden comment is indistinguishable from a
	// nonexistent one — the same non-enumerable 404 the single-item post path returns.
	return new \WP_Error(
		'rest_comment_invalid_id',
		__( 'Invalid comment ID.' ),
		array( 'status' => 404 )
	);
}

# Deny single-comment REST reads on protected posts.
add_filter( 'rest_prepare_comment', 'members_hide_protected_post_comment_in_rest', 10, 3 );

/**
 * Denies single-item REST reads of hidden protected posts (GET /wp/v2/<type>/<id>).
 *
 * Collections are excluded at the query level, but a single-item GET fetches via get_post()
 * with no WP_Query, and core's read check only inspects post status — so a hidden post would
 * return 200 with its title/slug/date/author, enabling ID enumeration.
 *
 * This runs on rest_request_before_callbacks rather than rest_prepare_{$post_type}: returning
 * a WP_Error from rest_prepare fatals, because WP_REST_Posts_Controller::get_item() calls
 * $response->link_header() on the prepared value (which WP_Error does not implement). Returning
 * a WP_Error here short-circuits before the callback runs (see WP_REST_Server::respond_to_request),
 * yielding a clean 404 identical to core's invalid-ID response so a hidden post is
 * indistinguishable from a nonexistent one. Covers every post type via the controller instance
 * check (including attachments, whose controller extends WP_REST_Posts_Controller).
 *
 * @since 3.2.25
 * @access public
 * @param  mixed            $response  Current response; a WP_Error short-circuits the callback.
 * @param  array            $handler   Matched route handler.
 * @param  \WP_REST_Request $request   REST request object.
 * @return mixed
 */
function members_deny_hidden_post_single_rest_read( $response, $handler, $request ) {

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	if ( ! members_content_permissions_enabled() || ! members_is_hidden_protected_posts_enabled() ) {
		return $response;
	}

	$callback = isset( $handler['callback'] ) ? $handler['callback'] : null;

	if ( ! is_array( $callback ) || empty( $callback[0] ) || ! ( $callback[0] instanceof \WP_REST_Posts_Controller ) ) {
		return $response;
	}

	// HEAD falls back to the GET (get_item) callback in core but reports its own method, so it
	// must be denied too — otherwise HEAD /wp/v2/<type>/<id> leaks a hidden post's existence and
	// permalink (an enumeration oracle).
	if ( 'get_item' !== ( isset( $callback[1] ) ? $callback[1] : '' ) || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
		return $response;
	}

	$post_id = (int) $request['id'];

	if ( ! $post_id || members_current_user_can_manage_post_content_permissions( $post_id ) ) {
		return $response;
	}

	if ( ! members_is_post_hidden_from_current_user_in_rest( $post_id ) ) {
		return $response;
	}

	return new \WP_Error(
		'rest_post_invalid_id',
		__( 'Invalid post ID.' ),
		array( 'status' => 404 )
	);
}

# Deny single-item REST reads of hidden protected posts (before the controller callback runs).
add_filter( 'rest_request_before_callbacks', 'members_deny_hidden_post_single_rest_read', 10, 3 );
