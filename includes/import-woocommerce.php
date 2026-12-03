<?php
/**
 * WooCommerce on import: the global attributes (pa_*) the file's terms and
 * products use are created before the importer handles them, from the
 * definition the terms carry (`_eizport_attribute`) or from the taxonomy's
 * name; and when the import ends, the imported products are saved the way
 * WooCommerce does (lookup table, transients). WooCommerce registers
 * attributes on import only in wp-admin and WP-CLI; a Playground .zip is
 * imported in a plain request. Loaded by the plugin and appended to the
 * temporary must-use plugin of a Playground .zip (playground-media.php): no
 * namespace, no other files. Does nothing without WooCommerce.
 *
 * @package Eizport
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'eizport_wc_attributes_from_terms' ) ) {
	/**
	 * Whether a taxonomy is a global product attribute's (pa_*).
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	function eizport_wc_is_attribute_taxonomy( $taxonomy ) {
		return 0 === strpos( (string) $taxonomy, 'pa_' ) && strlen( (string) $taxonomy ) > 3;
	}

	/**
	 * `wp_import_terms`: creates the global attributes the terms belong to
	 * that this site lacks, from the definition they carry (or from the
	 * taxonomy's name, for a file without it), and drops that meta.
	 *
	 * @param array $terms Terms from the WXR.
	 * @return array
	 */
	function eizport_wc_attributes_from_terms( $terms ) {
		if ( ! is_array( $terms ) || ! function_exists( 'wc_create_attribute' ) ) {
			return $terms;
		}
		$definitions = array();
		foreach ( $terms as $index => $term ) {
			$taxonomy = (string) ( $term['term_taxonomy'] ?? '' );
			if ( ! eizport_wc_is_attribute_taxonomy( $taxonomy ) ) {
				continue;
			}
			$definitions[ $taxonomy ] = $definitions[ $taxonomy ] ?? array();
			$meta                     = array();
			foreach ( (array) ( $term['termmeta'] ?? array() ) as $row ) {
				if ( '_eizport_attribute' === ( $row['key'] ?? '' ) ) {
					$decoded                  = json_decode( (string) ( $row['value'] ?? '' ), true );
					$definitions[ $taxonomy ] = is_array( $decoded ) ? $decoded : $definitions[ $taxonomy ];
				} else {
					$meta[] = $row;
				}
			}
			$terms[ $index ]['termmeta'] = $meta;
		}
		foreach ( $definitions as $taxonomy => $definition ) {
			eizport_wc_ensure_attribute( $taxonomy, $definition );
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
	function eizport_wc_attributes_from_posts( $posts ) {
		if ( ! function_exists( 'wc_create_attribute' ) ) {
			return $posts;
		}
		foreach ( is_array( $posts ) ? $posts : array() as $post ) {
			foreach ( (array) ( $post['terms'] ?? array() ) as $term ) {
				if ( eizport_wc_is_attribute_taxonomy( (string) ( $term['domain'] ?? '' ) ) ) {
					eizport_wc_ensure_attribute( (string) $term['domain'] );
				}
			}
		}

		return $posts;
	}

	/**
	 * Makes a global attribute exist and its taxonomy registered for this
	 * request (WooCommerce registers them on `init`). One this site already
	 * has (same slug) is kept as it is.
	 *
	 * @param string $taxonomy   Attribute taxonomy (pa_*).
	 * @param array  $definition `name`, `type`, `order_by`, `has_archives`, as the export gives them.
	 * @return bool Whether the taxonomy exists now.
	 */
	function eizport_wc_ensure_attribute( $taxonomy, $definition = array() ) {
		if ( ! eizport_wc_is_attribute_taxonomy( $taxonomy ) || ! function_exists( 'wc_create_attribute' ) ) {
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
	 * When an import ends, saves each imported product (and variation) the
	 * way WooCommerce does, which fills its lookup table
	 * (wc_product_meta_lookup) and clears its transients: the importer
	 * inserts posts directly.
	 *
	 * @param array|null $posts Old post ID => new (default: the importer's).
	 * @return int How many products were saved.
	 */
	function eizport_wc_refresh_imported_products( $posts = null ) {
		$importer = $GLOBALS['wp_import'] ?? null;
		$posts    = is_array( $posts ) ? $posts : ( is_object( $importer ) ? (array) $importer->processed_posts : array() );
		if ( ! function_exists( 'wc_get_product' ) || ! class_exists( 'WC_Data_Store' ) ) {
			return 0;
		}
		$saved = 0;
		$store = WC_Data_Store::load( 'product' );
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

	// Before the importer handles terms and posts, and before WooCommerce's own registration (wp_import_posts, 100), which runs only in wp-admin and WP-CLI.
	add_filter( 'wp_import_terms', 'eizport_wc_attributes_from_terms', 5 );
	add_filter( 'wp_import_posts', 'eizport_wc_attributes_from_posts', 5 );
	add_action( 'import_end', 'eizport_wc_refresh_imported_products', 20 );
}
