<?php
/**
 * WooCommerce compatibility, through the plugin's hooks only: its pages
 * (shop, cart, checkout, my account, terms) as linked options, a
 * "WooCommerce pages" group, its version options never exported,
 * product galleries as media used, and the global product attributes
 * carried with their terms and created on import.
 *
 * It is what WooCommerce itself could ship: hooked to
 * `eizport_register_compat`, so another copy (WooCommerce's own) replaces
 * it with
 *
 *     remove_action( 'eizport_register_compat', 'Eizport\Compat\WooCommerce\register' );
 *
 * @package Eizport
 */

namespace Eizport\Compat\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce's page options and their roles.
 *
 * @return array<string, string> Option => role.
 */
function pages() {
	return array(
		'woocommerce_shop_page_id'      => __( 'Shop page', 'eizport' ),
		'woocommerce_cart_page_id'      => __( 'Cart page', 'eizport' ),
		'woocommerce_checkout_page_id'  => __( 'Checkout page', 'eizport' ),
		'woocommerce_myaccount_page_id' => __( 'My account page', 'eizport' ),
		'woocommerce_terms_page_id'     => __( 'Terms and conditions page', 'eizport' ),
	);
}

/**
 * Hooks the compatibility, when WooCommerce is active.
 */
function register() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	add_filter( 'eizport_linked_options', __NAMESPACE__ . '\linked_options' );
	add_filter( 'eizport_option_groups', __NAMESPACE__ . '\option_groups' );
	add_filter( 'eizport_denied_options', __NAMESPACE__ . '\denied_options' );
	add_filter( 'eizport_media_used', __NAMESPACE__ . '\media_used', 10, 2 );
	add_filter( 'eizport_term_media', __NAMESPACE__ . '\term_media' );
	add_action( 'import_end', __NAMESPACE__ . '\refresh_imported_products', 20 );
	add_filter( 'eizport_suggested_items', __NAMESPACE__ . '\suggested_products', 10, 2 );
	add_action( 'export_wp', __NAMESPACE__ . '\reviews_to_export' );
	add_filter( 'eizport_term_meta_xml', __NAMESPACE__ . '\attribute_meta_xml', 10, 2 );
	add_action( 'export_wp', __NAMESPACE__ . '\attribute_terms_to_export' );
	// Before the importer handles terms and posts, and before WooCommerce's own registration (wp_import_posts, 100), which runs only in wp-admin and WP-CLI.
	add_filter( 'wp_import_terms', __NAMESPACE__ . '\attributes_from_terms', 5 );
	add_filter( 'wp_import_posts', __NAMESPACE__ . '\attributes_from_posts', 5 );
}

/**
 * The term meta that carries a global attribute's definition (label, type,
 * ordering, archives) with its terms: WooCommerce keeps it in its own table,
 * which the WXR doesn't hold. Read and dropped on import.
 */
const ATTRIBUTE_META = '_eizport_attribute';

/**
 * Whether a taxonomy is a global product attribute's (pa_*).
 *
 * @param string $taxonomy Taxonomy.
 * @return bool
 */
function is_attribute_taxonomy( $taxonomy ) {
	return 0 === strpos( (string) $taxonomy, 'pa_' ) && strlen( (string) $taxonomy ) > 3;
}

/**
 * A global attribute's definition, as wc_create_attribute() takes it.
 *
 * @param string $taxonomy Attribute taxonomy (pa_*).
 * @return array{name: string, type: string, order_by: string, has_archives: bool}|null
 */
function attribute_definition( $taxonomy ) {
	$id        = is_attribute_taxonomy( $taxonomy ) ? (int) wc_attribute_taxonomy_id_by_name( $taxonomy ) : 0;
	$attribute = $id ? wc_get_attribute( $id ) : null;
	if ( ! $attribute ) {
		return null;
	}

	return array(
		'name'         => (string) $attribute->name,
		'type'         => (string) $attribute->type,
		'order_by'     => (string) $attribute->order_by,
		'has_archives' => (bool) $attribute->has_archives,
	);
}

/**
 * An attribute term's definition meta, for Terms\xml().
 *
 * @param string   $xml  XML so far.
 * @param \WP_Term $term Term.
 * @return string
 */
function attribute_meta_xml( $xml, $term ) {
	$definition = $term instanceof \WP_Term ? attribute_definition( $term->taxonomy ) : null;
	if ( ! $definition || ! function_exists( 'wxr_cdata' ) ) {
		return $xml;
	}

	return $xml . "\t\t<wp:termmeta>\n\t\t\t<wp:meta_key>" . wxr_cdata( ATTRIBUTE_META ) . "</wp:meta_key>\n\t\t\t<wp:meta_value>" . wxr_cdata( (string) wp_json_encode( $definition ) ) . "</wp:meta_value>\n\t\t</wp:termmeta>\n";
}

