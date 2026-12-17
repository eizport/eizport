/**
 * After `wp-build` and postbuild: fails the build when a bundled package
 * reaches into WordPress's private APIs.
 *
 * Why: a package bundled into build/routes/* (@wordpress/dataviews) that calls
 * `unlock( wp.components.privateApis )` depends on what WordPress's own
 * components package happens to export privately. That is not a contract:
 * WordPress 7.2 dropped controls that dataviews 17 took from there, and every
 * Eizport screen crashed with React error #130 (1.1.4). A bundled package must
 * carry its own copy of what it needs.
 *
 * Run: node bin/check-build.mjs (part of `npm run build`).
 */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';

const BUILD = new URL( '../build/', import.meta.url ).pathname;

// The non-minified bundles keep the import names (`unlock2(import_components…`).
const PRIVATE = /\bunlock\d*\(\s*import_\w+\.privateApis\b/;

function jsFiles( dir ) {
	return readdirSync( dir ).flatMap( ( name ) => {
		const path = join( dir, name );
		if ( statSync( path ).isDirectory() ) {
			return jsFiles( path );
		}
		return name.endsWith( '.js' ) && ! name.endsWith( '.min.js' ) ? [ path ] : [];
	} );
}

const found = [];
for ( const file of jsFiles( BUILD ) ) {
	const source = readFileSync( file, 'utf8' );
	const lines = source.split( '\n' );
	lines.forEach( ( line, index ) => {
		if ( PRIVATE.test( line ) ) {
			found.push( `${ file.replace( BUILD, 'build/' ) }:${ index + 1 }` );
		}
	} );
}

if ( found.length ) {
	console.error(
		`check-build: ${ found.length } place(s) in the build unlock a WordPress private API ` +
			'(a bundled package depends on what core exports privately). First ones:\n  ' +
			found.slice( 0, 10 ).join( '\n  ' )
	);
	process.exit( 1 );
}
console.log( 'check-build: no bundled code unlocks a WordPress private API.' );
