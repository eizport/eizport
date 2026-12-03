<?php
/**
 * .wxrz bundles: a gzipped tar holding a manifest, the WXR and the files of
 * the exported attachments.
 *
 * Layout:
 *     manifest.json            format, version, WXR names, attachment URL → file
 *     <name>.xml               the WXR printed by export_wp()
 *     uploads/2026/10/a.jpg    optional: one entry per local attachment file
 *     post_content/<slug>.html optional: post content kept out of the WXR
 *     post_content/<slug>.json optional: a page builder's design in its own
 *                              format (Elementor), applied when the import ends
 *     options.json             optional: settings, set after the import
 *
 * Export: the WXR is captured while export_wp() prints it, then on shutdown
 * (before WordPress flushes the output buffers) the archive is printed through
 * the gzip output buffer, so nothing is held in memory. A Playground .zip
 * gets the plain WXR instead, with the same media and content files.
 *
 * Import: the upload is unpacked into a private folder; the WXR, with the
 * post_content/ files merged back into it, goes to the importer, and its
 * attachment downloads are answered from that folder.
 *
 * @package Eizport
 */

namespace Eizport\Bundle;

use Eizport\Files;
use Eizport\Tar;
use Eizport\Wxrz;
use WP_Error;

defined( 'ABSPATH' ) || exit;

const MANIFEST       = 'manifest.json';
const FORMAT_VERSION = 2;
// The oldest Eizport that reads this format: it rises only when the format does.
const REQUIRES       = '1.1.0';
const DIR_META       = '_eizport_bundle_dir';
const CONTENT_FOLDER = 'post_content';

/**
 * Post types whose content never goes to post_content/.
 */
const CONTENT_SKIP_TYPES = array( 'attachment', 'nav_menu_item' );

/**
 * Content collected during the export: file name => stream and item.
 *
 * @var array<string, array{stream: resource, item: array}>
 */
$GLOBALS['eizport_post_content'] = array();

/*
 * Export.
 */

/**
 * Captures the WXR export_wp() is about to print and sends a bundle instead.
 *
 * @param string $wxr_name Name of the WXR inside the bundle.
 * @param array  $options  `media` (bool, default true): add the attachment
 *                         files; `blueprint` (bool, default false): send a
 *                         Playground .zip with the plain WXR instead of the
 *                         bundle; `themes` and `plugins` (string[]): what
 *                         else that .zip holds; `download` (string): its
 *                         download name; `keep_copy` (bool): keep a copy
 *                         to open by link; `option_names` (string[]):
 *                         options for the options file; `linked` (bool):
 *                         add the options that point to the posts
 *                         exported (Options\linked_names()); `target`
 *                         (string): write the file there instead of
 *                         sending it, when finish_export() is called.
 */
