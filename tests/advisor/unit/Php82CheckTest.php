<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The PHP 8.2 check (WP-21d audit F-06, WP-21f): it flags every construct and API that is newer than 8.2, passes
 * valid 8.2 code, and finds nothing in the shipped tree.
 */
class Php82CheckTest extends TestCase {

	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 3 ) . '/bin/lib/Php82Check.php';
	}

	private function rules( string $body ): array {
		return array_column( \Php82Check::check_source( "<?php\n" . $body ), 'rule' );
	}

	/**
	 * @dataProvider newer_than_82
	 */
	public function test_flags_code_newer_than_82( string $code, string $needle ) {
		$found = implode( '|', $this->rules( $code ) );
		$this->assertStringContainsString( $needle, $found, $code );
	}

	public static function newer_than_82() {
		return array(
			'typed constant'       => array( 'class A { const string X = "a"; }', 'typed class constant' ),
			'typed public const'   => array( 'class A { public const int X = 1; }', 'typed class constant' ),
			'typed nullable const' => array( 'class A { private const ?array X = null; }', 'typed class constant' ),
			'dynamic const fetch'  => array( '$a = A::{$name};', 'dynamic class constant fetch' ),
			'property hooks'       => array( 'class A { public string $x { get => "a"; } }', 'property hooks' ),
			'asymmetric'           => array( 'class A { public private(set) int $x = 1; }', 'asymmetric visibility' ),
			'asymmetric protected' => array( 'class A { public protected(set) int $x = 1; }', 'asymmetric visibility' ),
			'pipe'                 => array( '$a = $x |> trim( ... );', 'pipe operator' ),
			'json_validate'        => array( '$a = json_validate( "{}" );', 'json_validate()' ),
			'mb_str_pad'           => array( '$a = \mb_str_pad( "a", 3 );', 'mb_str_pad()' ),
			'array_find'           => array( '$a = array_find( $x, "f" );', 'array_find()' ),
			'array_first'          => array( '$a = array_first( $x );', 'array_first()' ),
			'str_increment'        => array( '$a = str_increment( "a" );', 'str_increment()' ),
			'DateException'        => array( 'try {} catch ( \DateMalformedStringException $e ) {}', 'DateMalformedStringException' ),
			'Dom HTMLDocument'     => array( '$d = \Dom\HTMLDocument::createFromString( "" );', 'Dom\\HTMLDocument' ),
		);
	}

	/**
	 * @dataProvider valid_82
	 */
	public function test_passes_valid_82_code( string $code ) {
		$this->assertSame( array(), $this->rules( $code ), $code );
	}

	public static function valid_82() {
		return array(
			'match'               => array( '$a = match ( $x ) { 1 => "a", default => "b" };' ),
			'nullsafe'            => array( '$a = $x?->y;' ),
			'enum'                => array( 'enum Suit: string { case A = "a"; }' ),
			'readonly class'      => array( 'readonly class A { public function __construct( public int $a ) {} }' ),
			'union and dnf types' => array( 'function f( int|string|(A&B)|null $a ): int|false { return 1; } function g(): never { exit; } function h(): false {}' ),
			'mixed and static'    => array( 'class A { public function f( mixed $x ): static { return $this; } }' ),
			'named argument'      => array( 'foo( name: 1 ); foo( 1, flags: 2 );' ),
			'catch no var'        => array( 'try { a(); } catch ( \Exception ) {}' ),
			'throw expression'    => array( '$a = $x ?? throw new \Exception();' ),
			'first class'         => array( '$f = strlen( ... ); $o = $x::class;' ),
			'untyped constants'   => array( 'class A { public const X = 1, Y = 2; final public const Z = 3; } const TOP = 1; use const Foo\BAR;' ),
			'8.2 functions'       => array( '$a = fdiv( 1, 0 ) . get_debug_type( $x ) . ini_parse_quantity( "1M" ) . memory_reset_peak_usage();' ),
			'8.2 classes'         => array( 'class A implements \Stringable { #[\\AllowDynamicProperties] public function f() { throw new \ValueError(); } } $m = new \Random\Randomizer();' ),
			'arrow and typed props' => array( '$f = fn( int $x ): int => $x * 2; class B { private ?int $a = null; public static array $b = array(); }' ),
			'method named like new things' => array( '$o->match( 1 ); $a = array( "x" => 1 ); echo $o->readonly; $o::{"x"}();' ),
			'attribute'           => array( "#[\\Override]\nfunction f() {}" ),
			'guarded call marker' => array( "\$a = array_find( \$x, 'f' ); // php82-ok guarded by function_exists" ),
			'bitwise or and gt'   => array( '$a = 1 | 2; $b = $c > 1; $d = $e >= 1 || $f;' ),
		);
	}

	public function test_the_shipped_tree_has_no_finding() {
		$out = array();
		$rc  = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__, 3 ) . '/bin/check-php82.php' ) . ' 2>&1', $out, $rc );
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
		$this->assertStringContainsString( '0 finding(s)', (string) end( $out ) );
	}
}
