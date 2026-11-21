<?php
/**
 * Attempts unit tests: the per-minute limit of sign-in links.
 *
 * @package Scanfully\Tests\Unit\Login
 */

namespace Scanfully\Tests\Unit\Login;

use Brain\Monkey\Functions;
use Scanfully\Login\Attempts;
use Scanfully\Tests\Unit\Manage\FakeWpdb;
use Yoast\WPTestUtils\BrainMonkey\TestCase;

/**
 * @covers \Scanfully\Login\Attempts
 */
final class AttemptsTest extends TestCase {

	private const NOW = 1800000000;

	private FakeWpdb $db;

	/**
	 * In-memory transients.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = [];

	protected function setUp(): void {
		parent::setUp();
		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db;
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * The name of a minute's row.
	 *
	 * @param int $now A time in the minute.
	 *
	 * @return string
	 */
	private static function row( int $now ): string {
		return Attempts::PREFIX . (int) floor( $now / MINUTE_IN_SECONDS );
	}

	public function test_links_are_counted_per_minute_in_the_options_table(): void {
		for ( $i = 1; $i <= Attempts::LIMIT; $i++ ) {
			$this->assertSame( $i, Attempts::take( self::NOW ) );
		}
		$this->assertSame( Attempts::LIMIT + 1, Attempts::take( self::NOW ), 'the first refused link' );
		$this->assertSame( Attempts::LIMIT + 2, Attempts::take( self::NOW ) );
		$this->assertSame( Attempts::LIMIT + 2, Attempts::take( self::NOW ) );

		$this->assertSame( [ self::row( self::NOW ) => (string) ( Attempts::LIMIT + 1 ) ], $this->db->rows, 'a burst writes nothing beyond the first refused link' );
		$this->assertSame( [], $this->transients, 'no transient, which an object cache would keep' );
	}

	public function test_the_next_minute_counts_afresh_and_old_minutes_are_removed(): void {
		$minute = self::NOW - ( self::NOW % MINUTE_IN_SECONDS );
		$this->db->add( self::row( $minute - 600 ), '4' );
		$this->db->add( 'scanfully_other_option', '7' );
		Attempts::take( $minute - 60 );
		Attempts::take( $minute - 60 );

		$this->assertSame( 1, Attempts::take( $minute ) );
		$this->assertSame(
			[
				'scanfully_other_option'  => '7',
				self::row( $minute - 60 ) => '2',
				self::row( $minute )      => '1',
			],
			$this->db->rows,
			'the last minute stays, older ones go, other options are left alone'
		);
		$this->assertSame( 2, Attempts::take( $minute + 59 ) );
	}

	public function test_a_link_counted_at_the_same_moment_moves_this_one_up(): void {
		// Another request counts its link between this one's read of the
		// count and its own add: this one reads its real place and is
		// refused, so no more than LIMIT links pass.
		$this->db->add( self::row( self::NOW ), (string) ( Attempts::LIMIT - 1 ) );
		$db              = new class() extends \stdClass {
			/**
			 * The table.
			 *
			 * @var FakeWpdb
			 */
			public FakeWpdb $inner;

			/**
			 * Whether the other request counted.
			 *
			 * @var bool
			 */
			public bool $raced = false;

			public string $options = 'wp_options';

			public function prepare( string $sql, ...$args ): array {
				return $this->inner->prepare( $sql, ...$args );
			}

			public function esc_like( string $text ): string {
				return $this->inner->esc_like( $text );
			}

			public function get_var( array $prepared ): ?string {
				return $this->inner->get_var( $prepared );
			}

			public function query( array $prepared ): int {
				if ( ! $this->raced ) {
					$this->raced = true;
					$this->inner->query( $prepared );
				}
				return $this->inner->query( $prepared );
			}
		};
		$db->inner       = $this->db;
		$GLOBALS['wpdb'] = $db;

		$this->assertSame( Attempts::LIMIT + 1, Attempts::take( self::NOW ) );
	}

	public function test_links_refused_before_the_limit_are_counted_apart_in_a_transient(): void {
		for ( $i = 1; $i <= Attempts::LIMIT + 1; $i++ ) {
			$this->assertSame( $i, Attempts::take_unsigned( self::NOW ) );
		}
		$this->assertSame( Attempts::LIMIT + 2, Attempts::take_unsigned( self::NOW ) );
		$this->assertSame( 1, Attempts::take_unsigned( self::NOW + MINUTE_IN_SECONDS ), 'the next minute' );

		$this->assertSame( [], $this->db->rows, 'nothing in the limit\'s rows' );
		$this->assertSame( 1, Attempts::take( self::NOW ), 'the limit is untouched' );
	}
}
