<?php
namespace Cueflag\Tests;

use Brain\Monkey\Functions;
use Cueflag\SrtUploads;
use PHPUnit\Framework\Attributes\DataProvider;

/** The narrow wp_check_filetype_and_ext filter that lets an .srt upload through. */
final class SrtUploadsTest extends TestCase {
	private const SRT   = "1\n00:00:01,000 --> 00:00:02,000\nHello\n";
	private const FALSE = array( 'ext' => false, 'type' => false, 'proper_filename' => false );
	private string $dir;
	private bool $can = true;

	protected function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/cueflag-srt-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
		$this->can = true;
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => $this->can && 'upload_files' === $cap );
	}

	protected function tearDown(): void {
		foreach ( glob( $this->dir . '/*' ) ?: array() as $f ) {
			unlink( $f );
		}
		rmdir( $this->dir );
		parent::tearDown();
	}

	private function run_check( string $body, string $name = 'lesson.srt', string $mime = 'application/x-subrip', array $data = self::FALSE ): mixed {
		$path = $this->dir . '/upload.tmp';
		file_put_contents( $path, $body );
		return SrtUploads::check( $data, $path, $name, null, $mime );
	}

	public static function accepted(): array {
		return array(
			'plain'  => array( self::SRT ),
			'BOM'    => array( "\xEF\xBB\xBF" . self::SRT ),
			'CRLF'   => array( str_replace( "\n", "\r\n", self::SRT ) ),
			'dots'   => array( "1\n00:00:01.000 --> 00:00:02.000\nHi\n" ),
			'blanks' => array( "\n\n 12 \n00:10:01,000 --> 00:10:02,000\nHi\n" ),
		);
	}

	#[DataProvider( 'accepted' )]
	public function test_an_srt_for_someone_who_can_upload_is_accepted( string $body ): void {
		$r = $this->run_check( $body, 'Lesson.SRT', 'application/x-subrip', array( 'ext' => false, 'type' => false, 'proper_filename' => 'x.srt' ) );
		$this->assertSame( array( 'ext' => 'srt', 'type' => 'text/plain', 'proper_filename' => 'x.srt' ), $r );
	}

	public function test_no_upload_files_capability_leaves_it(): void {
		$this->can = false;
		$this->assertSame( self::FALSE, $this->run_check( self::SRT ) );
	}

	public function test_a_multibyte_character_cut_at_the_2_kb_read_does_not_matter(): void {
		// The 2 KB read ends in the middle of "é" (2 bytes), as it may in any UTF-8 file.
		$head = self::SRT . str_repeat( 'a', 2047 - strlen( self::SRT ) ) . 'é';
		$this->assertSame( 2049, strlen( $head ) );
		$r = $this->run_check( $head . str_repeat( 'b', 100 ) );
		$this->assertSame( 'srt', $r['ext'] );
	}

	public static function other_content(): array {
		return array(
			'html'    => array( "<html><body>1\n00:00:01,000 --> 00:00:02,000</body></html>" ),
			'php'     => array( "<?php system( \$_GET['c'] ); // 1\n00:00:01,000 --> 00:00:02,000\n" ),
			'timing first' => array( "00:00:01,000 --> 00:00:02,000\nHello\n" ),
			'late'    => array( str_repeat( 'x', 3000 ) . "\n1\n00:00:01,000 --> 00:00:02,000\nHi\n" ),
			'empty'   => array( '' ),
		);
	}

	#[DataProvider( 'other_content' )]
	public function test_content_that_is_not_srt_is_left_alone( string $body ): void {
		$this->assertSame( self::FALSE, $this->run_check( $body ) );
	}

	public function test_other_names_types_and_answers_are_left_alone(): void {
		$this->assertSame( self::FALSE, $this->run_check( self::SRT, 'notes.txt' ), 'a .txt that reads as x-subrip' );
		$this->assertSame( self::FALSE, $this->run_check( self::SRT, 'lesson.vtt' ) );
		$this->assertSame( self::FALSE, $this->run_check( self::SRT, 'lesson.srt.php' ) );
		$this->assertSame( self::FALSE, $this->run_check( self::SRT, 'lesson.srt', 'text/plain' ), 'another detected type' );
		$this->assertSame( self::FALSE, $this->run_check( self::SRT, 'lesson.srt', 'text/html' ) );
		$set = array( 'ext' => 'srt', 'type' => 'text/plain', 'proper_filename' => false );
		$this->assertSame( $set, $this->run_check( self::SRT, 'lesson.srt', 'application/x-subrip', $set ), 'already allowed' );
		$other = array( 'ext' => 'txt', 'type' => 'text/plain', 'proper_filename' => false );
		$this->assertSame( $other, $this->run_check( self::SRT, 'lesson.srt', 'application/x-subrip', $other ), 'ext already set' );
		$this->assertSame( self::FALSE, SrtUploads::check( self::FALSE, $this->dir . '/missing.tmp', 'lesson.srt', null, 'application/x-subrip' ), 'no file' );
	}
}