function start_export( $wxr_name, $options = array() ) {
	$options                         = wp_parse_args(
		$options,
		array(
			'media'        => true,
			'blueprint'    => false,
			'themes'       => array(),
			'plugins'      => array(),
			'mu_plugins'   => array(),
			'landing'      => '/',
			'language'     => '',
			'keep_copy'    => false,
			'download'     => '',
			'option_names' => array(),
			'linked'       => false,
			'zip'          => false,
			'as_plugin'    => false,
			'target'       => '',
		)
	);
	$GLOBALS['eizport_exported_ids'] = array();
	if ( $options['linked'] ) {
		add_filter( 'the_content_export', __NAMESPACE__ . '\collect_id', 1 );
	}
	$capture = fopen( 'php://temp/maxmemory:' . ( 2 * MB_IN_BYTES ), 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	$level   = ob_get_level();

	ob_start(
		function ( $buffer ) use ( $capture ) {
			fwrite( $capture, $buffer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			return '';
		},
		64 * KB_IN_BYTES
	);

	if ( '' !== $options['target'] ) {
		$GLOBALS['eizport_finish_export'] = function () use ( $capture, $level, $wxr_name, $options ) {
			while ( ob_get_level() > $level ) {
				ob_end_flush();
			}
			$options = with_options_data( $options );
			return write_export( $options['target'], $capture, $wxr_name, $options );
		};
		return;
	}

	// Before wp_ob_end_flush_all() (priority 1) closes the buffers.
	add_action(
		'shutdown',
		function () use ( $capture, $level, $wxr_name, $options ) {
			while ( ob_get_level() > $level ) {
				ob_end_flush();
			}
			$options = with_options_data( $options );
			if ( ! $options['blueprint'] && $options['zip'] ) {
				$zip = Files\temp_file( 'eizport-zip' );
				if ( write_bundle( $zip, $capture, $wxr_name, $options['media'], $options['options'], true ) ) {
					readfile( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
				}
				wp_delete_file( $zip );
				return;
			}
			if ( ! $options['blueprint'] ) {
				Wxrz\start_output_compression();
				print_archive( $capture, $wxr_name, $options['media'], $options['options'] );
				return;
			}

			// The Playground .zip holds the plain WXR.
			$wxr = Files\temp_file( 'eizport-wxr' );
			$out = Files\open_write( $wxr );
			if ( $out ) {
				rewind( $capture );
				$copied = false !== stream_copy_to_stream( $capture, $out );
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				$zip = $copied ? \Eizport\Playground\build_zip( $wxr, $wxr_name, $options['themes'], $options['plugins'], $options['media'], $GLOBALS['eizport_post_content'], $options['options'], $options['landing'], $options['language'], $options['mu_plugins'] ) : false;
				if ( $zip ) {
					\Eizport\Copies\cleanup();
					$copy = $options['keep_copy'] ? \Eizport\Copies\keep( $zip, $options['download'] ) : '';
					if ( '' !== $copy ) {
						\Eizport\Copies\schedule_cleanup();
					}
					\Eizport\Copies\announce( $options['download'], $copy );
					readfile( $zip ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
					wp_delete_file( $zip );
				}
			}
			wp_delete_file( $wxr );
		},
		0
	);
}

/**
 * Notes each post export_wp() writes, for the linked options.
 *
 * @param string $content Post content (untouched).
 * @return string
 */
function collect_id( $content ) {
	if ( isset( $GLOBALS['id'] ) ) {
		$GLOBALS['eizport_exported_ids'][] = (int) $GLOBALS['id'];
	}

	return $content;
}

/**
 * The options file's data, once the posts are written: the options asked
 * for and, with `linked`, the ones pointing to the posts exported.
 *
 * @param array $options As for start_export().
 * @return array The same, with `options` (Options\data(), or null).
 */
function with_options_data( $options ) {
	$names = (array) $options['option_names'];
	if ( $options['linked'] ) {
		remove_filter( 'the_content_export', __NAMESPACE__ . '\collect_id', 1 );
		$names = array_merge( $names, \Eizport\Options\linked_names( $GLOBALS['eizport_exported_ids'] ?? array() ) );
	}
	$GLOBALS['eizport_exported_ids'] = array();
	$options['options']              = $names ? \Eizport\Options\data( $names ) : null;

	// The look chosen on its own rows (Customizer, Site Editor, widgets) goes in the same file.
	$look = \Eizport\Appearance\data( (array) ( $options['appearance'] ?? array() ), (array) ( $options['css'] ?? array() ) );
	if ( $look['options'] || count( $look ) > 1 ) {
		$data            = $options['options'] ? $options['options'] : array(
			'format'   => 'eizport-options',
			'version'  => \Eizport\Options\VERSION,
			'options'  => array(),
			'post_ids' => array(),
		);
		$data['options'] = array_merge( $data['options'], $look['options'] );
		unset( $look['options'] );
		$options['options'] = array_merge( $data, $look );
	}

	return $options;
}

/**
 * Finishes an export started with a `target`: writes the file. Content
 * files collected for it are released.
 *
 * @return bool
 */
function finish_export() {
	$finish = $GLOBALS['eizport_finish_export'] ?? null;
	unset( $GLOBALS['eizport_finish_export'] );
	$written = is_callable( $finish ) && $finish();

	remove_filter( 'the_content_export', __NAMESPACE__ . '\collect_content' );
	$GLOBALS['eizport_post_content'] = array();

	return $written;
}

/**
 * Writes an export to a file: the .wxrz, or the Playground .zip.
 *
 * @param string   $target   File to write.
 * @param resource $wxr      The captured WXR.
 * @param string   $wxr_name Name of the WXR inside it.
 * @param array    $options  As for start_export().
 * @return bool
 */
function write_export( $target, $wxr, $wxr_name, $options ) {
	if ( ! empty( $options['as_plugin'] ) ) {
		// The bundle, inside a plugin that imports it (BundlePlugin).
		$bundle = Files\temp_file( 'eizport-bundle' );
		// A .zip or a .wxrz, as Settings → Export → "Bundle as .zip" says.
		$written = write_bundle( $bundle, $wxr, $wxr_name, $options['media'], $options['options'], \Eizport\Settings\get()['bundle_zip'] )
			&& \Eizport\BundlePlugin\build_zip( $target, $bundle, (string) preg_replace( '/\.[a-z0-9]+$/i', '', (string) $options['download'] ) );
		wp_delete_file( $bundle );

		return $written;
	}
	if ( ! $options['blueprint'] ) {
		return write_bundle( $target, $wxr, $wxr_name, $options['media'], $options['options'], ! empty( $options['zip'] ) );
	}

	$plain = Files\temp_file( 'eizport-wxr' );
	$out   = Files\open_write( $plain );
	$zip   = false;
	if ( $out ) {
		rewind( $wxr );
		$copied = false !== stream_copy_to_stream( $wxr, $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$zip = $copied ? \Eizport\Playground\build_zip( $plain, $wxr_name, $options['themes'], $options['plugins'], $options['media'], $GLOBALS['eizport_post_content'], $options['options'], $options['landing'], $options['language'], $options['mu_plugins'] ) : false;
	}
	wp_delete_file( $plain );

	$moved = $zip && copy( $zip, $target );
	if ( $zip ) {
		wp_delete_file( $zip );
	}

	return $moved;
}

/**
 * Writes a bundle to a file instead of the output.
 *
 * @param string     $target   File to write.
 * @param resource   $wxr      The WXR.
 * @param string     $wxr_name Name of the WXR inside the bundle.
 * @param bool       $media    Whether to add the attachment files.
 * @param array|null $options  The options file's data.
 * @param bool       $zip      A .zip instead of the gzipped tar.
 * @return bool
 */
function write_bundle( $target, $wxr, $wxr_name, $media = true, $options = null, $zip = false ) {
	if ( $zip ) {
		$tar     = Files\temp_file( 'eizport-tar' );
		$written = write_tar( $tar, $wxr, $wxr_name, $media, $options ) && tar_to_zip( $tar, $target );
		wp_delete_file( $tar );

		return $written;
	}

	$out = Files\open_write( $target );
	if ( ! $out ) {
		return false;
	}

	$written = true;
	ob_start(
		function ( $buffer ) use ( $out, &$written ) {
			$written = $written && strlen( $buffer ) === fwrite( $out, $buffer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			return '';
		},
		64 * KB_IN_BYTES
	);
	Wxrz\start_output_compression();
	print_archive( $wxr, $wxr_name, $media, $options );
	ob_end_flush(); // Finishes the gzip stream.
	ob_end_flush();
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

	return $written;
}

/**
 * Writes a bundle's uncompressed tar to a file.
 *
 * @param string     $target   File to write.
 * @param resource   $wxr      The WXR.
 * @param string     $wxr_name Name of the WXR inside the bundle.
 * @param bool       $media    Whether to add the attachment files.
 * @param array|null $options  The options file's data.
 * @return bool
 */
function write_tar( $target, $wxr, $wxr_name, $media, $options ) {
	$out = Files\open_write( $target );
	if ( ! $out ) {
		return false;
	}

	$written = true;
	ob_start(
		function ( $buffer ) use ( $out, &$written ) {
			$written = $written && strlen( $buffer ) === fwrite( $out, $buffer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			return '';
		},
		64 * KB_IN_BYTES
	);
	print_archive( $wxr, $wxr_name, $media, $options );
	ob_end_flush();
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

	return $written;
}

/**
 * Keeps each exported post's content out of the WXR, for post_content/.
 */
function start_content_files() {
	add_filter( 'the_content_export', __NAMESPACE__ . '\collect_content' );
}

/**
 * `the_content_export`: stores the content of the post being exported (set
 * up by export_wp() through setup_postdata(), which fills the global `$id`)
 * and leaves it empty in the WXR.
 *
 * @param string $content Post content.
 * @return string
 */
function collect_content( $content ) {
	$post = get_post( isset( $GLOBALS['id'] ) ? (int) $GLOBALS['id'] : 0 );
	if ( ! $post || in_array( $post->post_type, CONTENT_SKIP_TYPES, true ) ) {
		return $content;
	}

	/**
	 * Filters the file a post's content goes to: null for the content as
	 * `<slug>.html` (blocks), or `extension` ("json") and `data` for a
	 * page builder's design in its own format (the Elementor compatibility);
	 * the post's content then stays in the WXR.
	 *
	 * @param array|null $file    Null, or `extension` and `data`.
	 * @param \WP_Post   $post    The post.
	 */
	$file = apply_filters( 'eizport_content_file', null, $post );
	$data = is_array( $file ) && isset( $file['data'] ) && 'json' === ( $file['extension'] ?? '' ) ? (string) $file['data'] : null;
	if ( null === $data && '' === $content ) {
		return $content;
	}

	$stream = fopen( 'php://temp/maxmemory:' . MB_IN_BYTES, 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	fwrite( $stream, null === $data ? $content : $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

	$GLOBALS['eizport_post_content'][ content_file_name( $post, null === $data ? 'html' : 'json' ) ] = array(
		'stream' => $stream,
		'item'   => array(
			'id'   => (int) $post->ID,
			'type' => $post->post_type,
			'slug' => $post->post_name,
		),
	);

	// A design file leaves the content (the builder's own fallback) in the WXR.
	return null === $data ? '' : $content;
}

/**
 * "<slug>.html"; when the slug is taken (or empty, or has characters a file
 * name shouldn't), "<type>-<id>-<slug>.html". With "json", the same in .json.
 *
 * @param \WP_Post $post      Post.
 * @param string   $extension "html" or "json".
 * @return string
 */
function content_file_name( $post, $extension = 'html' ) {
	$name = $post->post_name . '.' . $extension;
	if ( '' === $post->post_name || ! is_content_name( $name ) || isset( $GLOBALS['eizport_post_content'][ $name ] ) ) {
		$name = $post->post_type . '-' . $post->ID . ( is_content_name( $post->post_name . '.' . $extension ) ? '-' . $post->post_name : '' ) . '.' . $extension;
	}

	return $name;
}

/**
 * Whether a post_content/ file name is safe: one level, no hidden files.
 *
 * @param string $name File name.
 * @return bool
 */
function is_content_name( $name ) {
	return (bool) preg_match( '/^[A-Za-z0-9%_-][A-Za-z0-9%._-]*\.(html|json)$/', $name );
}

/**
 * Prints the archive (tar), to be compressed by an output buffer.
 *
 * @param resource $wxr      The captured WXR.
 * @param string   $wxr_name Name of the WXR inside the bundle.
 * @param bool     $media    Whether to add the attachment files.
 * @param array    $options  The options file's data, or null.
 */
function print_archive( $wxr, $wxr_name, $media = true, $options = null ) {
	$files = $media ? media_files( $wxr ) : array();

	$manifest = array(
		'$schema'   => schema_url(),
		'format'    => Wxrz\EXTENSION,
		'version'   => FORMAT_VERSION,
		'requires'  => REQUIRES,
		'generator' => 'Eizport ' . \Eizport\VERSION,
		'site'      => home_url( '/' ),
		'created'   => gmdate( 'c' ),
		'wxr'       => array( $wxr_name ),
		// An object even when empty, as the schema says ({}, not []).
		'files'     => (object) array_map(
			function ( $file ) {
				return $file['entry'];
			},
			$files
		),
	);
	if ( $options ) {
		$manifest['options'] = \Eizport\Options\FILE;
	}
	if ( ! empty( $GLOBALS['eizport_update_existing'] ) ) {
		// The importer updates the items that already exist (same slug), unless told otherwise.
		$manifest['update_existing'] = true;
	}
	$term_media = term_media_of( $wxr );
	if ( $term_media ) {
		// Term meta holding an attachment ID (a product category's image), mapped on import.
		$manifest['term_media'] = $term_media;
	}
	if ( $GLOBALS['eizport_post_content'] ) {
		$manifest['post_content'] = array_map(
			function ( $file ) {
				return $file['item'];
			},
			$GLOBALS['eizport_post_content']
		);
	}

	$json = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	fwrite( $json, wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

	Tar\print_entry( MANIFEST, $json );
	Tar\print_entry( $wxr_name, $wxr );
	if ( $options ) {
		$stream = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $stream, (string) wp_json_encode( $options, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		Tar\print_entry( \Eizport\Options\FILE, $stream );
	}
	foreach ( $GLOBALS['eizport_post_content'] as $name => $file ) {
		Tar\print_entry( CONTENT_FOLDER . '/' . $name, $file['stream'] );
	}
	foreach ( $files as $file ) {
		Tar\print_entry( $file['entry'], $file['path'] );
	}
	Tar\print_end();
}

/**
 * Local files of the attachments in a WXR, keyed by attachment URL.
 *
 * @param resource $wxr The WXR.
 * @return array<string, array{entry: string, path: string}>
 */
function media_files( $wxr ) {
	$uploads = wp_get_upload_dir();
	$baseurl = trailingslashit( $uploads['baseurl'] );
	$basedir = realpath( $uploads['basedir'] );
	$files   = array();

	rewind( $wxr );
	while ( ! feof( $wxr ) ) {
		$line = fgets( $wxr );
		if ( false === $line || ! preg_match( '#<wp:attachment_url><!\[CDATA\[(.+?)\]\]></wp:attachment_url>#', $line, $match ) ) {
			continue;
		}
		$url = $match[1];

		// Only files in this site's uploads; others (offloaded media) are left to the importer.
		if ( 0 !== strpos( $url, $baseurl ) ) {
			continue;
		}
		$relative = rawurldecode( substr( $url, strlen( $baseurl ) ) );
		$path     = realpath( $uploads['basedir'] . '/' . $relative );
		$entry    = 'uploads/' . $relative;

		if ( ! $path || 0 !== strpos( $path, $basedir . DIRECTORY_SEPARATOR ) || ! is_readable( $path ) || ! is_file( $path ) ) {
			continue;
		}
		if ( false === Tar\header_block( $entry, 0, 0 ) ) {
			continue; // Name too long for ustar: the importer can still download it.
		}

		$files[ $url ] = array(
			'entry' => $entry,
			'path'  => $path,
		);
		$files        += preview_files( $url, $path, $entry );
	}

	return $files;
}

/**
 * The preview images WordPress made of an attachment that isn't an image (a
 * PDF's first page, with Imagick and Ghostscript: file-pdf.jpg and its
 * sizes, in its metadata's `sizes`), keyed by URL like media_files(). The
 * other site may not be able to make them again (Playground, hosts without
 * Ghostscript): import-previews.php puts them back. Images get their sizes
 * made again from the original.
 *
 * @param string $url   Attachment URL.
 * @param string $path  Its file.
 * @param string $entry Its entry in the bundle.
 * @return array<string, array{entry: string, path: string}>
 */
function preview_files( $url, $path, $entry ) {
	$type = (string) wp_check_filetype( $path )['type'];
	if ( '' === $type || 0 === strpos( $type, 'image/' ) ) {
		return array();
	}
	$id   = attachment_url_to_postid( $url );
	$meta = $id ? wp_get_attachment_metadata( $id ) : false;
	$dir  = dirname( $path );
	$out  = array();
	foreach ( is_array( $meta ) && is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $size ) {
		$file = is_array( $size ) ? (string) ( $size['file'] ?? '' ) : '';
		if ( '' === $file || wp_basename( $file ) !== $file || 0 !== strpos( (string) wp_check_filetype( $file )['type'], 'image/' ) ) {
			continue;
		}
		$real = realpath( $dir . '/' . $file );
		if ( ! $real || dirname( $real ) !== realpath( $dir ) || ! is_readable( $real ) || ! is_file( $real ) ) {
			continue;
		}
		$name = dirname( $entry ) . '/' . $file;
		if ( false === Tar\header_block( $name, 0, 0 ) ) {
			continue;
		}
		$out[ dirname( $url ) . '/' . $file ] = array(
			'entry' => $name,
			'path'  => $real,
		);
	}

	return $out;
}

/*
 * Import.
 */

/**
 * Unpacks a bundle: the WXR into `$wxr_target`, the attachment files into a
 * new private folder (with a copy of the manifest).
 *
 * @param string $tar        Decompressed bundle.
 * @param string $wxr_target File to write the WXR to.
 * @return string|WP_Error Folder holding the files.
 */
function unpack_bundle( $tar, $wxr_target ) {
	$manifest = read_manifest( $tar );
	if ( is_wp_error( $manifest ) ) {
		return $manifest;
	}

	$dir = create_folder();
	if ( is_wp_error( $dir ) ) {
		return $dir;
	}

	$wxr_name  = $manifest['wxr'][0];
	$entries   = array_flip( array_filter( $manifest['files'], __NAMESPACE__ . '\is_safe_entry' ) );
	$found_wxr = false;
	$failed    = false;

	$ok = Tar\each_file(
		$tar,
		function ( $name, $size, $handle ) use ( $wxr_name, $wxr_target, $entries, $dir, &$found_wxr, &$failed ) {
			if ( $name === $wxr_name ) {
				$found_wxr = Tar\copy_to( $handle, $size, $wxr_target );
				$failed    = $failed || ! $found_wxr;
			} elseif ( isset( $entries[ $name ] ) || is_content_entry( $name ) || \Eizport\Options\FILE === $name ) {
				$target = $dir . '/' . $name;
				$failed = $failed || ! wp_mkdir_p( dirname( $target ) ) || ! Tar\copy_to( $handle, $size, $target );
			}
		}
	);

	if ( ! $ok || $failed || ! $found_wxr ) {
		delete_folder( $dir );
		return new WP_Error( 'eizport_bundle_corrupt', __( 'The .wxrz bundle is damaged or incomplete.', 'eizport' ) );
	}

	$merged = merge_post_content( $wxr_target, $dir, $manifest );
	if ( is_wp_error( $merged ) ) {
		delete_folder( $dir );
		return $merged;
	}

	file_put_contents( $dir . '/' . MANIFEST, wp_json_encode( $manifest ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

	return $dir;
}

/**
 * Whether a bundle entry is a post_content/ file.
 *
 * @param string $name Entry name.
 * @return bool
 */
function is_content_entry( $name ) {
	return 0 === strpos( $name, CONTENT_FOLDER . '/' ) && is_content_name( substr( $name, strlen( CONTENT_FOLDER ) + 1 ) );
}

/**
 * Writes the post_content/ files back into the WXR, item by item, before
 * the importer reads it: a new WXR is generated in place of the old one.
 *
 * Each item takes the file the manifest names for its original ID, or else
 * `post_content/<slug>.html` (so hand-added files work too). The
 * `eizport_post_content` filter can change or provide any item's content.
 *
 * @param string $wxr      WXR file, rewritten in place.
 * @param string $dir      Bundle folder.
 * @param array  $manifest Bundle manifest.
 * @return true|WP_Error
 */
function merge_post_content( $wxr, $dir, $manifest ) {
	$by_id = array();
	foreach ( (array) ( $manifest['post_content'] ?? array() ) as $file => $item ) {
		if ( is_array( $item ) && isset( $item['id'] ) && is_content_name( (string) $file ) ) {
			$by_id[ (int) $item['id'] ] = $file;
		}
	}
	if ( ! is_dir( $dir . '/' . CONTENT_FOLDER ) && ! has_filter( 'eizport_post_content' ) ) {
		return true;
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions
	$merged = Files\temp_file( 'wxrz-merged' );
	$in     = Files\open_read( $wxr );
	$out    = Files\open_write( $merged );
	if ( ! $in || ! $out ) {
		$in && fclose( $in );
		$out && fclose( $out );
		return new WP_Error( 'eizport_bundle_merge', __( 'The content of the .wxrz bundle could not be merged.', 'eizport' ) );
	}

	$item = null;
	while ( ! feof( $in ) ) {
		$line = fgets( $in );
		if ( false === $line ) {
			break;
		}
		if ( null === $item ) {
			if ( preg_match( '#^\s*<item>\s*$#', $line ) ) {
				$item = $line;
			} else {
				fwrite( $out, $line );
			}
			continue;
		}

		$item .= $line;
		if ( preg_match( '#^\s*</item>\s*$#', $line ) ) {
			fwrite( $out, merge_item( $item, $dir, $by_id ) );
			$item = null;
		}
	}
	if ( null !== $item ) {
		fwrite( $out, $item );
	}

	fclose( $in );
	fclose( $out );
	$ok = copy( $merged, $wxr );
	// phpcs:enable
	wp_delete_file( $merged );

	return $ok ? true : new WP_Error( 'eizport_bundle_merge', __( 'The content of the .wxrz bundle could not be merged.', 'eizport' ) );
}

/**
 * Puts one item's content file (or filtered content) into its
 * <content:encoded>.
 *
 * @param string $xml   The <item> element.
 * @param string $dir   Bundle folder.
 * @param array  $by_id Original post ID => post_content/ file name.
 * @return string
 */
function merge_item( $xml, $dir, $by_id ) {
	$item = array(
		'id'   => preg_match( '#<wp:post_id>(\d+)</wp:post_id>#', $xml, $m ) ? (int) $m[1] : 0,
		'type' => preg_match( '#<wp:post_type><!\[CDATA\[(.*?)\]\]></wp:post_type>#', $xml, $m ) ? $m[1] : '',
		'slug' => preg_match( '#<wp:post_name><!\[CDATA\[(.*?)\]\]></wp:post_name>#', $xml, $m ) ? $m[1] : '',
	);
	if ( in_array( $item['type'], CONTENT_SKIP_TYPES, true ) ) {
		return $xml;
	}

	$file = $by_id[ $item['id'] ] ?? ( '' === $item['slug'] ? '' : $item['slug'] . '.html' );
	$path = is_content_name( $file ) ? $dir . '/' . CONTENT_FOLDER . '/' . $file : '';
	if ( $path && '.json' === substr( $file, -5 ) ) {
		// A builder's design: read when the import starts (keep_designs()); the content stays.
		return $xml;
	}
	$content = $path && is_file( $path ) ? (string) file_get_contents( $path ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

	/**
	 * Filters the content an imported item gets from a .wxrz bundle.
	 *
	 * @param string|null $content Content of its post_content/ file, or null
	 *                             to keep the content in the WXR.
	 * @param array       $item    `id` (original ID), `type` and `slug`.
	 * @param string      $dir     Folder the bundle was unpacked into.
	 */
	$content = apply_filters( 'eizport_post_content', $content, $item, $dir );
	if ( ! is_string( $content ) ) {
		return $xml;
	}

	$cdata = '<![CDATA[' . str_replace( ']]>', ']]]]><![CDATA[>', $content ) . ']]>';

	return preg_replace_callback(
		'#<content:encoded>(?:<!\[CDATA\[.*?\]\]>)*</content:encoded>#s',
		function () use ( $cdata ) {
			return '<content:encoded>' . $cdata . '</content:encoded>';
		},
		$xml,
		1
	);
}

/**
 * Reads and validates the manifest of a bundle.
 *
 * @param string $tar Decompressed bundle.
 * @return array|WP_Error
 */
function read_manifest( $tar ) {
	$json = null;
	Tar\each_file(
		$tar,
		function ( $name, $size, $handle ) use ( &$json ) {
			if ( MANIFEST !== $name ) {
				return;
			}
			$json = $size <= MB_IN_BYTES ? (string) fread( $handle, $size ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			return false;
		}
	);

	$manifest = is_string( $json ) ? json_decode( $json, true ) : null;
	$newer    = is_array( $manifest ) ? newer_than_this( $manifest ) : null;
	if ( $newer ) {
		return $newer;
	}
	$valid = is_array( $manifest )
		&& is_int( $manifest['version'] ?? null ) && $manifest['version'] >= 1
		&& ! empty( $manifest['wxr'][0] ) && is_string( $manifest['wxr'][0] )
		&& isset( $manifest['files'] ) && is_array( $manifest['files'] );

	if ( ! $valid ) {
		return new WP_Error( 'eizport_bundle_manifest', __( 'The .wxrz bundle has no valid manifest.', 'eizport' ) );
	}
	// Format 2 on: the whole manifest against its schema, the one editors check it with.
	if ( $manifest['version'] >= 2 ) {
		$checked = rest_validate_value_from_schema( $manifest, schema(), MANIFEST );
		if ( is_wp_error( $checked ) ) {
			return new WP_Error(
				'eizport_bundle_manifest',
				/* translators: %s: what the schema found wrong, e.g. "manifest.json[requires] does not match pattern …". */
				sprintf( __( 'The .wxrz bundle has no valid manifest: %s', 'eizport' ), $checked->get_error_message() )
			);
		}
	}

	return $manifest;
}

/**
 * The version whose manifest JSON Schema this Eizport writes: its major.minor
 * ("1.1.0-dev" → "1.1"). Each version has its own, in schemas/<version>/,
 * frozen once released, as schemas.wp.org does with theme.json.
 *
 * @return string
 */
function schema_version() {
	return implode( '.', array_slice( explode( '.', \Eizport\VERSION ), 0, 2 ) );
}

/**
 * The URL of the manifest's JSON Schema, published by the site: the
 * manifest's "$schema", for editors.
 *
 * @return string
 */
function schema_url() {
	return 'https://eizport.github.io/schemas/' . schema_version() . '/manifest.json';
}

/**
 * The manifest's JSON Schema, from schemas/<version>/manifest.json — the file
 * the site publishes at schema_url().
 *
 * @return array
 */
function schema() {
	static $schema = null;
	if ( null === $schema ) {
		$schema = (array) json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/schemas/' . schema_version() . '/manifest.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own file.
	}

	return $schema;
}

/**
 * The Eizport version that made a bundle, from its manifest's generator
 * ("Eizport 1.1.0" → "1.1.0"), or '' when it doesn't say.
 *
 * @param array $manifest Manifest.
 * @return string
 */
function made_with( $manifest ) {
	return preg_match( '/^Eizport (\S+)$/', (string) ( $manifest['generator'] ?? '' ), $match ) ? $match[1] : '';
}

/**
 * An error when a bundle needs a newer Eizport than this one: a format
 * this version doesn't know, or a "requires" above it. Bundles made before
 * 1.1.0 (format 1) have no "requires" and read as they are.
 *
 * @param array $manifest Manifest.
 * @return WP_Error|null
 */
function newer_than_this( $manifest ) {
	$format   = $manifest['version'] ?? null;
	$requires = is_string( $manifest['requires'] ?? null ) ? $manifest['requires'] : '';
	$unknown  = is_int( $format ) && $format > FORMAT_VERSION;
	// A development copy (1.1.0-dev) reads its own version's format.
	$this_one = preg_replace( '/-.*$/', '', \Eizport\VERSION );
	if ( ! $unknown && ( '' === $requires || version_compare( $requires, $this_one, '<=' ) ) ) {
		return null;
	}

	$made = made_with( $manifest );
	return new WP_Error(
		'eizport_bundle_newer',
		sprintf(
			/* translators: 1: Eizport version that made the bundle, 2: the oldest Eizport that reads it, 3: this site's Eizport version. */
			__( 'This bundle was made with Eizport %1$s and needs Eizport %2$s or newer; this site has %3$s. Update Eizport, then import again.', 'eizport' ),
			'' !== $made ? $made : __( 'a newer version', 'eizport' ),
			'' !== $requires ? $requires : ( '' !== $made ? $made : __( 'a newer version', 'eizport' ) ),
			\Eizport\VERSION
		)
	);
}

/**
 * Whether a bundle entry may be written: under uploads/, no traversal, and a
 * file type WordPress allows to be uploaded (never .php and the like).
 *
 * @param mixed $entry Entry name from the manifest.
 * @return bool
 */
function is_safe_entry( $entry ) {
	if ( ! is_string( $entry ) || 0 !== strpos( $entry, 'uploads/' ) || preg_match( '#(^|/)\.\.?(/|$)|\\\\|\x00|//#', $entry ) ) {
		return false;
	}
	$type = wp_check_filetype( basename( $entry ) );

	return ! empty( $type['ext'] ) && ! empty( $type['type'] );
}

/**
 * Creates a folder with an unguessable name for one bundle's files.
 *
 * @return string|WP_Error
 */
function create_folder() {
	$dir = Files\tmp_folder( wp_generate_password( 24, false ) );

	if ( ! $dir ) {
		return new WP_Error( 'eizport_bundle_folder', __( 'Could not create a folder for the .wxrz bundle.', 'eizport' ) );
	}

	return $dir;
}

/**
 * Folders of bundles being imported (or abandoned).
 *
 * @return string[]
 */
function folders() {
	$folders = array();
	foreach ( (array) glob( Files\tmp_path() . '/*', GLOB_ONLYDIR ) as $dir ) {
		if ( preg_match( '/^[A-Za-z0-9]{24}$/', basename( (string) $dir ) ) ) {
			$folders[] = $dir;
		}
	}

	return $folders;
}

/**
 * Deletes a bundle folder, only if it is one of ours: in uploads/eizport/tmp/;
 * then tmp/ itself, if nothing else is left in it.
 *
 * @param string $dir Folder.
 */
function delete_folder( $dir ) {
	$root = realpath( Files\tmp_path() );
	$real = realpath( $dir );
	if ( ! $real || ! $root || dirname( $real ) !== $root ) {
		return;
	}

	Files\delete_tree( $real );
	Files\delete_tmp_if_empty();
}

/**
 * Answers the importer's attachment downloads from a bundle folder. URLs not
 * in the bundle go to the network as usual.
 *
 * @param string $dir Bundle folder.
 * @return callable The `pre_http_request` filter added, to remove it later.
 */
function serve_files( $dir ) {
	$manifest = json_decode( (string) file_get_contents( $dir . '/' . MANIFEST ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	$files    = is_array( $manifest['files'] ?? null ) ? $manifest['files'] : array();

	$filter = function ( $response, $args, $url ) use ( $dir, $files ) {
		if ( false !== $response || ! isset( $files[ $url ] ) || ! is_safe_entry( $files[ $url ] ) ) {
			return $response;
		}
		$path = $dir . '/' . $files[ $url ];
		if ( ! is_file( $path ) ) {
			return $response;
		}

		$body = '';
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			copy( $path, $args['filename'] );
		} else {
			$body = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}

		return array(
			'headers'  => array(
				'content-type'   => wp_check_filetype( $path )['type'],
				'content-length' => (string) filesize( $path ),
			),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => $args['filename'] ?? null,
		);
	};
	add_filter( 'pre_http_request', $filter, 10, 3 );

	return $filter;
}

/**
 * The options file of an unpacked bundle.
 *
 * @param string $dir Bundle folder.
 * @return array|null
 */
function read_options( $dir ) {
	$path = $dir . '/' . \Eizport\Options\FILE;
	$data = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

	return is_array( $data ) && isset( $data['options'] ) && is_array( $data['options'] ) ? $data : null;
}

/**
 * Keeps the bundle's design files (post_content/<slug>.json: a page
 * builder's design) for when the import ends — import-elementor.php reads
 * them by the item's original ID. Read when the import starts: the
 * importer's screen unpacks the bundle on one request and imports on the
 * next, and deletes the folder before `import_end`.
 *
 * @param string $dir Bundle folder.
 */
function keep_designs( $dir ) {
	$manifest = is_file( $dir . '/manifest.json' ) ? json_decode( (string) file_get_contents( $dir . '/manifest.json' ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	foreach ( (array) ( $manifest['post_content'] ?? array() ) as $file => $item ) {
		$path = $dir . '/' . CONTENT_FOLDER . '/' . $file;
		if ( is_array( $item ) && isset( $item['id'] ) && is_content_name( (string) $file ) && '.json' === substr( (string) $file, -5 ) && is_file( $path ) ) {
			$GLOBALS['eizport_content_data'][ (int) $item['id'] ] = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
	}
}

/**
 * The options an import sets without asking: the ones of the option groups
 * (with the ones plugins add), the options pointing to a post and what goes
 * with them, the active theme's theme mods and the widgets. Any other one
 * in a file (exported by name) is someone else's choice: it waits for
 * whoever imports to approve it (other_options()).
 *
 * @param string $name Option name.
 * @return bool
 */
function is_known_option( $name ) {
	static $known = null;
	if ( null === $known ) {
		$known = array( 'theme_mods_' . get_stylesheet(), 'sidebars_widgets' );
		foreach ( \Eizport\Options\groups() as $group ) {
			$known = array_merge( $known, (array) ( $group['options'] ?? array() ) );
		}
		foreach ( \Eizport\Options\linked_options() as $option => $linked ) {
			$known = array_merge( $known, array( (string) $option ), (array) ( $linked['with'] ?? array() ) );
		}
		$known = array_flip( array_merge( $known, \Eizport\Options\FRONT_OPTIONS ) );
	}

	return isset( $known[ $name ] ) || 0 === strpos( $name, 'widget_' );
}

/**
 * The options of a file that wait for approval: not known (is_known_option())
 * and not one an import never sets.
 *
 * @param array|null $data The options file's data.
 * @return string[] Names.
 */
function other_options( $data ) {
	require_once __DIR__ . '/apply-options.php';
	$names = array_keys( is_array( $data ) && isset( $data['options'] ) && is_array( $data['options'] ) ? $data['options'] : array() );

	return array_values(
		array_filter(
			array_map( 'strval', $names ),
			function ( $name ) {
				return ! is_known_option( $name ) && ! eizport_never_set_option( $name );
			}
		)
	);
}

/**
 * The options file's data with only the options this import may set: the
 * known ones and, of the others, the ones whoever imports approved — on a
 * network, only for who may manage the network's options (a site admin
 * can't set any option there otherwise).
 *
 * @param array    $data     The options file's data.
 * @param string[] $approved Other options approved.
 * @return array
 */
function with_allowed_options( $data, $approved = array() ) {
	if ( ! isset( $data['options'] ) || ! is_array( $data['options'] ) ) {
		return $data;
	}
	$may      = ! is_multisite() || current_user_can( 'manage_network_options' );
	$approved = $may ? array_map( 'strval', (array) $approved ) : array();
	foreach ( array_keys( $data['options'] ) as $name ) {
		if ( ! is_known_option( (string) $name ) && ! in_array( (string) $name, $approved, true ) ) {
			unset( $data['options'][ $name ] );
		}
	}

	return $data;
}

/**
 * Sets a bundle's options when the import ends, with the IDs they hold
 * mapped to the imported items. The data is read before: the importer
 * deletes the bundle folder before `import_end`.
 *
 * @param array|null $data     The options file's data.
 * @param string[]   $approved Options outside the groups whoever imports approved (with_allowed_options()).
 * @return callable|null The action added, to remove it later.
 */
function apply_options_at_end( $data, $approved = array() ) {
	if ( ! $data ) {
		return null;
	}
	require_once __DIR__ . '/apply-options.php';
	$data = with_allowed_options( $data, $approved );

	// ACF's post types, taxonomies and field groups before the items that use them (import-advanced-custom-fields.php).
	// And Elementor's templates and site settings, applied when it ends (import-elementor.php).
	if ( doing_action( 'import_start' ) ) {
		eizport_acf_start( $data );
		eizport_elementor_start( $data );
	} else {
		add_action(
			'import_start',
			function () use ( $data ) {
				eizport_acf_start( $data );
				eizport_elementor_start( $data );
			}
		);
	}

	$action = function () use ( $data ) {
		$importer = $GLOBALS['wp_import'] ?? null;
		// Names of the options set, for whoever runs the import.
		$GLOBALS['eizport_applied_options'] = eizport_apply_options(
			$data,
			is_object( $importer ) ? (array) $importer->processed_posts : array(),
			is_object( $importer ) ? (array) $importer->processed_terms : array(),
			is_object( $importer ) ? eizport_urls_with_source( (array) $importer->url_remap, function_exists( 'eizport_source_home' ) ? eizport_source_home( $importer ) : (string) $importer->base_url ) : array()
		);
		// ACF's items, imported when the import started (import-advanced-custom-fields.php).
		if ( ! empty( $GLOBALS['eizport_acf_imported'] ) ) {
			$GLOBALS['eizport_applied_options'][] = 'advanced-custom-fields';
		}
	};
	add_action( 'import_end', $action );

	return $action;
}

/*
 * .zip bundles: the same entries as a .wxrz (manifest, WXR, options,
 * post_content/, uploads/) in a plain .zip, by Settings → Export → "Bundle
 * as .zip". Written by turning the tar into a .zip, read by turning the
 * .zip back into a tar, so both go through the same code.
 */

/**
 * Whether a file is a .zip (by its magic bytes).
 *
 * @param string $path File.
 * @return bool
 */
function is_zip( $path ) {
	$handle = Files\open_read( $path );
	if ( ! $handle ) {
		return false;
	}
	$magic = fread( $handle, 4 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

	return "PK\x03\x04" === $magic;
}

/**
 * Whether a bundle entry name may be unpacked: the manifest, a WXR at the
 * top, the options file, a post_content/ file or an uploads/ file.
 *
 * @param string $name Entry name.
 * @return bool
 */
function is_bundle_entry( $name ) {
	return MANIFEST === $name
		|| \Eizport\Options\FILE === $name
		|| (bool) preg_match( '/^[^\/\\\\]+\.xml$/', $name )
		|| is_content_entry( $name )
		|| is_safe_entry( $name );
}

/**
 * The term meta holding an attachment ID of the terms a WXR's items use
 * (taxonomies and keys from the `eizport_term_media` filter).
 *
 * @param resource $wxr The captured WXR.
 * @return array Taxonomy => term slug => meta key => attachment ID.
 */
function term_media_of( $wxr ) {
	$keys = \Eizport\Import\term_media_keys();
	if ( ! $keys ) {
		return array();
	}
	$matches = array();
	rewind( $wxr );
	while ( ! feof( $wxr ) ) {
		$line = fgets( $wxr );
		if ( false !== $line && preg_match_all( '/<category domain="([^"]+)" nicename="([^"]+)"/', $line, $found, PREG_SET_ORDER ) ) {
			$matches = array_merge( $matches, $found );
		}
	}
	rewind( $wxr );
	$media = array();
	foreach ( $matches as $match ) {
		$taxonomy = html_entity_decode( $match[1] );
		$slug     = rawurldecode( html_entity_decode( $match[2] ) );
		if ( empty( $keys[ $taxonomy ] ) || isset( $media[ $taxonomy ][ $slug ] ) ) {
			continue;
		}
		$term = get_term_by( 'slug', $slug, $taxonomy );
		if ( ! $term ) {
			continue;
		}
		foreach ( (array) $keys[ $taxonomy ] as $key ) {
			$id = (int) get_term_meta( $term->term_id, $key, true );
			if ( $id ) {
				$media[ $taxonomy ][ $slug ][ $key ] = $id;
			}
		}
	}

	return $media;
}

/**
 * Writes the entries of a tar bundle into a .zip.
 *
 * @param string $tar Uncompressed tar bundle.
 * @param string $zip File to write.
 * @return bool
 */
function tar_to_zip( $tar, $zip ) {
	$dir = Files\tmp_folder( wp_generate_password( 24, false ) );
	if ( ! $dir ) {
		return false;
	}
	$entries = array();
	$failed  = false;
	$ok      = Tar\each_file(
		$tar,
		function ( $name, $size, $handle ) use ( $dir, &$entries, &$failed ) {
			if ( ! is_bundle_entry( $name ) ) {
				return;
			}
			$path   = $dir . '/' . $name;
			$failed = $failed || ! wp_mkdir_p( dirname( $path ) ) || ! Tar\copy_to( $handle, $size, $path );

			$entries[ $name ] = array( 'path' => $path );
		}
	);
	$written = $ok && ! $failed && $entries && \Eizport\Playground\create_zip( $zip, $entries );
	delete_folder( $dir );

	return $written;
}

/**
 * Turns a .zip bundle into an uncompressed tar bundle, entry by entry (only
 * the bundle's own kinds of entries; within the size a .wxrz may expand to).
 *
 * @param string $zip .zip bundle.
 * @param string $tar File to write.
 * @return true|WP_Error
 */
function zip_to_tar( $zip, $tar ) {
	$damaged = new WP_Error( 'eizport_bundle_corrupt', __( 'The .zip bundle is damaged, incomplete or not a bundle.', 'eizport' ) );
	$dir     = Files\tmp_folder( wp_generate_password( 24, false ) );
	if ( ! $dir ) {
		return $damaged;
	}

	$names = unzip_entries( $zip, $dir );
	if ( ! in_array( MANIFEST, $names, true ) ) {
		delete_folder( $dir );
		return $damaged;
	}

	$out = Files\open_write( $tar );
	if ( ! $out ) {
		delete_folder( $dir );
		return $damaged;
	}
	ob_start(
		function ( $buffer ) use ( $out ) {
			fwrite( $out, $buffer ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			return '';
		},
		64 * KB_IN_BYTES
	);
	// The manifest first, as in a .wxrz.
	usort(
		$names,
		function ( $a, $b ) {
			return (int) ( MANIFEST !== $a ) - (int) ( MANIFEST !== $b );
		}
	);
	foreach ( $names as $name ) {
		Tar\print_entry( $name, $dir . '/' . $name );
	}
	Tar\print_end();
	ob_end_flush();
	fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	delete_folder( $dir );

	return true;
}

/**
 * Copies a .zip entry to a file in blocks, counting the bytes it really
 * inflates to: an entry can declare any size, so the budget is checked on
 * what is written, never on what the archive says. Never loads it whole.
 *
 * @param \ZipArchive $zip    Open archive.
 * @param int         $index  Entry.
 * @param string      $target File to write.
 * @param int         $budget Bytes left for the whole extraction.
 * @return int|false Bytes written, or false when it failed or went over the budget (the file is removed).
 */
function copy_zip_entry( $zip, $index, $target, $budget ) {
	$from = $zip->getStream( (string) $zip->getNameIndex( $index ) );
	$to   = $from && wp_mkdir_p( dirname( $target ) ) ? fopen( $target, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a file in our own folder.
	if ( ! $from || ! $to ) {
		return false;
	}
	$written = 0;
	while ( ! feof( $from ) ) {
		$block = fread( $from, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		if ( false === $block ) {
			break;
		}
		$written += strlen( $block );
		if ( $written > $budget || false === fwrite( $to, $block ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$written = -1;
			break;
		}
	}
	fclose( $from ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	fclose( $to ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	if ( $written < 0 ) {
		wp_delete_file( $target );
		return false;
	}

	return $written;
}

/**
 * Extracts a .zip's bundle entries into a folder, with ZipArchive — none
 * without it: core's PclZip inflates a whole entry in memory, whatever size
 * the archive declares.
 *
 * @param string $zip .zip file.
 * @param string $dir Folder.
 * @return string[] Names extracted.
 */
function unzip_entries( $zip, $dir ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return array();
	}
	$archive = new \ZipArchive();
	if ( true !== $archive->open( $zip ) ) {
		return array();
	}
	$names = array();
	$left  = Wxrz\max_bytes();
	for ( $i = 0; $i < $archive->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive's.
		$name = (string) $archive->getNameIndex( $i );
		if ( ! is_bundle_entry( $name ) ) {
			continue;
		}
		$written = copy_zip_entry( $archive, $i, $dir . '/' . $name, $left );
		if ( false === $written ) {
			break;
		}
		$left   -= $written;
		$names[] = $name;
	}
	$archive->close();

	return $names;
}

/**
 * Whether a .zip is a bundle (it has a manifest), not a Playground .zip.
 *
 * @param string $zip .zip file.
 * @return bool
 */
function is_zip_bundle( $zip ) {
	if ( ! is_zip( $zip ) ) {
		return false;
	}
	if ( class_exists( 'ZipArchive' ) ) {
		$archive = new \ZipArchive();
		if ( true !== $archive->open( $zip ) ) {
			return false;
		}
		$bundle = false !== $archive->locateName( MANIFEST ) && false === $archive->locateName( 'blueprint.json' );
		$archive->close();

		return $bundle;
	}
	require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
	$names = wp_list_pluck( (array) ( new \PclZip( $zip ) )->listContent(), 'filename' );

	return in_array( MANIFEST, $names, true ) && ! in_array( 'blueprint.json', $names, true );
}
