<?php
/**
 * BM25 related-post finder (SRS 06 PIP-063, PIP-064; TST-018).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Pipeline;

use BuddyBot\Advisor\Storage\Repository\DigestRepository;
use BuddyBot\Advisor\Support\Tokenizer;

if (! defined('ABSPATH') ) {
    exit;
}

/**
 * Weighted-field BM25 over digests of eligible published posts of one language.
 * Field term frequency is presence-based (Support\Tokenizer returns unique tokens) times the field weight.
 */
final class Related_Finder
{

    public const FIELD_WEIGHTS = array(
    'title'    => 3.0,
    'keywords' => 2.0,
    'headings' => 1.5,
    'summary'  => 1.0,
    'entities' => 1.0,
    );
    public const PARAMS        = array(
    'k1' => 1.2,
    'b'  => 0.75,
    'k'  => 8,
    );
    public const PREFILTER_ABOVE = 2000;
    public const PREFILTER_TOP   = 500;

    /**
     * Digests.
     *
     * @var DigestRepository|null
     */
    private ?DigestRepository $digests;

    /**
     * Eligibility callable (post id => bool).
     *
     * @var callable|null
     */
    private $eligible;

    /**
     * Docs: post_id => {tf, len, kw, meta}.
     *
     * @var array
     */
    private array $docs = array();

    /**
     * Document frequency per term.
     *
     * @var array
     */
    private array $df = array();

    /**
     * Average weighted length.
     *
     * @var float
     */
    private float $avgdl = 0.0;

    /**
     * Corpus language.
     *
     * @var string
     */
    private string $lang = 'en';

    /**
     * Constructor.
     *
     * @param DigestRepository|null $digests  Repository.
     * @param callable|null         $eligible Post id => bool.
     */
    public function __construct( ?DigestRepository $digests = null, ?callable $eligible = null )
    {
        $this->digests  = $digests;
        $this->eligible = $eligible;
    }

    /**
     * Loads corpus stats once per run (memory only).
     *
     * @param  string $lang     Language.
     * @param  int[]  $post_ids Eligible published posts of that language.
     * @return void
     */
    public function prepare( string $lang, array $post_ids ): void
    {
        $docs = array();
        if (null !== $this->digests ) {
            foreach ( array_chunk(array_values(array_map('intval', $post_ids)), 200) as $chunk ) {
                foreach ( $this->digests->corpus_rows($chunk) as $row ) {
                    $docs[] = self::doc_from_row($row);
                }
            }
        }
        $this->set_docs($lang, $docs);
    }

    /**
     * Document from a digest row (digest_json.llm + facts).
     *
     * @param  array $row Row with post_id, post_title, digest_json.
     * @return array
     */
    public static function doc_from_row( array $row ): array
    {
        $j   = is_array($row['digest_json'] ?? null) ? $row['digest_json'] : array();
        $llm = is_array($j['llm'] ?? null) ? $j['llm'] : array();
        $f   = is_array($j['facts'] ?? null) ? $j['facts'] : array();
        return array(
        'post_id'       => (int) $row['post_id'],
        'title'         => (string) ( $row['post_title'] ?? '' ),
        'keywords'      => trim((string) ( $llm['primary_keyword'] ?? '' ) . ' ' . implode(' ', array_map('strval', (array) ( $llm['secondary_keywords'] ?? array() )))),
        'headings'      => implode(' ', array_map('strval', (array) ( $f['heading_list'] ?? array() ))),
        'summary'       => (string) ( $llm['summary'] ?? '' ),
        'entities'      => implode(' ', array_map('strval', (array) ( $llm['entities'] ?? array() ))),
        'search_intent' => (string) ( $llm['search_intent'] ?? '' ),
        'inbound_links' => (int) ( $row['inbound_links'] ?? 0 ),
        'clicks_w0'     => (int) ( $row['clicks_w0'] ?? 0 ),
        );
    }

    /**
     * Sets the corpus directly (tests, builder).
     *
     * @param  string $lang Language.
     * @param  array  $docs Documents (doc_from_row shape).
     * @return void
     */
    public function set_docs( string $lang, array $docs ): void
    {
        $this->lang = '' === $lang || 'default' === $lang ? 'en' : $lang;
        $this->docs = array();
        $this->df   = array();
        $weights    = self::weights();
        $total      = 0.0;
        foreach ( $docs as $d ) {
            $id = (int) $d['post_id'];
            if (null !== $this->eligible && ! call_user_func($this->eligible, $id) ) {
                continue;
            }
            $tf = array();
            foreach ( $weights as $field => $w ) {
                foreach ( Tokenizer::tokens((string) ( $d[ $field ] ?? '' ), $this->lang) as $t ) {
                    $tf[ $t ] = ( $tf[ $t ] ?? 0.0 ) + $w;
                }
            }
            foreach ( array_keys($tf) as $t ) {
                $this->df[ $t ] = ( $this->df[ $t ] ?? 0 ) + 1;
            }
            $len               = array_sum($tf);
            $total            += $len;
            $this->docs[ $id ] = array(
            'tf'   => $tf,
            'len'  => $len,
            'kw'   => Tokenizer::tokens((string) ( $d['keywords'] ?? '' ), $this->lang),
            'meta' => array(
            'search_intent' => (string) ( $d['search_intent'] ?? '' ),
            'inbound_links' => (int) ( $d['inbound_links'] ?? 0 ),
            'clicks_w0'     => (int) ( $d['clicks_w0'] ?? 0 ),
            ),
            );
        }
        ksort($this->docs);
        $this->avgdl = count($this->docs) > 0 ? $total / count($this->docs) : 0.0;
    }

    /**
     * Number of documents.
     *
     * @return int
     */
    public function size(): int
    {
        return count($this->docs);
    }

