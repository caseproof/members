<?php
/**
 * Block Class.
 *
 * Handles front-end output of blocks.
 *
 * @package   MembersBlockPermissions
 * @author    The MemberPress Team 
 * @copyright 2019, The MemberPress Team
 * @link      https://members-plugin.com/
 * @license   https://www.gnu.org/licenses/gpl-2.0.html GPL-2.0-or-later
 */
namespace Members\BlockPermissions;

defined('ABSPATH') || exit;
use WP_User;

/**
 * Block component class.
 *
 * @since  1.0.0
 * @access public
 */
class Block {

	/**
	 * Bootstraps the component.
	 *
	 * @since  1.0.0
	 * @access public
	 * @return void
	 */
	public function boot() {
		add_filter( 'render_block', [ $this, 'renderBlock' ], PHP_INT_MAX, 2 );
		add_filter( 'content_pagination', [ $this, 'removeHiddenBlocksFromExcerpt' ] );
	}

	/**
	 * Short-circuits block rendering on the front end if the user doesn't
	 * have permission view the block.
	 *
	 * @since  1.0.0
	 * @access public
	 * @param  string|null  $content  Returning anything other than null will short-circuit the block.
	 * @param  array        $block       The block data.
	 * @return mixed
	 */
	public function renderBlock( $content, $block ) {

		return $this->isHidden( $block ) ? $this->get_block_replacement_content( $block ) : $content;
	}

	/**
	 * Removes hidden blocks from the content that an automatic excerpt is built from. Core doesn't
	 * render wrapper blocks (Group, Columns) for an excerpt, only the blocks inside them, so
	 * `renderBlock()` never sees the permissions set on the wrapper.
	 *
	 * @since  3.3.9
	 * @access public
	 * @param  string[]  $pages  The post content, split into pages.
	 * @return string[]
	 */
	public function removeHiddenBlocksFromExcerpt( $pages ) {

		if ( is_admin() || ! doing_filter( 'get_the_excerpt' ) ) {
			return $pages;
		}

		foreach ( $pages as $i => $page ) {
			if ( str_contains( $page, '"blockPermissionsCondition"' ) ) {
				$pages[ $i ] = serialize_blocks( $this->removeHiddenBlocks( parse_blocks( $page ) ) );
			}
		}

		return $pages;
	}

	/**
	 * Empties the blocks that the user doesn't have permission to view, at any depth.
	 *
	 * @since  3.3.9
	 * @access protected
	 * @param  array[]  $blocks  Parsed blocks.
	 * @return array[]
	 */
	protected function removeHiddenBlocks( $blocks ) {

		foreach ( $blocks as $i => $block ) {
			if ( $this->isHidden( $block ) ) {
				$blocks[ $i ] = [ 'blockName' => null, 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => [] ];
			} else {
				$blocks[ $i ]['innerBlocks'] = $this->removeHiddenBlocks( $block['innerBlocks'] );
			}
		}

		return $blocks;
	}

	/**
	 * Checks whether the block is hidden from the current user.
	 *
	 * @since  3.3.9
	 * @access protected
	 * @param  array  $block  The block data.
	 * @return bool
	 */
	protected function isHidden( $block ) {

		// Bail if we're in the admin or there are no block attributes.
		if ( is_admin() || ! isset( $block['attrs'] ) ) {
			return false;
		}

		// Bail if there isn't a condition set.
		if ( ! isset( $block['attrs']['blockPermissionsCondition'] ) || ! $block['attrs']['blockPermissionsCondition'] ) {
			return false;
		}

		// Bail if there isn't a type set.
		if ( ! isset( $block['attrs']['blockPermissionsType'] ) || ! $block['attrs']['blockPermissionsType'] ) {
			return false;
		}

		// Gets the permissions type.
		$type = $block['attrs']['blockPermissionsType'];

		// These types show the block to some visitors and not others.
		if ( in_array( $type, [ 'user-status', 'role', 'cap' ], true ) && function_exists( 'members_do_not_cache_page' ) ) {
			members_do_not_cache_page( 'block_permissions' );
		}

		// Assume that we will render this block by default.
		$maybe_render = true;

		// Check the permission type to determine whether we will render
		// the block.
		if ( 'user-status' === $type ) {
			$maybe_render = $this->checkUserStatus( $block );
		} elseif ( 'role' === $type ) {
			$maybe_render = $this->checkRole( $block );
		} elseif ( 'cap' === $type ) {
			$maybe_render = $this->checkCap( $block );
		}

		return ! $maybe_render;
	}

