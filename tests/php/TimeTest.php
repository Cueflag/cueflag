<?php
namespace Cueflag\Tests;

use Cueflag\Time;
use PHPUnit\Framework\Attributes\DataProvider;

final class TimeTest extends TestCase {
	public static function valid(): array {
		return array(
			'zero'              => array( '0:00', 0.0 ),
			'm:ss'              => array( '3:41', 221.0 ),
			'minutes past 59'   => array( '62:41', 3761.0 ),   // Presto chapters on 11884 use this
			'h:mm:ss'           => array( '1:02:41', 3761.0 ),
			'bare seconds'      => array( '95', 95.0 ),
			'fraction'          => array( '0:04.5', 4.5 ),
			'padded'            => array( ' 05:41 ', 341.0 ),
			'number'            => array( 12, 12.0 ),
			'hundredths'        => array( '1:05.25', 65.25 ),
		);
	}

	#[DataProvider( 'valid' )]
	public function test_to_seconds( string|int $in, float $expected ): void {
		$this->assertSame( $expected, Time::to_seconds( $in ) );
	}

	public static function invalid(): array {
		return array( array( '' ), array( 'abc' ), array( '1:60' ), array( '1:60:00' ), array( '1:2:3:4' ), array( '-5' ), array( '1:' ), array( "1\n:05" ), array( "1:05\n:00" ) );
	}

	#[DataProvider( 'invalid' )]
	public function test_rejects( string $in ): void {
		$this->assertNull( Time::to_seconds( $in ) );
	}

	public function test_rejects_non_finite_and_huge_numbers(): void {
		$this->assertNull( Time::to_seconds( INF ) );
		$this->assertNull( Time::to_seconds( NAN ) );
		$this->assertNull( Time::to_seconds( 86400 * 7 + 1 ) );
		$this->assertNull( Time::to_seconds( '200:00:00' ) );
		$this->assertSame( 604800.0, Time::to_seconds( 86400 * 7 ) );
	}

	public function test_format(): void {
		$this->assertSame( '0:00', Time::format( 0 ) );
		$this->assertSame( '3:41', Time::format( 221 ) );
		$this->assertSame( '1:02:41', Time::format( 3761 ) );
		$this->assertSame( '1:02:41', Time::format( 3761.9 ) );
		$this->assertSame( '59:59', Time::format( 3599 ) );
		$this->assertSame( '1:00:00', Time::format( 3600 ) );
	}
}
