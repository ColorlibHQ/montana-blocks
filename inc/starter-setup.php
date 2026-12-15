<?php
/** Starter setup adapter. All changes happen on explicit import. */
defined( 'ABSPATH' ) || exit;

const MONTANA_SETUP_OPTION          = MONTANA_SETUP_FLAG;
const MONTANA_OFFER_OPTION          = 'montana_starter_offer';
const MONTANA_STARTER_EXTRA_OPTIONS = array();
const MONTANA_STARTER_DELETE_CHECKS = array( 'page', 'property', 'south_agent' );

function montana_starter_missing_requirement( $site ) {
	return false;
}

function montana_starter_variation( $site ) {
	return montana_compose_variation( $site['colors'], $site['type'] );
}

function montana_starter_preview_notice() {
	return __( 'Preview only. Links and forms are disabled. Nothing has been saved.', 'montana' );
}

function montana_can_build() {
	return current_user_can( 'edit_theme_options' ) && current_user_can( 'manage_options' ) && current_user_can( 'publish_pages' );
}

function montana_starter_assets() {
	wp_enqueue_style( 'montana-starter', get_parent_theme_file_uri( 'assets/starter.css' ), array(), MONTANA_VERSION );
}

function montana_starter_stylesheet() {
	if ( get_option( MONTANA_STARTER_OPTION ) ) {
		montana_starter_assets();
	}
}
add_action( 'wp_enqueue_scripts', 'montana_starter_stylesheet', 30 );
add_action( 'enqueue_block_assets', 'montana_starter_stylesheet', 30 );

/** Read a single plain-text value even if a malformed form submitted arrays. */
function montana_starter_field( $values, $name, $fallback = '' ) {
	return isset( $values[ $name ] ) && is_string( $values[ $name ] ) && '' !== trim( $values[ $name ] )
		? sanitize_text_field( $values[ $name ] ) : $fallback;
}

function montana_prepare_starter_choices( $site, $brand ) {
	// No pattern expansion, disk reads or registration on ordinary front-end requests.
	montana_register_starter_sections();
	$pages = montana_prepare_starter( $site );
	if ( is_wp_error( $pages ) ) {
		return $pages;
	}
	$site['one_page'] = 'one' === ( $brand['layout'] ?? '' );
	if ( $site['one_page'] && ! $site['pages'] ) {
		return new WP_Error( 'montana_pages', __( 'This starter has no supporting sections.', 'montana' ) );
	}
	// An off-site action is optional. The local enquiry page stays in navigation.
	$site['cta']      = montana_starter_field( $brand, 'cta', $site['cta'] );
	$site['headline'] = montana_starter_field( $brand, 'headline', $site['headline'] );
	$site['summary']  = montana_starter_field( $brand, 'summary', $site['summary'] );
	$site['url']      = esc_url_raw( montana_starter_field( $brand, 'url' ), array( 'https', 'http' ) );
	if ( ! empty( $brand['url'] ) && ( ! $site['url'] || ! wp_parse_url( $site['url'], PHP_URL_HOST ) ) ) {
		return new WP_Error( 'montana_destination', __( 'Enter a complete web address or leave the action URL empty.', 'montana' ) );
	}
	foreach ( array( 'colors', 'type' ) as $part ) {
		$name = montana_starter_field( $brand, $part );
		if ( $name && isset( montana_starter_styles( $part )[ $name ] ) ) {
			$site[ $part ] = $name;
		}
	}
	foreach ( $site['items'] as $i => $item ) {
		$site['items'][ $i ][0] = montana_starter_field( $brand, 'item' . $i, $item[0] );
		$site['items'][ $i ][1] = montana_starter_field( $brand, 'detail' . $i, $item[1] );
	}
	$site['anchors'] = array_map( static function ( $page ) {
		return $page['title'];
	}, $site['pages'] );
	foreach ( $pages as $key => $unused ) {
		$content = montana_starter_section( $site, $key );
		$pages[ $key ] = montana_lock_starter_sections( $content );
	}
	if ( $site['one_page'] ) {
		$pages = array( 'home' => implode( "\n\n", $pages ) );
	}
	return array( 'site' => $site, 'pages' => $pages );
}

function montana_starter_styles( $part ) {
	$folder = 'colors' === $part ? 'colors' : 'typography';
	$styles = array();
	foreach ( (array) glob( get_parent_theme_file_path( 'styles/' . $folder . '/*.json' ) ) as $file ) {
		$data = wp_json_file_decode( $file, array( 'associative' => true ) );
		if ( isset( $data['title'] ) ) {
			$styles[ basename( $file, '.json' ) ] = $data['title'];
		}
	}
	return $styles;
}

function montana_starter_save_brand( $brand, $draft ) {
	$title = montana_starter_field( $brand, 'title' );
	if ( $title ) {
		update_option( 'blogname', $title );
	}
	if ( ! empty( $brand['logo'] ) ) {
		$logo = absint( $brand['logo'] );
		if ( ! wp_attachment_is_image( $logo ) || ! current_user_can( 'edit_post', $logo ) ) {
			return new WP_Error( 'montana_logo', __( 'Choose an image you can edit in the Media Library.', 'montana' ) );
		}
		set_theme_mod( 'custom_logo', $logo );
	}
	return true;
}

function montana_starter_destination( $role, $created ) {
	if ( isset( $created[ $role ] ) ) {
		return get_permalink( $created[ $role ] );
	}
	return home_url( '/#cl-' . $role );
}

