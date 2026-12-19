<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * The PHP 7.4 check (WP-21d, audit F-06): it flags every construct and API that is newer than 7.4, passes
 * valid 7.4 code, and finds nothing in the shipped tree.
 */
class Php74CheckTest extends TestCase {

	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once dirname( __DIR__, 3 ) . '/bin/lib/Php74Check.php';
	}

	private function rules( string $body ): array {
		return array_column( \Php74Check::check_source( "<?php\n" . $body ), 'rule' );
	}

	/**
	 * @dataProvider newer_than_74
	 */
	public function test_flags_code_newer_than_74( string $code, string $needle ) {
		$found = implode( '|', $this->rules( $code ) );
		$this->assertStringContainsString( $needle, $found, $code );
	}

	public static function newer_than_74() {
		return array(
			'match'            => array( '$a = match ( $x ) { 1 => "a", default => "b" };', 'match expression' ),
			'nullsafe'         => array( '$a = $x?->y;', 'nullsafe' ),
			'enum'             => array( 'enum Suit { case A; }', 'enum' ),
			'readonly'         => array( 'class A { public readonly int $x; }', 'readonly' ),
			'promotion'        => array( 'class A { public function __construct( private int $a ) {} }', 'promotion' ),
			'union param'      => array( 'function f( int|string $a ) {}', 'union type' ),
			'union return'     => array( 'function f(): int|false { return 1; }', 'union type' ),
			'union property'   => array( 'class A { private int|string $x; }', 'union type' ),
			'intersection'     => array( 'function f( A&B $x ) {}', 'intersection type' ),
			'mixed'            => array( 'function f( mixed $x ): mixed { return $x; }', 'mixed type' ),
			'never'            => array( 'function f(): never { exit; }', 'never type' ),
			'static return'    => array( 'class A { public function f(): static { return $this; } }', 'static return type' ),
			'standalone false' => array( 'function f(): false { return false; }', 'standalone' ),
			'named argument'   => array( 'foo( name: 1 );', 'named argument' ),
			'named after comma' => array( 'foo( 1, flags: 2 );', 'named argument' ),
			'catch no var'     => array( 'try { a(); } catch ( \Exception ) {}', 'catch without a variable' ),
			'throw expression' => array( '$a = $x ?? throw new \Exception();', 'throw as an expression' ),
			'throw in arrow'   => array( '$f = fn() => throw new \Exception();', 'throw as an expression' ),
			'object class'     => array( '$n = $obj::class;', '$object::class' ),
			'first class'      => array( '$f = strlen( ... );', 'first-class callable' ),
			'trailing comma'   => array( 'function f( $a, $b, ) {}', 'trailing comma' ),
			'closure use comma' => array( '$f = function () use ( $a, ) {};', 'trailing comma' ),
			'octal'            => array( '$a = 0o17;', 'octal' ),
			'final const'      => array( 'class A { final public const X = 1; }', '' ),
			'fdiv'             => array( '$a = fdiv( 1, 0 );', 'fdiv()' ),
			'get_debug_type'   => array( '$a = \get_debug_type( $x );', 'get_debug_type()' ),
			'array_find'       => array( '$a = array_find( $x, "f" );', 'array_find()' ),
			'Stringable'       => array( 'class A implements \Stringable {}', 'Stringable' ),
			'ValueError'       => array( 'throw new \ValueError( "x" );', 'ValueError' ),
			'WeakMap'          => array( '$m = new WeakMap();', 'WeakMap' ),
			'constant'         => array( '$a = FILTER_VALIDATE_BOOL;', 'FILTER_VALIDATE_BOOL' ),
		);
	}

	public function test_final_const_is_not_flagged_when_written_as_a_74_constant() {
		$this->assertSame( array(), $this->rules( 'class A { public const X = 1; }' ) );
		$this->assertSame( array( 'final class constant (PHP 8.1)' ), $this->rules( 'class A { final const X = 1; }' ) );
	}

	/**
	 * @dataProvider valid_74
	 */
	public function test_passes_valid_74_code( string $code ) {
		$this->assertSame( array(), $this->rules( $code ), $code );
	}

	public static function valid_74() {
		return array(
			'arrow function'      => array( '$f = fn( int $x ): int => $x * 2; $g = static fn() => 1;' ),
			'typed properties'    => array( 'class A { private ?int $a = null; public static array $b = array(); protected string $c = ""; }' ),
			'nullable types'      => array( 'function f( ?string $a, int ...$rest ): ?array { return null; }' ),
			'by reference'        => array( 'function f( array &$a, &$b, A &$c ) {} $g = function ( &$x ) use ( &$y ) {};' ),
			'ternary constants'   => array( '$a = $x ? FOO : BAR; $b = foo( $x ? A : B, C ); $c = ( $x ? D : E );' ),
			'switch and case'     => array( 'switch ( $x ) { case FOO: break; default: break; }' ),
			'static things'       => array( 'class A { public static function f() { return static::g() . self::H; } public static $s; }' ),
			'return types'        => array( 'function f(): void {} function g(): self {} function h(): iterable {} function i(): object {}' ),
			'match as a name'     => array( '$o->match( 1 ); Foo::match( 2 ); $a = array( "match" => 1 ); echo $o->readonly;' ),
			'attribute is a comment' => array( "#[\\ReturnTypeWillChange]\nfunction f() {}" ),
			'allowed polyfills'   => array( '$a = str_contains( "ab", "a" ) && str_starts_with( "ab", "a" ) && str_ends_with( "ab", "b" ) && array_is_list( array() );' ),
			'guarded call marker' => array( "\$a = fdiv( 1, 2 ); // php74-ok guarded by function_exists" ),
			'spread and variadic' => array( 'foo( ...$args ); function f( ...$a ) {}' ),
			'catch with variable' => array( 'try { a(); } catch ( \Exception | \Error $e ) {}' ),
			'trailing comma call' => array( 'foo( 1, 2, ); $a = array( 1, 2, );' ),
			'goto label and alt'  => array( 'if ( $a ) : echo 1; else : echo 2; endif;' ),
		);
	}

	public function test_the_shipped_tree_has_no_finding() {
		$out = array();
		$rc  = 0;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__, 3 ) . '/bin/check-php74.php' ) . ' 2>&1', $out, $rc );
		$this->assertSame( 0, $rc, implode( "\n", $out ) );
		$this->assertStringContainsString( '0 finding(s)', (string) end( $out ) );
	}
}
