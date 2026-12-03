<?php
/**
 * Preview images of attachments that aren't images, after an import with
 * the WordPress Importer. WordPress makes a PDF's preview (file-pdf.jpg and
 * its sizes, in the metadata's `sizes`) only with Imagick and Ghostscript;
 * the importer makes the metadata again, so on a site without them
 * (Playground, many hosts) a PDF set as a featured image arrives without
 * its preview and the post shows none. The export carries the preview files
 * (Bundle\preview_files()); here, when the site made none, they're fetched
 * the way the importer fetches the attachment (a bundle's or Playground's
 * files answer it) and its `sizes` are set from the source's. Loaded by the
 * plugin and appended to the temporary must-use plugin of a Playground .zip
 * (playground-media.php): no namespace, no other files.
 *
 * @package Eizport
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'eizport_restore_previews' ) ) {
	/**
	 * `wp_import_post_meta`: for an attachment that isn't an image and got
	 * no preview here, fetches the source's preview files next to its file
	 * and sets its metadata's `sizes`. The importer drops the source's
	 * `_wp_attachment_metadata` afterwards; the meta is returned unchanged.
	 *
	 * @param array $postmeta The item's meta (key, value).
	 * @param int   $post_id  The imported post's ID.
	 * @param array $post     The item, as the importer parsed it.
	 * @return array
	 */
	function eizport_restore_previews( $postmeta, $post_id, $post = array() ) {
		$post_id = (int) $post_id;
		if ( ! $post_id || 'attachment' !== get_post_type( $post_id ) || wp_attachment_is_image( $post_id ) ) {
			return $postmeta;
		}
		$meta = wp_get_attachment_metadata( $post_id );
		$meta = is_array( $meta ) ? $meta : array();
		if ( ! empty( $meta['sizes'] ) ) {
			return $postmeta; // This site made its own.
		}
		$source = null;
		foreach ( (array) $postmeta as $row ) {
			if ( '_wp_attachment_metadata' === ( $row['key'] ?? '' ) && is_serialized( (string) ( $row['value'] ?? '' ) ) ) {
				$source = @unserialize( trim( (string) $row['value'] ), array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- the file's data, no objects.
			}
		}
		$url  = (string) ( $post['attachment_url'] ?? ( $post['guid'] ?? '' ) );
		$file = (string) get_attached_file( $post_id );
		if ( ! is_array( $source ) || ! is_array( $source['sizes'] ?? null ) || '' === $url || '' === $file || ! is_file( $file ) ) {
			return $postmeta;
		}

		// The source's names start with its file's name; this one may have another (spec-sheet-1.pdf).
		$from    = pathinfo( wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ), PATHINFO_FILENAME );
		$to      = pathinfo( $file, PATHINFO_FILENAME );
		$dir     = dirname( $file );
		$fetched = array();
		$sizes   = array();
		foreach ( $source['sizes'] as $name => $size ) {
			$remote = is_array( $size ) ? (string) ( $size['file'] ?? '' ) : '';
			if ( '' === $remote || wp_basename( $remote ) !== $remote || 0 !== strpos( (string) wp_check_filetype( $remote )['type'], 'image/' ) ) {
				continue;
			}
			$local = '' !== $from && 0 === strpos( $remote, $from ) ? $to . substr( $remote, strlen( $from ) ) : $remote;
			if ( ! isset( $fetched[ $remote ] ) ) {
				// Never over a file this site has (wp_unique_filename() alone renames every "-150x150" name).
				$local              = sanitize_file_name( $local );
				$local              = file_exists( $dir . '/' . $local ) ? wp_unique_filename( $dir, $local ) : $local;
				$info               = eizport_fetch_preview( dirname( $url ) . '/' . $remote, $dir . '/' . $local );
				$fetched[ $remote ] = $info ? array( $local, $info ) : false;
			}
			if ( ! $fetched[ $remote ] ) {
				continue;
			}
			list( $local, $info )    = $fetched[ $remote ];
			$sizes[ (string) $name ] = array(
				'file'      => $local,
				'width'     => (int) $info[0],
				'height'    => (int) $info[1],
				'mime-type' => (string) $info['mime'],
				'filesize'  => (int) filesize( $dir . '/' . $local ),
			);
		}
		if ( $sizes ) {
			$meta['sizes'] = $sizes;
			wp_update_attachment_metadata( $post_id, $meta );
		}

		return $postmeta;
	}

	/**
	 * Fetches one preview image to a file, as the importer fetches an
	 * attachment: a bundle's or Playground's files answer it, else the
	 * source site. Kept only when it is an image.
	 *
	 * @param string $url    Its URL on the source site.
	 * @param string $target File to write (a new name).
	 * @return array|false getimagesize() of the file, with `mime`.
	 */
	function eizport_fetch_preview( $url, $target ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'  => 60,
				'stream'   => true,
				'filename' => $target,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			wp_delete_file( $target );
			return false;
		}
		$info = is_file( $target ) ? wp_getimagesize( $target ) : false;
		if ( ! $info || empty( $info['mime'] ) || 0 !== strpos( (string) $info['mime'], 'image/' ) ) {
			wp_delete_file( $target );
			return false;
		}

		return $info;
	}

	add_filter( 'wp_import_post_meta', 'eizport_restore_previews', 10, 3 );
}
