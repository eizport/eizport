<?php
/**
 * Preview images of attachments that aren't images (a PDF's first page):
 * exports carry them next to the file, and the import puts them back when
 * the site can't make them (no Ghostscript, as in Playground).
 *
 * Attachments are made inside a transaction rolled back after each test,
 * their files in a sandboxed uploads folder.
 *
 * @package Eizport
 */

namespace Eizport\Tests;

use Eizport\Bundle;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the importer's hook, applied as it does.

/**
 * Previews tests.
 */
class PreviewsTest extends Test_Case {

	/**
	 * Source site address of the imported files.
	 */
	const SOURCE = 'https://source.example/wp-content/uploads/2026/12/';

	/**
	 * The `pre_http_request` filters the test added.
	 *
	 * @var callable[]
	 */
	private $http = array();

	/**
	 * Answers the HTTP requests of the test.
	 *
	 * @param callable $filter A `pre_http_request` filter.
	 */
	private function answer( $filter ) {
		$this->http[] = $filter;
		add_filter( 'pre_http_request', $filter, 10, 3 );
	}

	/**
	 * Opens the transaction, with a sandboxed uploads folder.
	 */
	protected function set_up() {
		parent::set_up();
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test's transaction.
		$this->sandbox_uploads();
	}

	/**
	 * Rolls it back.
	 */
	protected function tear_down() {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the test's transaction.
		foreach ( $this->http as $filter ) {
			remove_filter( 'pre_http_request', $filter, 10 );
		}
		wp_cache_flush();
		parent::tear_down();
	}

	/**
	 * Writes a small JPEG.
	 *
	 * @param string $path File.
	 * @param int    $width  Width.
	 * @param int    $height Height.
	 */
	private function jpeg( $path, $width, $height ) {
		$image = imagecreatetruecolor( $width, $height );
		imagejpeg( $image, $path );
		imagedestroy( $image );
	}

	/**
	 * A PDF attachment in this site's uploads.
	 *
	 * @param string $name File name.
	 * @param array  $meta Its metadata.
	 * @return int Attachment ID.
	 */
	private function pdf( $name, $meta = array() ) {
		$uploads = wp_upload_dir();
		wp_mkdir_p( $uploads['path'] );
		$file = $uploads['path'] . '/' . $name;
		file_put_contents( $file, "%PDF-1.4\n%%EOF\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$id = wp_insert_attachment(
			array(
				'post_title'     => $name,
				'post_mime_type' => 'application/pdf',
				'post_status'    => 'inherit',
			),
			$file
		);
		wp_update_attachment_metadata( $id, $meta );

		return (int) $id;
	}

	public function test_exports_carry_a_pdfs_preview_files() {
		$uploads = wp_upload_dir();
		$id      = $this->pdf(
			'eizp-sheet.pdf',
			array(
				'sizes' => array(
					'thumbnail' => array( 'file' => 'eizp-sheet-pdf-150x150.jpg' ),
					'full'      => array( 'file' => 'eizp-sheet-pdf.jpg' ),
					'outside'   => array( 'file' => '../eizp-elsewhere.jpg' ),
					'missing'   => array( 'file' => 'eizp-sheet-pdf-9x9.jpg' ),
				),
			)
		);
		$this->jpeg( $uploads['path'] . '/eizp-sheet-pdf-150x150.jpg', 150, 150 );
		$this->jpeg( $uploads['path'] . '/eizp-sheet-pdf.jpg', 300, 200 );
		$url = wp_get_attachment_url( $id );
		$wxr = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $wxr, "\t\t<wp:attachment_url><![CDATA[" . $url . "]]></wp:attachment_url>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		$files = Bundle\media_files( $wxr );

		$base = dirname( $url ) . '/';
		$this->assertSame( array( $url, $base . 'eizp-sheet-pdf-150x150.jpg', $base . 'eizp-sheet-pdf.jpg' ), array_keys( $files ) );
		$this->assertSame( 'uploads' . $uploads['subdir'] . '/eizp-sheet-pdf.jpg', $files[ $base . 'eizp-sheet-pdf.jpg' ]['entry'] );
	}