/**
 * When core prints the terms itself ("All content", or the Products type
 * alone, which prints none), prints the attributes' terms again with their
 * definition: the importer keeps the first of a term printed twice.
 * Exports of chosen types already go through Terms\xml().
 *
 * @param array $args Export args.
 */
function attribute_terms_to_export( $args ) {
	if ( isset( $args['eizport_types'] ) || ! in_array( $args['content'] ?? 'all', array( 'all', 'product' ), true ) ) {
		return;
	}
	add_action(
		'rss2_head',
		function () {
			// rss2_head also runs for feeds: only inside export_wp(), which declares wxr_cdata().
			if ( ! function_exists( 'wxr_cdata' ) ) {
				return;
			}
			$terms = array();
			foreach ( wc_get_attribute_taxonomy_names() as $taxonomy ) {
				$found = taxonomy_exists( $taxonomy ) ? get_terms(
					array(
						'taxonomy'   => $taxonomy,
						'hide_empty' => false,
					)
				) : array();
				if ( $found && ! is_wp_error( $found ) ) {
					$terms[ $taxonomy ] = $found;
				}
			}
			echo \Eizport\Terms\xml( $terms ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML printed by core's wxr_*() helpers.
		}
	);
}

/**
 * `wp_import_terms`: creates the global attributes the terms belong to that
 * this site lacks, from the definition they carry (or from the taxonomy's
 * name, for a file without it), and drops that meta.
 *
 * @param array $terms Terms from the WXR.
 * @return array
 */
function attributes_from_terms( $terms ) {
	if ( ! is_array( $terms ) ) {
		return $terms;
	}
	$definitions = array();
	foreach ( $terms as $index => $term ) {
		$taxonomy = (string) ( $term['term_taxonomy'] ?? '' );
		if ( ! is_attribute_taxonomy( $taxonomy ) ) {
			continue;
		}
		$definitions[ $taxonomy ] = $definitions[ $taxonomy ] ?? array();
		$meta                     = array();
		foreach ( (array) ( $term['termmeta'] ?? array() ) as $row ) {
			if ( ATTRIBUTE_META === ( $row['key'] ?? '' ) ) {
				$decoded                  = json_decode( (string) ( $row['value'] ?? '' ), true );
				$definitions[ $taxonomy ] = is_array( $decoded ) ? $decoded : $definitions[ $taxonomy ];
			} else {
				$meta[] = $row;
			}
		}
		$terms[ $index ]['termmeta'] = $meta;
	}
	foreach ( $definitions as $taxonomy => $definition ) {
		ensure_attribute( $taxonomy, $definition );
	}

	return $terms;
}

/**
 * `wp_import_posts`: creates the global attributes the products' terms
 * belong to that are still missing (a file that only names them on its
 * items), from the taxonomy's name.
 *
 * @param array $posts Posts from the WXR.
 * @return array
 */
function attributes_from_posts( $posts ) {
	foreach ( is_array( $posts ) ? $posts : array() as $post ) {
		foreach ( (array) ( $post['terms'] ?? array() ) as $term ) {
			if ( is_attribute_taxonomy( (string) ( $term['domain'] ?? '' ) ) ) {
				ensure_attribute( (string) $term['domain'] );
			}
		}
	}

	return $posts;
}

/**
 * Makes a global attribute exist and its taxonomy registered for this
 * request (WooCommerce registers them on `init`). One this site already has
 * (same slug) is kept as it is.
 *
 * @param string $taxonomy   Attribute taxonomy (pa_*).
 * @param array  $definition `name`, `type`, `order_by`, `has_archives`, as attribute_definition() gives them.
 * @return bool Whether the taxonomy exists now.
 */
function ensure_attribute( $taxonomy, $definition = array() ) {
	if ( ! is_attribute_taxonomy( $taxonomy ) || ! function_exists( 'wc_create_attribute' ) ) {
		return false;
	}
	if ( taxonomy_exists( $taxonomy ) ) {
		return true;
	}
	$slug = wc_attribute_taxonomy_slug( $taxonomy );
	if ( ! wc_attribute_taxonomy_id_by_name( $taxonomy ) ) {
		$type     = (string) ( $definition['type'] ?? '' );
		$order_by = (string) ( $definition['order_by'] ?? '' );
		$name     = sanitize_text_field( (string) ( $definition['name'] ?? '' ) );
		$created  = wc_create_attribute(
			array(
				'name'         => '' !== $name ? $name : $slug,
				'slug'         => $slug,
				'type'         => array_key_exists( $type, wc_get_attribute_types() ) ? $type : 'select',
				'order_by'     => in_array( $order_by, array( 'menu_order', 'name', 'name_num', 'id' ), true ) ? $order_by : 'menu_order',
				'has_archives' => ! empty( $definition['has_archives'] ),
			)
		);
		if ( is_wp_error( $created ) ) {
			return false;
		}
	}

	// As WooCommerce registers them (WC_Post_Types::register_taxonomies()), enough for the import.
	// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hooks.
	$objects = apply_filters( 'woocommerce_taxonomy_objects_' . $taxonomy, array( 'product' ) );
	$args    = apply_filters(
		'woocommerce_taxonomy_args_' . $taxonomy,
		array(
			'hierarchical' => true,
			'show_ui'      => false,
			'query_var'    => true,
			'rewrite'      => false,
		)
	);
	// phpcs:enable
	register_taxonomy( $taxonomy, $objects, $args );

	return taxonomy_exists( $taxonomy );
}

/**
 * Leaves out of the WXR the product reviews the export didn't choose, when
 * it says which (`eizport_reviews` in export_wp()'s args: comment IDs);
 * without it, every review of the products exported goes, as WordPress
 * does. export_wp() has no filter for a post's comments, so its query
 * gets one more condition through `query`, as Selection\limit_query()
 * does for the posts.
 *
 * @param array $args Export args.
 */
function reviews_to_export( $args ) {
	if ( ! isset( $args['eizport_reviews'] ) ) {
		return;
	}
	add_filter( 'query', review_filter( (array) $args['eizport_reviews'] ) );
}

/**
 * The `query` filter that keeps only these reviews in export_wp()'s
 * comments query.
 *
 * @param int[] $ids Review (comment) IDs to keep.
 * @return callable
 */
function review_filter( $ids ) {
	$keep = implode( ',', array_merge( array( 0 ), array_map( 'absint', $ids ) ) );

	return function ( $query ) use ( $keep ) {
		global $wpdb;

		// "SELECT * FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_approved <> 'spam'" in export_wp().
		if ( ! preg_match( '/^SELECT \* FROM ' . preg_quote( $wpdb->comments, '/' ) . ' WHERE comment_post_ID = \d+ AND comment_approved <> \'spam\'$/', $query ) ) {
			return $query;
		}

		return $query . " AND ( comment_type <> 'review' OR comment_ID IN ( {$keep} ) )";
	};
}

/**
 * A page of the approved product reviews, for lists: searched, with only
 * the ones asked for (`include`).
 *
 * @param array $input `search`, `page`, `per_page` (1–100), `include`.
 * @return array{items: array, total: int, total_pages: int}
 */
function reviews_page( $input ) {
	$per_page = min( 100, max( 1, (int) ( $input['per_page'] ?? 20 ) ) );
	$query    = array(
		'post_type' => 'product',
		'type'      => 'review',
		'status'    => 'approve',
		'search'    => (string) ( $input['search'] ?? '' ),
	);
	if ( isset( $input['include'] ) ) {
		// None asked for, none listed (comment__in ignores an empty list).
		$query['comment__in'] = array_merge( array( 0 ), array_map( 'absint', (array) $input['include'] ) );
	}
	$total    = (int) get_comments( array_merge( $query, array( 'count' => true ) ) );
	$comments = get_comments(
		array_merge(
			$query,
			array(
				'number' => $per_page,
				'offset' => ( max( 1, (int) ( $input['page'] ?? 1 ) ) - 1 ) * $per_page,
			)
		)
	);

	return array(
		'items'       => array_map(
			function ( $comment ) {
				return array(
					'id'            => (int) $comment->comment_ID,
					'author'        => $comment->comment_author,
					'product'       => (int) $comment->comment_post_ID,
					'product_title' => get_the_title( (int) $comment->comment_post_ID ),
					'rating'        => (int) get_comment_meta( (int) $comment->comment_ID, 'rating', true ),
					'excerpt'       => wp_trim_words( wp_strip_all_tags( $comment->comment_content ), 20 ),
					'date'          => mysql_to_rfc3339( $comment->comment_date ),
				);
			},
			$comments
		),
		'total'       => $total,
		'total_pages' => (int) ceil( $total / $per_page ),
	);
}

/**
 * The products a post's content shows: Hand-picked Products
 * ("products"), Single Product and Featured Product ("productId"), Product
 * Collection's hand-picked ones ("woocommerceHandPickedProducts") and the
 * [products ids="…"] shortcode.
 *
 * @param string $content Post content.
 * @return int[] Product IDs.
 */
function products_in_content( $content ) {
	$ids = array();
	if ( preg_match_all( '/"(?:products|woocommerceHandPickedProducts)":\[([\d,\s"]*)\]/', $content, $lists ) ) {
		foreach ( $lists[1] as $list ) {
			$ids = array_merge( $ids, array_map( 'intval', preg_split( '/[^\d]+/', $list, -1, PREG_SPLIT_NO_EMPTY ) ) );
		}
	}
	if ( preg_match_all( '/"productId":"?(\d+)/', $content, $single ) ) {
		$ids = array_merge( $ids, array_map( 'intval', $single[1] ) );
	}
	if ( preg_match_all( '/\[products\b[^\]]*\bids="([\d,\s]+)"/', $content, $shortcodes ) ) {
		foreach ( $shortcodes[1] as $list ) {
			$ids = array_merge( $ids, array_map( 'intval', preg_split( '/[^\d]+/', $list, -1, PREG_SPLIT_NO_EMPTY ) ) );
		}
	}

	return array_values(
		array_filter(
			array_unique( $ids ),
			function ( $id ) {
				return 'product' === get_post_type( $id ) && 'publish' === get_post_status( $id );
			}
		)
	);
}

/**
 * Suggests the products a post's content shows.
 *
 * @param int[]    $suggested Post IDs.
 * @param \WP_Post $post      Post.
 * @return int[]
 */
function suggested_products( $suggested, $post ) {
	return array_merge( (array) $suggested, products_in_content( (string) $post->post_content ) );
}

/**
 * A product's gallery images go with it.
 *
 * @param int[]    $used Attachment IDs.
 * @param \WP_Post $post Post.
 * @return int[]
 */
function media_used( $used, $post ) {
	if ( 'product' === $post->post_type || 'product_variation' === $post->post_type ) {
		$used = array_merge( $used, array_map( 'absint', array_filter( explode( ',', (string) get_post_meta( $post->ID, '_product_image_gallery', true ) ) ) ) );
	}
	// Its categories' images (thumbnail_id), mapped on import (term_media()).
	if ( 'product' === $post->post_type ) {
		foreach ( wp_get_post_terms( $post->ID, 'product_cat', array( 'fields' => 'ids' ) ) as $term_id ) {
			$used[] = (int) get_term_meta( (int) $term_id, 'thumbnail_id', true );
		}
	}

	return array_values( array_filter( $used ) );
}

/**
 * Product categories keep their image's ID in thumbnail_id.
 *
 * @param array<string, string[]> $keys Taxonomy => meta keys.
 * @return array<string, string[]>
 */
function term_media( $keys ) {
	$keys['product_cat'] = array_merge( (array) ( $keys['product_cat'] ?? array() ), array( 'thumbnail_id' ) );

	return $keys;
}

/**
 * When an import ends, saves each imported product (and variation) the way
 * WooCommerce does, which fills its lookup table (wc_product_meta_lookup)
 * and clears its transients: the importer inserts posts directly.
 *
 * @param array|null $posts Old post ID => new (default: the importer's).
 * @return int How many products were saved.
 */
function refresh_imported_products( $posts = null ) {
	$importer = $GLOBALS['wp_import'] ?? null;
	$posts    = is_array( $posts ) ? $posts : ( is_object( $importer ) ? (array) $importer->processed_posts : array() );
	if ( ! function_exists( 'wc_get_product' ) ) {
		return 0;
	}
	$saved = 0;
	$store = \WC_Data_Store::load( 'product' );
	// WooCommerce 10.8+ refreshes a row on request; save() alone only does when a lookup prop changed.
	$refresh = method_exists( $store->get_current_class_name(), 'refresh_product_lookup_table' ); // The store forwards calls to this class.
	foreach ( array_unique( array_map( 'intval', $posts ) ) as $id ) {
		if ( ! in_array( get_post_type( $id ), array( 'product', 'product_variation' ), true ) ) {
			continue;
		}
		$product = wc_get_product( $id );
		if ( $product ) {
			$product->save();
			if ( $refresh ) {
				$store->refresh_product_lookup_table( $id );
			}
			++$saved;
		}
	}
	if ( $saved && ! $refresh && function_exists( 'wc_update_product_lookup_tables' ) ) {
		// Older WooCommerce: rebuild the tables in the background.
		wc_update_product_lookup_tables();
	}

	return $saved;
}

/**
 * Adds WooCommerce's pages to the linked options.
 *
 * @param array $linked Linked options.
 * @return array
 */
function linked_options( $linked ) {
	foreach ( pages() as $option => $label ) {
		$linked[ $option ] = array( 'label' => $label );
	}

	return $linked;
}

/**
 * Adds the "WooCommerce pages" group.
 *
 * @param array $groups Groups of options.
 * @return array
 */
function option_groups( $groups ) {
	$groups['woocommerce'] = array(
		'label'   => __( 'WooCommerce pages: shop, cart, checkout, my account, terms', 'eizport' ),
		'options' => array_keys( pages() ),
	);

	return $groups;
}

/**
 * WooCommerce's versions describe this site's database: never exported.
 *
 * @param string[] $names Option names.
 * @return string[]
 */
function denied_options( $names ) {
	return array_merge( $names, array( 'woocommerce_version', 'woocommerce_db_version' ) );
}
