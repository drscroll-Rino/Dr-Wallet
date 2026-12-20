<?php
/**
 * The plugin's own Arabic list (languages/dr-wallet-ar.php) is built from the .po file and covers every string.
 *
 * @package DrWallet
 */

namespace DrWallet\Tests;

use PHPUnit\Framework\TestCase;

final class TranslationsTest extends TestCase {

	/** @return array<string,string> msgid => msgstr of a .po / .pot file. */
	private static function po( string $file ): array {
		$out = array();
		foreach ( preg_split( '/\n\s*\n/', (string) file_get_contents( $file ) ) as $blk ) {
			if ( ! preg_match( '/^msgid ((?:".*"\n?)+)/m', $blk, $m ) || ! preg_match( '/^msgstr ((?:".*"\n?)+)/m', $blk, $n ) ) {
				continue;
			}
			$join = static function ( string $s ): string {
				preg_match_all( '/"(.*)"/', $s, $p );
				return stripcslashes( implode( '', $p[1] ) );
			};
			$id = $join( $m[1] );
			if ( '' !== $id ) {
				$out[ $id ] = $join( $n[1] );
			}
		}
		return $out;
	}

	public function test_the_built_list_matches_the_po_file_and_covers_every_string() {
		$dir  = dirname( __DIR__ ) . '/languages/';
		$list = include $dir . 'dr-wallet-ar.php';
		$po   = self::po( $dir . 'dr-wallet-ar.po' );
		$this->assertIsArray( $list );
		ksort( $po );
		ksort( $list );
		$this->assertSame( $po, $list, 'Run python3 bin/build.py after editing the .po file.' );
		foreach ( array_keys( self::po( $dir . 'dr-wallet.pot' ) ) as $id ) {
			$this->assertArrayHasKey( $id, $list, 'Not translated: ' . $id );
		}
		$this->assertSame( 'حفظ', $list['Save'] );
	}
}
