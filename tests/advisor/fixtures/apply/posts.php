<?php
/**
 * Apply fixtures (WP-15a, reused by 15b): post bodies. Synthetic text, https://example.test/ only.
 *
 * Keys: block (paragraphs, headings, list, a KEEP html leaf), nested (core/group > core/columns),
 * duplicate (two identical paragraphs: relocation conflict), classic (pseudo-paragraphs, more tag,
 * a shortcode KEEP chunk), builder (block body; the test sets the builder marker meta).
 *
 * @package BuddyBot\Advisor
 */

$p = static function ( $text ) {
	return "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->";
};

return array(
	'block'     => implode(
		"\n\n",
		array(
			"<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Why widget care matters</h2>\n<!-- /wp:heading -->",
			$p( 'Widgets last longer when you clean them every week with a soft cloth.' ),
			$p( 'Check the seals for small cracks before you put the parts back together.' ),
			"<!-- wp:html -->\n<div class=\"keep-me\">Raw html that must stay byte-identical.</div>\n<!-- /wp:html -->",
			"<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Dry every part</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->",
			$p( 'Read more on <a href="https://example.test/widget-tips/">widget tips</a> for daily use.' ),
		)
	),
	'nested'    => "<!-- wp:group -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Inside the group there is a short intro.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Column heading</h3>\n<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Column paragraph about widget seals.</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns --></div>\n<!-- /wp:group -->\n\n" . $p( 'Closing paragraph outside the group.' ),
	'duplicate' => implode( "\n\n", array( $p( 'Same text twice.' ), $p( 'Unique middle paragraph.' ), $p( 'Same text twice.' ) ) ),
	'classic'   => "First classic paragraph with <a href=\"https://example.test/a/\">a link</a>.\n\n<h2>Classic heading</h2>\n\nSecond classic paragraph.<!--more-->\n\nThird paragraph [caption]x[/caption] here.\n\nLast classic paragraph.",
	'builder'   => $p( 'Builder managed paragraph.' ),
);