function montana_starter_resolve( $markup, $site, $created ) {
	foreach ( array( 'action' => 'contact', 'catalog' => 'catalog', 'story' => 'story' ) as $token => $role ) {
		$url = 'action' === $token && $site['url'] ? $site['url'] : montana_starter_destination( $role, $created );
		$markup = str_replace( 'href="#cl-' . $token . '"', 'href="' . esc_url( $url ) . '"', $markup );
	}
	return $markup;
}

function montana_starter_menu_items( $site, $created ) {
	$items = '';
	foreach ( $site['anchors'] as $role => $label ) {
		$link = array( 'label' => $label, 'url' => montana_starter_destination( $role, $created ) );
		if ( isset( $created[ $role ] ) ) {
			$link += array( 'id' => $created[ $role ], 'kind' => 'post-type', 'type' => 'page' );
		}
		$items .= '<!-- wp:navigation-link ' . serialize_block_attributes( $link ) . ' /-->';
	}
	return $items;
}

function montana_build_starter_site( $slug, $site, $pages ) {
	$ids = array();
	foreach ( $pages as $role => $content ) {
		$title = 'home' === $role ? $site['title'] : $site['pages'][ $role ]['title'];
		$id = wp_insert_post( wp_slash( array(
			'post_type'      => 'page',
			'post_status'    => 'publish',
			'post_title'     => $title,
			'post_content'   => $content,
			'page_template'  => 'page-no-title',
			'comment_status' => 'closed',
		) ), true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$ids[ $role ] = $id;
	}
	foreach ( $ids as $role => $id ) {
		$markup = montana_starter_resolve( $pages[ $role ], $site, $ids );
		if ( $markup !== $pages[ $role ] ) {
			$result = wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( $markup ) ), true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
	}
	$nav = wp_insert_post( array(
		'post_type'    => 'wp_navigation',
		'post_status'  => 'publish',
		'post_title'   => $site['title'],
		'post_content' => wp_slash( montana_starter_menu_items( $site, $ids ) ),
	), true );
	if ( is_wp_error( $nav ) ) {
		return $nav;
	}
	update_option( MONTANA_STARTER_NAV_OPTION, $nav );
	$result = montana_apply_starter_styles( $site );
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	foreach ( array( 'header' => __( 'Header', 'montana' ), 'footer' => __( 'Footer', 'montana' ) ) as $role => $title ) {
		$content = montana_starter_resolve( montana_starter_section( $site, $role ), $site, $ids );
		$content = str_replace( '{"overlayMenu":"mobile"}', serialize_block_attributes( array( 'overlayMenu' => 'mobile', 'ref' => $nav ) ), $content );
		$result = montana_save_part( $role, $title, $content );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
	}
	$state = array( 'slug' => $slug, 'pages' => $ids, 'items' => $site['items'] );
	update_option( MONTANA_STARTER_OPTION, $state );
	update_option( MONTANA_SETUP_OPTION, 'starter' );
	update_option( 'page_on_front', $ids['home'] );
	update_option( 'show_on_front', 'page' );
	if ( get_option( MONTANA_STARTER_OPTION ) !== $state || (int) get_option( 'page_on_front' ) !== $ids['home'] ||
		'page' !== get_option( 'show_on_front' ) || (int) get_option( MONTANA_STARTER_NAV_OPTION ) !== $nav ) {
		return new WP_Error( 'montana_settings', __( 'Could not save your starter settings.', 'montana' ) );
	}
	return $ids;
}

/** Keep form choices in sync with native heading edits on the catalog page. */
function montana_starter_item_names() {
	$active = get_option( MONTANA_STARTER_OPTION, array() );
	if ( ! empty( $active['preview'] ) ) {
		return array_column( $active['items'], 0 );
	}
	if ( empty( $active['pages'] ) ) {
		return array();
	}
	$id = $active['pages']['catalog'] ?? $active['pages']['home'];
	$page = get_post( $id );
	if ( ! $page || 'publish' !== $page->post_status || $page->post_password ) {
		return array();
	}
	$names = array();
	$walk = static function ( $blocks ) use ( &$walk, &$names ) {
		foreach ( $blocks as $block ) {
			if ( 'core/heading' === $block['blockName'] && in_array( 'cl-item', explode( ' ', $block['attrs']['className'] ?? '' ), true ) ) {
				$name = sanitize_text_field( html_entity_decode( wp_strip_all_tags( $block['innerHTML'] ), ENT_QUOTES, 'UTF-8' ) );
				if ( '' !== $name ) {
					$names[] = $name;
				}
			}
			if ( $block['innerBlocks'] ) {
				$walk( $block['innerBlocks'] );
			}
		}
	};
	$walk( parse_blocks( $page->post_content ) );
	return $names;
}


function montana_starter_rooms( $rooms ) {
	$names = montana_starter_item_names();
	if ( $names ) {
		$rooms = array( '' => __( 'Any room', 'montana' ) );
		foreach ( $names as $i => $name ) {
			$rooms[ 'room-' . $i ] = $name;
		}
	}
	return $rooms;
}
add_filter( 'montana_room_options', 'montana_starter_rooms', 5 );

function montana_starter_samples_for_import( $slug, $site ) {
	return array();
}

function montana_add_samples( $rows, &$new ) {
	return true;
}
