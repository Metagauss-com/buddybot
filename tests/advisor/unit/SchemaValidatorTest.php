<?php
namespace BuddyBot\Advisor\Tests\Unit;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use BuddyBot\Advisor\Pipeline\Schema_Validator;
use BuddyBot\Advisor\Pipeline\Stage_Registry;
use BuddyBot\Advisor\Providers\Schema_Compiler;

/**
 * Own subset validator: every rule, description limits of both schemas, enum normalisation.
 *
 * @covers-req PIP-020
 * @covers-req PIP-042
 * @covers-req PIP-054
 * @covers-req TST-113
 */
class SchemaValidatorTest extends TestCase {

	public static function digest() {
		return array(
			'topic'                 => 'Widget care',
			'primary_keyword'       => 'widget care',
			'secondary_keywords'    => array( 'clean widget' ),
			'search_intent'         => 'informational',
			'content_type'          => 'how_to',
			'summary'               => 'How to keep a widget clean.',
			'entities'              => array(),
			'time_sensitive_claims' => array(),
			'tone_notes'            => 'Plain.',
			'quality_flags'         => array( 'none' ),
			'sensitive_topic'       => 'none',
			'language'              => 'en',
			'injection_suspected'   => false,
		);
	}

	public function test_schemas_are_in_the_compiler_subset() {
		foreach ( array( 'digest', 'profile' ) as $stage ) {
			$s = Stage_Registry::schema( $stage );
			$this->assertNotEmpty( $s, $stage );
			$this->assertSame( array(), Schema_Compiler::check_subset( $s ), $stage );
		}
	}

	public function test_description_limits_of_every_field() {
		$expect = array(
			'digest'  => array(
				'topic'                 => array( null, 120, null ),
				'primary_keyword'       => array( null, 80, null ),
				'secondary_keywords'    => array( 0, 8, 60 ),
				'summary'               => array( null, 700, null ),
				'entities'              => array( null, 10, null ),
				'time_sensitive_claims' => array( null, 5, 140 ),
				'tone_notes'            => array( null, 200, null ),
				'quality_flags'         => array( null, 4, null ),
				'sensitive_topic'       => array( null, null, null ),
				'language'              => array( null, null, null ),
			),
			'profile' => array(
				'summary'          => array( null, 500, null ),
				'audience'         => array( null, 200, null ),
				'do_rules'         => array( 3, 8, 160 ),
				'dont_rules'       => array( 3, 8, 160 ),
				'preferred_terms'  => array( null, 10, null ),
				'avoid_phrases'    => array( null, 12, null ),
				'structure_habits' => array( null, 6, null ),
				'opening_style'    => array( null, 200, null ),
				'closing_style'    => array( null, 200, null ),
			),
		);
		foreach ( $expect as $stage => $fields ) {
			$props = Stage_Registry::schema( $stage )['properties'];
			foreach ( $fields as $f => $lim ) {
				$this->assertSame( array( 'min' => $lim[0], 'max' => $lim[1], 'item_max' => $lim[2] ), Schema_Validator::limits( $props[ $f ] ), $stage . '.' . $f );
			}
		}
		$this->assertSame( array( 'min' => 2, 'max' => 5, 'item_max' => null ), Schema_Validator::limits( array( 'x-min' => 2, 'x-max' => 5 ) ) );
	}

	public function test_valid_passes_and_enum_case_is_normalised() {
		$d                  = self::digest();
		$d['search_intent'] = 'Informational';
		$d['quality_flags'] = array( 'THIN' );
		$v                  = Schema_Validator::validate( Stage_Registry::schema( 'digest' ), $d );
		$this->assertTrue( $v['ok'], wp_json_encode( $v['errors'] ) );
		$this->assertSame( 'informational', $v['data']['search_intent'] );
		$this->assertSame( array( 'thin' ), $v['data']['quality_flags'] );
	}

	public function test_each_rule_reports_its_error() {
		$s                      = Stage_Registry::schema( 'digest' );
		$d                      = self::digest();
		$d['extra']             = 1;
		$d['summary']           = str_repeat( 'é', 701 );
		$d['search_intent']     = 'buy';
		$d['injection_suspected'] = 'no';
		$d['secondary_keywords']  = array_fill( 0, 9, 'k' );
		$d['entities']            = array( str_repeat( 'x', 61 ) );
		unset( $d['topic'] );
		$v     = Schema_Validator::validate( $s, $d );
		$rules = array();
		foreach ( $v['errors'] as $e ) {
			$rules[ $e['path'] ] = $e['rule'];
			$this->assertLessThanOrEqual( 80, mb_strlen( $e['value'] ) );
		}
		$this->assertFalse( $v['ok'] );
		$this->assertSame( 'required', $rules['$.topic'] );
		$this->assertSame( 'additional', $rules['$.extra'] );
		$this->assertSame( 'x-max', $rules['$.summary'] );
		$this->assertSame( 'enum', $rules['$.search_intent'] );
		$this->assertSame( 'type', $rules['$.injection_suspected'] );
		$this->assertSame( 'x-max', $rules['$.secondary_keywords'] );
		$this->assertArrayNotHasKey( '$.entities[0]', $rules, 'entities have no per-item limit' );
		$ok            = self::digest();
		$ok['summary'] = str_repeat( 'é', 700 );
		$this->assertTrue( Schema_Validator::validate( $s, $ok )['ok'], 'mb_strlen counts characters' );
	}

	public function test_voice_min_items_and_nested_objects() {
		$s = Stage_Registry::schema( 'profile' );
		$v = array(
			'summary'             => 'Short sentences.',
			'person'              => 'second',
			'formality'           => 'Conversational',
			'humour'              => 'none',
			'audience'            => 'Owners.',
			'do_rules'            => array( 'a', 'b' ),
			'dont_rules'          => array( 'a', 'b', 'c' ),
			'preferred_terms'     => array( array( 'term' => 'widget', 'note' => 'x', 'z' => 1 ) ),
			'avoid_phrases'       => array(),
			'structure_habits'    => array(),
			'opening_style'       => '',
			'closing_style'       => '',
			'injection_suspected' => false,
		);
		$r = Schema_Validator::validate( $s, $v );
		$p = array_column( $r['errors'], 'rule', 'path' );
		$this->assertSame( 'x-min', $p['$.do_rules'] );
		$this->assertSame( 'additional', $p['$.preferred_terms[0].z'] );
		$this->assertSame( 'conversational', $r['data']['formality'] );
	}
}
