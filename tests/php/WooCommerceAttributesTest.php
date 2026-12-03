<?php
/**
 * WooCommerce's global product attributes travel with their terms: the
 * export adds each attribute's definition to its terms, and the import
 * creates the attributes the site lacks before the importer handles terms
 * and posts, whatever runs it (REST, wp-admin, WP-CLI, a Playground .zip's
 * must-use plugin, without Eizport).
 *
 * Attributes and terms are made inside a transaction rolled back after each
 * test; the taxonomies registered are unregistered.
 *
 * @package Eizport
 */

namespace Eizport\Tests;

use Eizport\Compat\WooCommerce;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the importer's hooks, applied as it does.

/**
 * WooCommerce attributes tests.
 */
class WooCommerceAttributesTest extends Test_Case {

	/**
	 * Taxonomies registered by the test.
	 *
	 * @var string[]
	 */
	private $taxonomies = array( 'pa_eizshade', 'pa_eizfallback' );

	/**
	 * Skips without WooCommerce; opens the transaction.
	 */
	protected function set_up() {
		parent::set_up();
		if ( ! function_exists( 'wc_create_attribute' ) ) {
			$this->markTestSkipped( 'WooCommerce is needed.' );
		}
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test's transaction.
		require_once ABSPATH . 'wp-admin/includes/export.php';
	}

	/**
	 * Rolls it back and unregisters the taxonomies.
	 */
	protected function tear_down() {
		global $wpdb;
		if ( function_exists( 'wc_create_attribute' ) ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test's transaction.
			foreach ( $this->taxonomies as $taxonomy ) {
				if ( taxonomy_exists( $taxonomy ) ) {
					unregister_taxonomy( $taxonomy );
				}
			}
			delete_transient( 'wc_attribute_taxonomies' );
			wp_cache_flush();
		}
		parent::tear_down();
	}

	/**
	 * The attribute of a taxonomy, or null.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return object|null
	 */
	private function attribute( $taxonomy ) {
		delete_transient( 'wc_attribute_taxonomies' );
		wp_cache_flush();
		$id = (int) wc_attribute_taxonomy_id_by_name( $taxonomy );

		return $id ? wc_get_attribute( $id ) : null;
	}

	/**
	 * A term entry as the WordPress Importer parses it.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Slug.
	 * @param array  $meta     Term meta rows (key, value).
	 * @return array
	 */
	private function term_entry( $taxonomy, $slug, $meta = array() ) {
		return array(
			'term_id'          => 900,
			'term_taxonomy'    => $taxonomy,
			'slug'             => $slug,
			'term_parent'      => '',
			'term_name'        => ucfirst( $slug ),
			'term_description' => '',
			'termmeta'         => $meta,
		);
	}