	public function test_import_puts_back_the_preview_the_site_could_not_make() {
		$id     = $this->pdf( 'eizp-sheet-1.pdf' );
		$source = get_temp_dir() . 'eizport-previews-' . wp_generate_password( 8, false );
		wp_mkdir_p( $source );
		$this->remove_later( $source );
		$this->jpeg( $source . '/eizp-sheet-pdf-150x150.jpg', 150, 150 );
		$this->jpeg( $source . '/eizp-sheet-pdf.jpg', 300, 200 );
		$asked = array();
		$this->answer(
			function ( $response, $args, $url ) use ( $source, &$asked ) {
				$asked[] = $url;
				$path    = $source . '/' . wp_basename( $url );
				if ( 0 !== strpos( $url, self::SOURCE ) || ! is_file( $path ) ) {
					return array(
						'response' => array( 'code' => 404 ),
						'body'     => '',
					);
				}
				copy( $path, $args['filename'] );

				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '',
				);
			}
		);
		$meta = array(
			'filesize' => 16,
			'sizes'    => array(
				'thumbnail' => array(
					'file'   => 'eizp-sheet-pdf-150x150.jpg',
					'width'  => 150,
					'height' => 150,
				),
				'full'      => array( 'file' => 'eizp-sheet-pdf.jpg' ),
				'gone'      => array( 'file' => 'eizp-sheet-pdf-9x9.jpg' ),
				'script'    => array( 'file' => 'eizp-sheet.php' ),
			),
		);

		apply_filters(
			'wp_import_post_meta',
			array(
				array(
					'key'   => '_wp_attachment_metadata',
					'value' => serialize( $meta ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- as the WXR holds it.
				),
			),
			$id,
			array( 'attachment_url' => self::SOURCE . 'eizp-sheet.pdf' )
		);

		$sizes = wp_get_attachment_metadata( $id )['sizes'] ?? array();
		$this->assertSame( array( 'thumbnail', 'full' ), array_keys( $sizes ) );
		$this->assertSame( 'eizp-sheet-1-pdf-150x150.jpg', $sizes['thumbnail']['file'], 'Named after this site\'s file.' );
		$this->assertSame( 'eizp-sheet-1-pdf.jpg', $sizes['full']['file'] );
		$this->assertSame( array( 300, 200 ), array( $sizes['full']['width'], $sizes['full']['height'] ) );
		$this->assertFileExists( dirname( get_attached_file( $id ) ) . '/eizp-sheet-1-pdf.jpg' );
		$this->assertStringEndsWith( '/eizp-sheet-1-pdf-150x150.jpg', (string) wp_get_attachment_image_url( $id, 'thumbnail' ) );
		$this->assertNotContains( self::SOURCE . 'eizp-sheet.php', $asked, 'Only images are fetched.' );
	}

	public function test_import_keeps_what_the_site_made_and_leaves_images_alone() {
		$made = array( 'sizes' => array( 'thumbnail' => array( 'file' => 'eizp-here-pdf-150x150.jpg' ) ) );
		$id   = $this->pdf( 'eizp-here.pdf', $made );
		$this->answer(
			function () {
				throw new \RuntimeException( 'Nothing should be fetched.' );
			}
		);
		$postmeta = array(
			array(
				'key'   => '_wp_attachment_metadata',
				'value' => serialize( array( 'sizes' => array( 'full' => array( 'file' => 'eizp-here-pdf.jpg' ) ) ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- as the WXR holds it.
			),
		);

		$this->assertSame( $postmeta, apply_filters( 'wp_import_post_meta', $postmeta, $id, array( 'attachment_url' => self::SOURCE . 'eizp-here.pdf' ) ) );
		$this->assertSame( $made, wp_get_attachment_metadata( $id ) );

		$image = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ), wp_upload_dir()['path'] . '/eizp-photo.jpg' );
		apply_filters( 'wp_import_post_meta', $postmeta, $image, array( 'attachment_url' => self::SOURCE . 'eizp-photo.jpg' ) );
		$this->assertEmpty( wp_get_attachment_metadata( $image ) );
	}

	public function test_import_never_builds_objects_from_the_file() {
		$id = $this->pdf( 'eizp-object.pdf' );
		$this->answer(
			function () {
				throw new \RuntimeException( 'Nothing should be fetched.' );
			}
		);

		apply_filters(
			'wp_import_post_meta',
			array(
				array(
					'key'   => '_wp_attachment_metadata',
					'value' => 'O:8:"stdClass":1:{s:5:"sizes";a:1:{s:4:"full";a:1:{s:4:"file";s:9:"x-pdf.jpg";}}}',
				),
			),
			$id,
			array( 'attachment_url' => self::SOURCE . 'eizp-object.pdf' )
		);

		$this->assertEmpty( wp_get_attachment_metadata( $id )['sizes'] ?? array() );
	}
}
