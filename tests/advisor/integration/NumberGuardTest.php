<?php
namespace BuddyBot\Advisor\Tests\Integration;

use BuddyBot\Advisor\Pipeline\Number_Guard;

/**
 * Number and fact provenance in new text.
 *
 * @covers-req PIP-115
 * @covers-req PIP-217
 * @covers-req TST-174
 */
class NumberGuardTest extends \WP_UnitTestCase {

	private function texts( array $items ) {
		return array_column( $items, 'text' );
	}

	public function test_kinds_are_found_when_not_in_sources() {
		$u = Number_Guard::unknown( '<p>In 2019 about 37% of owners paid $49.99 for version 2.4.1 on March 3, 2021; 1,250 people said "this cloth changed everything for us".</p>', array( 'Widget care basics.' ) );
		$by = array();
		foreach ( $u as $row ) {
			$by[ $row['text'] ] = $row['kind'];
		}
		$this->assertSame( 'date', $by['2019'] );
		$this->assertSame( 'statistic', $by['37%'] );
		$this->assertSame( 'statistic', $by['$49.99'] );
		$this->assertSame( 'product_fact', $by['2.4.1'] );
		$this->assertSame( 'date', $by['March 3, 2021'] );
		$this->assertSame( 'statistic', $by['1,250'] );
		$this->assertSame( 'quote', $by['"this cloth changed everything for us"'] );
	}

	public function test_items_present_in_sources_pass_and_small_numbers_are_allowed() {
		$src = array( 'Impressions rose to 2,000 in the last 90 days (37% of the site).', 'Version 2.4.1 notes', 1250.0 );
		$u   = Number_Guard::unknown( '<p>Check 3 parts. 2000 impressions in 90 days, 37% share, 1,250 readers, version 2.4.1.</p>', $src );
		$this->assertSame( array(), $u );
	}

	public function test_placeholders_and_ids_are_ignored() {
		$this->assertSame( array(), Number_Guard::unknown( '<p>[[INPUT:i1]] and <a data-link="L12">the care guide</a> [E3]</p>', array() ) );
	}

	public function test_more_than_five_unknown_numbers_is_the_repair_signal() {
		$u = Number_Guard::unknown( 'Prices 120, 240, 360, 480, 600 and 720 apply.', array() );
		$this->assertGreaterThan( Number_Guard::REPAIR_ABOVE, count( $u ) );
	}

	public function test_proper_nouns_english_only() {
		$u = Number_Guard::unknown( 'Widgets are tested by the Acme Testing Lab every spring.', array( 'Widget care.' ), 'en' );
		$this->assertSame( array( 'Acme Testing Lab' ), $this->texts( $u ) );
		$this->assertSame( array(), Number_Guard::unknown( 'Widgets are tested by the Acme Testing Lab every spring.', array(), 'de' ) );
		$this->assertSame( array(), Number_Guard::unknown( 'Widget Care is simple. Our guide explains it.', array( 'widget care' ), 'en' ) );
	}

	public function test_locale_separators() {
		global $wp_locale;
		$old                       = $wp_locale->number_format;
		$wp_locale->number_format = array(
			'thousands_sep' => '.',
			'decimal_point' => ',',
		);
		$u = Number_Guard::unknown( 'Es waren 1.250 Leser.', array( 1250.0 ), 'de' );
		$wp_locale->number_format = $old;
		$this->assertSame( array(), $u );
	}
}