	/**
	 * Runs alone: export_wp() runs once per process. Outside wp-admin and
	 * WP-CLI, as on a REST request: WooCommerce doesn't create the
	 * attributes itself here.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_variable_product_round_trip_keeps_attributes_and_variations() {
		wp_set_current_user( (int) get_users( array( 'role' => 'administrator' ) )[0]->ID );
		wc_create_attribute(
			array(
				'name'         => 'Eizport Shade',
				'slug'         => 'eizshade',
				'order_by'     => 'name',
				'has_archives' => true,
			)
		);
		$this->assertTrue( WooCommerce\ensure_attribute( 'pa_eizshade' ) );
		$terms     = array_map(
			function ( $name ) {
				return (int) wp_insert_term( $name, 'pa_eizshade' )['term_id'];
			},
			array( 'Amber', 'Ruby' )
		);
		$attribute = new \WC_Product_Attribute();
		$attribute->set_id( (int) wc_attribute_taxonomy_id_by_name( 'pa_eizshade' ) );
		$attribute->set_name( 'pa_eizshade' );
		$attribute->set_options( $terms );
		$attribute->set_visible( true );
		$attribute->set_variation( true );
		$product = new \WC_Product_Variable();
		$product->set_name( 'Eizport attributes test' );
		$product->set_status( 'publish' );
		$product->set_attributes( array( $attribute ) );
		$id = $product->save();
		foreach ( array(
			'amber' => '10',
			'ruby'  => '12',
		) as $slug => $price ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $id );
			$variation->set_attributes( array( 'pa_eizshade' => $slug ) );
			$variation->set_regular_price( $price );
			$variation->set_sku( 'EIZP-ATTR-' . $slug );
			$variation->save();
		}
		\WC_Product_Variable::sync( $id );

		$copy = wp_get_ability( 'eizport/export' )->execute(
			array(
				'types'  => array( 'product' => array( 'ids' => array( $id ) ) ),
				'bundle' => false,
			)
		);
		$this->assertIsArray( $copy, is_wp_error( $copy ) ? $copy->get_error_message() : '' );
		$wxr = (string) file_get_contents( \Eizport\Copies\path( $copy['name'] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( WooCommerce\ATTRIBUTE_META, $wxr );
		$this->assertStringContainsString( '"name":"Eizport Shade"', $wxr );

		// The other site: no product, no attribute.
		foreach ( wc_get_product( $id )->get_children() as $child ) {
			wp_delete_post( $child, true );
		}
		wp_delete_post( $id, true );
		wc_delete_attribute( (int) wc_attribute_taxonomy_id_by_name( 'pa_eizshade' ) );
		unregister_taxonomy( 'pa_eizshade' );
		$this->assertNull( $this->attribute( 'pa_eizshade' ) );

		ob_start();
		$result = \Eizport\Import\import_file( \Eizport\Copies\path( $copy['name'] ) );
		ob_end_clean();
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertStringNotContainsString( 'Invalid taxonomy', (string) ( $result['log'] ?? '' ) );

		$imported = $this->attribute( 'pa_eizshade' );
		$this->assertNotNull( $imported );
		$this->assertSame( 'Eizport Shade', $imported->name );
		$this->assertSame( 'name', $imported->order_by );
		$this->assertTrue( (bool) $imported->has_archives );

		$found = get_posts(
			array(
				'post_type' => 'product',
				'title'     => 'Eizport attributes test',
				'fields'    => 'ids',
			)
		);
		$this->assertCount( 1, $found );
		wp_cache_flush();
		$product = wc_get_product( $found[0] );
		$this->assertSame( 'variable', $product->get_type() );
		$this->assertSame( array( 'pa_eizshade' ), array_keys( $product->get_attributes() ) );
		$this->assertEqualsCanonicalizing( array( 'amber', 'ruby' ), array_values( $product->get_variation_attributes()['pa_eizshade'] ) );
		$this->assertCount( 2, $product->get_available_variations() );
		$this->assertSame(
			array( 'amber', 'ruby' ),
			wp_list_pluck(
				get_terms(
					array(
						'taxonomy'   => 'pa_eizshade',
						'hide_empty' => false,
						'orderby'    => 'slug',
					)
				),
				'slug'
			)
		);
		$this->assertSame( '', get_term_meta( get_term_by( 'slug', 'amber', 'pa_eizshade' )->term_id, WooCommerce\ATTRIBUTE_META, true ), 'The definition meta is not kept.' );
	}

	public function test_import_creates_the_missing_attribute_from_its_definition_before_the_terms() {
		$this->assertNull( $this->attribute( 'pa_eizshade' ) );
		$definition = '{"name":"Eizport Shade","type":"select","order_by":"name","has_archives":true}';

		$terms = apply_filters(
			'wp_import_terms',
			array(
				$this->term_entry(
					'pa_eizshade',
					'amber',
					array(
						array(
							'key'   => 'order',
							'value' => '2',
						),
						array(
							'key'   => WooCommerce\ATTRIBUTE_META,
							'value' => $definition,
						),
					)
				),
				$this->term_entry( 'pa_eizshade', 'ruby' ),
			)
		);

		$this->assertTrue( taxonomy_exists( 'pa_eizshade' ), 'Registered, so the importer can insert its terms.' );
		$attribute = $this->attribute( 'pa_eizshade' );
		$this->assertNotNull( $attribute );
		$this->assertSame( 'Eizport Shade', $attribute->name );
		$this->assertSame( 'name', $attribute->order_by );
		$this->assertTrue( (bool) $attribute->has_archives );
		$this->assertSame( array( 'order' ), wp_list_pluck( $terms[0]['termmeta'], 'key' ), 'The definition meta is dropped, the rest kept.' );
		$this->assertIsArray( wp_insert_term( 'Amber', 'pa_eizshade' ) );
	}

	public function test_import_keeps_an_attribute_the_site_already_has() {
		wc_create_attribute(
			array(
				'name' => 'Eizport Shade here',
				'slug' => 'eizshade',
			)
		);
		$count = count( wc_get_attribute_taxonomies() );

		apply_filters(
			'wp_import_terms',
			array(
				$this->term_entry(
					'pa_eizshade',
					'amber',
					array(
						array(
							'key'   => WooCommerce\ATTRIBUTE_META,
							'value' => '{"name":"Eizport Shade there","type":"select","order_by":"id","has_archives":false}',
						),
					)
				),
			)
		);

		$this->assertTrue( taxonomy_exists( 'pa_eizshade' ) );
		$this->assertSame( 'Eizport Shade here', $this->attribute( 'pa_eizshade' )->name );
		$this->assertCount( $count, wc_get_attribute_taxonomies(), 'Not duplicated.' );
	}

	public function test_import_creates_attributes_named_only_on_products() {
		apply_filters(
			'wp_import_posts',
			array(
				array(
					'post_type' => 'product',
					'terms'     => array(
						array(
							'domain' => 'pa_eizfallback',
							'slug'   => 'amber',
							'name'   => 'Amber',
						),
					),
				),
			)
		);

		$this->assertTrue( taxonomy_exists( 'pa_eizfallback' ) );
		$this->assertSame( 'eizfallback', $this->attribute( 'pa_eizfallback' )->name );
	}

	public function test_a_playground_zip_creates_attributes_without_eizport() {
		$code = \Eizport\Playground\media_plugin_code();

		$this->assertStringContainsString( "add_filter( 'wp_import_terms', 'eizport_wc_attributes_from_terms', 5 );", $code );
		$this->assertStringContainsString( "add_filter( 'wp_import_posts', 'eizport_wc_attributes_from_posts', 5 );", $code );
		$this->assertStringContainsString( "add_action( 'import_end', 'eizport_wc_refresh_imported_products', 20 );", $code );
		$this->assertStringNotContainsString( 'Eizport\\Compat', $code, 'Nothing of the plugin itself.' );
	}
}