	protected function get_block_replacement_content( $block ) {
		// Set to an empty string by default, which will short-
		// circuit the block output.
		$replacement_content = '';

		// Get the error message.
		$message = isset( $block['attrs']['blockPermissionsMessage'] )
		           ? $block['attrs']['blockPermissionsMessage']
			   : '';

		// Allow devs to overwrite the message.
   		$message = apply_filters(
   			'members/block/permissions/error/message',
			$message,
			$block
		);

		// Block attributes are stored by post authors, so don't trust their type.
		$message = is_scalar( $message ) ? (string) $message : '';

		// Check if there's an error message and use it if so.
		if ( $message ) {

			$class = apply_filters(
				'members/block/permissions/error/class',
				[ 'block-permissions-error' ],
				$block
			);

			$replacement_content = sprintf(
				'<div class="%s">%s</div>',
				esc_attr( join( ' ', $class ) ),
				wpautop( $message )
			);

			$replacement_content = apply_filters(
				'members/block/permissions/error',
				$replacement_content,
				$block
			);
		}

		return $replacement_content;
	}

	/**
	 * Determines whether to render the block based on user status.
	 *
	 * @since  1.0.0
	 * @access protected
	 * @param  array   $block  The block data.
	 * @return bool
	 */
	protected function checkUserStatus( $block ) {

		$maybe_render = true;
		$user_status  = false;

		if ( isset( $block['attrs']['blockPermissionsUserStatus'] ) && $block['attrs']['blockPermissionsUserStatus'] ) {
			$user_status = $block['attrs']['blockPermissionsUserStatus'];
		}

		// Bail if we don't have a user status.
		if ( ! $user_status ) {
			return $maybe_render;
		}

		$condition = $block['attrs']['blockPermissionsCondition'];

		if ( '=' === $condition ) {

			$maybe_render = false;

			if ( 'logged-in' === $user_status && is_user_logged_in() ) {
				$maybe_render = true;
			} elseif ( 'logged-out' === $user_status && ! is_user_logged_in() ) {
				$maybe_render = true;
			}

		} elseif ( '!=' === $condition ) {

			$maybe_render = true;

			if ( 'logged-in' === $user_status && is_user_logged_in() ) {
				$maybe_render = false;
			} elseif ( 'logged-out' === $user_status && ! is_user_logged_in() ) {
				$maybe_render = false;
			}
		}

		return $maybe_render;
	}

	/**
	 * Determines whether to render the block based on user role.
	 *
	 * @since  1.0.0
	 * @access protected
	 * @param  array   $block  The block data.
	 * @return bool
	 */
	protected function checkRole( $block ) {

		$maybe_render = true;
		$roles        = false;

		if ( isset( $block['attrs']['blockPermissionsRoles'] ) && is_array( $block['attrs']['blockPermissionsRoles'] ) && $block['attrs']['blockPermissionsRoles'] ) {
			$roles = $block['attrs']['blockPermissionsRoles'];
		}

		// Bail if we don't have any roles.
		if ( ! $roles ) {
			return $maybe_render;
		}

		$condition = $block['attrs']['blockPermissionsCondition'];

		if ( '=' === $condition ) {

			$maybe_render = false;

			if ( is_user_logged_in() ) {
				$user = new WP_User( get_current_user_id() );

				foreach ( (array) $user->roles as $role ) {

					if ( in_array( $role, $roles ) ) {
						$maybe_render = true;
						break;
					}
				}
			}

		} elseif ( '!=' === $condition ) {

			$maybe_render = true;

			if ( is_user_logged_in() ) {
				$user = new WP_User( get_current_user_id() );

				foreach ( (array) $user->roles as $role ) {

					if ( in_array( $role, $roles ) ) {
						$maybe_render = false;
						break;
					}
				}
			}
		}

		return $maybe_render;
	}

	/**
	 * Determines whether to render the block based on capability.
	 *
	 * @since  1.0.0
	 * @access protected
	 * @param  array   $block  The block data.
	 * @return bool
	 */
	protected function checkCap( $block ) {

		$maybe_render = true;
		$cap          = false;

		if ( isset( $block['attrs']['blockPermissionsCap'] ) && $block['attrs']['blockPermissionsCap'] ) {
			$cap = $block['attrs']['blockPermissionsCap'];
		}

		// Bail if we have no capability.
		if ( ! $cap ) {
			return $maybe_render;
		}

		$condition = $block['attrs']['blockPermissionsCondition'];

		// A non-string cap (stored outside the editor) is one nobody has, rather than a fatal error.
		$has_cap = is_string( $cap ) && current_user_can( $cap );

		if ( '=' === $condition ) {
			$maybe_render = $has_cap;
		} elseif ( '!=' === $condition ) {
			$maybe_render = ! $has_cap;
		}

		return $maybe_render;
	}
}