    /**
     * Search intent of a corpus document.
     *
     * @param  int $post_id Post.
     * @return string
     */
    public function intent_of( int $post_id ): string
    {
        return (string) ( $this->docs[ $post_id ]['meta']['search_intent'] ?? '' );
    }

    /**
     * Top neighbours of a candidate.
     *
     * @param  Candidate $c Candidate.
     * @param  int       $k Max results.
     * @return array[] {post_id, bm25, bm25_normalised, shared_terms, search_intent, inbound_links, clicks_w0}
     */
    public function top( Candidate $c, int $k = 8 ): array
    {
        $own   = $c->post_id();
        $query = Tokenizer::tokens(implode(' ', $c->queries()), $this->lang);
        if ($own > 0 && isset($this->docs[ $own ]) ) {
            $query = array_values(array_unique(array_merge($query, $this->docs[ $own ]['kw'])));
        }
        return $this->search($query, array_merge(array( $own ), $c->involved()), $k);
    }

    /**
     * BM25 search over tokens.
     *
     * @param  string[] $query   Query tokens.
     * @param  int[]    $exclude Post ids to skip.
     * @param  int      $k       Max results.
     * @return array[]
     */
    public function search( array $query, array $exclude = array(), int $k = 8 ): array
    {
        $p   = self::params();
        $k   = max(1, min(50, $k));
        $n   = count($this->docs);
        $ids = array_keys($this->docs);
        if (array() === $query || 0 === $n ) {
            return array();
        }
        if ($n > self::PREFILTER_ABOVE ) {
            $ids = $this->prefilter($query);
        }
        $max = 0.0;
        $idf = array();
        foreach ( $query as $t ) {
            $df        = (int) ( $this->df[ $t ] ?? 0 );
            $idf[ $t ] = log(( $n - $df + 0.5 ) / ( $df + 0.5 ) + 1);
            $max      += $idf[ $t ] * ( $p['k1'] + 1 );
        }
        $out = array();
        foreach ( $ids as $id ) {
            if (in_array($id, $exclude, true) ) {
                continue;
            }
            $d      = $this->docs[ $id ];
            $score  = 0.0;
            $shared = array();
            foreach ( $query as $t ) {
                $tf = (float) ( $d['tf'][ $t ] ?? 0 );
                if ($tf <= 0 ) {
                    continue;
                }
                $shared[] = $t;
                $norm     = $this->avgdl > 0 ? $d['len'] / $this->avgdl : 1.0;
                $score   += $idf[ $t ] * ( $tf * ( $p['k1'] + 1 ) ) / ( $tf + $p['k1'] * ( 1 - $p['b'] + $p['b'] * $norm ) );
            }
            if ($score <= 0 ) {
                continue;
            }
            $out[] = array(
            'post_id'         => $id,
            'bm25'            => round($score, 6),
            'bm25_normalised' => self::normalise($score, $max),
            'shared_terms'    => $shared,
            ) + $d['meta'];
        }
        usort(
            $out,
            static function ( $a, $b ) {
                $c = $b['bm25'] <=> $a['bm25'];
                return 0 !== $c ? $c : $a['post_id'] <=> $b['post_id'];
            }
        );
        return array_slice($out, 0, $k);
    }

    /**
     * Score / ideal score (sum of idf * (k1 + 1) over the query terms), clamped 0..1.
     *
     * @param  float $bm25 Score.
     * @param  float $max  Ideal score.
     * @return float
     */
    public static function normalise( float $bm25, float $max ): float
    {
        return $max <= 0 ? 0.0 : round(max(0.0, min(1.0, $bm25 / $max)), 6);
    }

    /**
     * Top 500 docs by keyword-token overlap (large sites, PIP-064).
     *
     * @param  string[] $query Tokens.
     * @return int[]
     */
    private function prefilter( array $query ): array
    {
        $scored = array();
        foreach ( $this->docs as $id => $d ) {
            $o = count(array_intersect($query, $d['kw']));
            if ($o > 0 ) {
                $scored[ $id ] = $o;
            }
        }
        uksort(
            $scored,
            static function ( $a, $b ) use ( $scored ) {
                $c = $scored[ $b ] <=> $scored[ $a ];
                return 0 !== $c ? $c : $a <=> $b;
            }
        );
        return array_slice(array_keys($scored), 0, self::PREFILTER_TOP);
    }

    /**
     * Field weights (filter `bbai_related_field_weights`).
     *
     * @return array
     */
    public static function weights(): array
    {
        $f   = apply_filters('bbai_related_field_weights', self::FIELD_WEIGHTS);
        $out = self::FIELD_WEIGHTS;
        foreach ( $out as $k => $v ) {
            if (is_array($f) && isset($f[ $k ]) && is_numeric($f[ $k ]) && (float) $f[ $k ] >= 0 ) {
                $out[ $k ] = (float) $f[ $k ];
            }
        }
        return $out;
    }

    /**
     * BM25 params (filter `bbai_bm25_params`).
     *
     * @return array{k1: float, b: float, k: int}
     */
    public static function params(): array
    {
        $f = apply_filters('bbai_bm25_params', self::PARAMS);
        $f = is_array($f) ? $f : array();
        return array(
        'k1' => isset($f['k1']) && is_numeric($f['k1']) ? max(0.0, min(3.0, (float) $f['k1'])) : self::PARAMS['k1'],
        'b'  => isset($f['b']) && is_numeric($f['b']) ? max(0.0, min(1.0, (float) $f['b'])) : self::PARAMS['b'],
        'k'  => isset($f['k']) && is_numeric($f['k']) ? max(1, min(20, (int) $f['k'])) : self::PARAMS['k'],
        );
    }
}
