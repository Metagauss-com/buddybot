<?php
/**
 * Search Console export import (SRS 04 GOO-070..075; A-09-7, A-09-8).
 *
 * @package BuddyBot\Advisor
 */

namespace BuddyBot\Advisor\Google;

use BuddyBot\Advisor\Storage\Options;
use BuddyBot\Advisor\Storage\Repository\SnapshotRepository;
use BuddyBot\Advisor\Support\Clock;
use BuddyBot\Advisor\Support\Hasher;
use BuddyBot\Advisor\Support\PiiFilter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parses a GSC export ZIP or a single CSV into normalised rows. ZIP entries are read into memory streams
 * (php://temp), never extracted to disk; nothing is evaluated (formula-looking cells stay text).
 */
final class Csv_Importer {

	public const MAX_BYTES       = 10485760;
	public const MAX_ENTRIES     = 20;
	public const MAX_TOTAL_BYTES = 52428800;
	public const PREVIEW_ROWS    = 10;
	public const PREVIEW_TTL     = 900;
	public const KINDS           = array( 'query', 'page', 'date', 'filter' );

	/**
	 * Header translations (normalised lowercase). VERIFY: only the English names are documented (SRS 04 7.1);
	 * fr, de, es, it, pt, nl, ja are best-effort until a real export in each language is checked (owner item).
	 */
	public const HEADERS = array(
		'query'       => array( 'top queries', 'query', 'queries', 'häufigste suchanfragen', 'suchanfrage', 'suchanfragen', 'requêtes les plus fréquentes', 'requête', 'requêtes', 'consultas principales', 'consulta', 'consultas', 'query principali', 'principais consultas', 'populairste zoekopdrachten', 'zoekopdracht', 'zoekopdrachten', '上位のクエリ', 'クエリ' ),
		'page'        => array( 'top pages', 'page', 'pages', 'häufigste seiten', 'seite', 'seiten', 'pages les plus populaires', 'páginas principales', 'página', 'páginas', 'pagine principali', 'pagina', 'pagine', 'principais páginas', "populairste pagina's", '上位のページ', 'ページ' ),
		'date'        => array( 'date', 'datum', 'fecha', 'data', '日付' ),
		'filter'      => array( 'filter', 'filtre', 'filtro', 'フィルタ', 'フィルター' ),
		'clicks'      => array( 'clicks', 'klicks', 'clics', 'clic', 'cliques', 'klikken', 'クリック数' ),
		'impressions' => array( 'impressions', 'impressionen', 'impresiones', 'impressioni', 'impressões', 'vertoningen', '表示回数' ),
		'ctr'         => array( 'ctr', 'durchschnittliche ctr', 'ctr media', 'ctr médio' ),
		'position'    => array( 'position', 'posición', 'posizione', 'posição', 'positie', '掲載順位', 'average position', 'durchschnittliche position', 'position moyenne' ),
	);

	public const METRICS = array( 'clicks', 'impressions', 'ctr', 'position' );

	/**
	 * Upload check (default is_uploaded_file).
	 *
	 * @var callable
	 */
	private $uploaded;

	/**
	 * Constructor.
	 *
	 * @param callable|null $uploaded_check Test seam: replaces is_uploaded_file().
	 */
	public function __construct( ?callable $uploaded_check = null ) {
		$this->uploaded = null === $uploaded_check ? 'is_uploaded_file' : $uploaded_check;
	}

	/**
	 * Parses an upload.
	 *
	 * @param array       $file  $_FILES entry: name, tmp_name, size, error.
	 * @param Window|null $range Required when the export has no Filters.csv range.
	 * @return array|\WP_Error {rows, counts, period, files_read, preview, mapped, unmapped}
	 */
	public function parse_upload( array $file, ?Window $range ) {
		try {
			return $this->parse( $file, $range );
		} catch ( \Throwable $e ) {
			return Errors::make( 'csv_invalid', 'csv', 400, 0, 'exception' );
		}
	}

	/**
	 * Stores a preview for the user (normalised rows only; A-09-8).
	 *
	 * @param int   $user_id User.
	 * @param array $parsed  parse_upload() result.
	 * @return void
	 */
	public static function store_preview( int $user_id, array $parsed ): void {
		set_transient(
			Options::TRANSIENT_CSV_PREVIEW_PREFIX . $user_id,
			array(
				'rows'   => $parsed['rows'],
				'period' => $parsed['period'],
				'counts' => $parsed['counts'],
			),
			self::PREVIEW_TTL
		);
	}

	/**
	 * Commits the user's preview into snapshots and deletes it.
	 *
	 * @param int                     $user_id User.
	 * @param SnapshotRepository|null $repo    Repository.
	 * @return array|\WP_Error {rows, period}
	 */
	public static function commit_preview( int $user_id, ?SnapshotRepository $repo = null ) {
		$key  = Options::TRANSIENT_CSV_PREVIEW_PREFIX . $user_id;
		$prev = get_transient( $key );
		if ( ! is_array( $prev ) || ! isset( $prev['rows'], $prev['period'] ) ) {
			return new \WP_Error( 'dpwap_ai_not_found', __( 'The preview has expired. Upload the file again.', 'buddybot-ai-custom-ai-assistant-and-chat-agent' ), array( 'status' => 404 ) );
		}
		$n = self::commit( (array) $prev['rows'], (array) $prev['period'], $repo );
		delete_transient( $key );
		return array(
			'rows'   => $n,
			'period' => $prev['period'],
		);
	}

	/**
	 * Writes normalised rows as `csv` snapshots (A-09-7). Idempotent through the natural key.
	 *
	 * @param array                   $rows   Normalised rows.
	 * @param array                   $period {start, end}.
	 * @param SnapshotRepository|null $repo   Repository.
	 * @return int Rows written.
	 */
	public static function commit( array $rows, array $period, ?SnapshotRepository $repo = null ) {
		$repo  = null === $repo ? new SnapshotRepository() : $repo;
		$w     = new Window( (string) $period['start'], (string) $period['end'] );
		$ptype = $w->days() >= 28 ? 'month' : 'week';
		$now   = Clock::now_gmt();
		$out   = array();
		foreach ( $rows as $r ) {
			$kind  = (string) $r['kind'];
			$extra = array(
				'origin' => (string) ( $r['origin'] ?? 'gsc' ),
				'range'  => array(
					'start' => $w->start,
					'end'   => $w->end,
				),
			);
			$query = '';
			if ( 'query' === $kind ) {
				$query = (string) $r['key'];
				$hash  = Hasher::sha1( $query );
				$rk    = 'query';
			} elseif ( 'page' === $kind ) {
				$extra['page_url'] = (string) $r['key'];
				$hash              = Hasher::sha1( 'page:' . $r['key'] );
				$rk                = 'page';
			} else {
				$extra['date'] = (string) $r['key'];
				$hash          = Hasher::sha1( 'date:' . $r['key'] );
				$rk            = 'other';
			}
			$out[] = array(
				'source'       => 'csv',
				'period_type'  => $ptype,
				'period_start' => $w->start,
				'period_end'   => $w->end,
				'page_id'      => 0,
				'post_id'      => (int) ( $r['post_id'] ?? 0 ),
				'query_hash'   => $hash,
				'query'        => function_exists( 'mb_substr' ) ? mb_substr( $query, 0, 255, 'UTF-8' ) : substr( $query, 0, 255 ),
				'row_kind'     => $rk,
				'clicks'       => (int) $r['clicks'],
				'impressions'  => (int) $r['impressions'],
				'ctr'          => (float) $r['ctr'],
				'position'     => (float) $r['position'],
				'extra'        => $extra,
				'fetched_gmt'  => $now,
			);
		}
		return array() === $out ? 0 : $repo->upsert_many( $out );
	}

	/**
	 * Parse body.
	 *
	 * @param array       $file  File.
	 * @param Window|null $range Range.
	 * @return array|\WP_Error
	 */
	private function parse( array $file, ?Window $range ) {
		$path = (string) ( $file['tmp_name'] ?? '' );
		$name = strtolower( (string) ( $file['name'] ?? '' ) );
		if ( '' === $path || ! empty( $file['error'] ) || ! call_user_func( $this->uploaded, $path ) || ! is_readable( $path ) ) {
			return Errors::make( 'csv_invalid', 'csv', 400, 0, 'no_upload' );
		}
		$size = (int) filesize( $path );
		if ( $size > self::MAX_BYTES || (int) ( $file['size'] ?? 0 ) > self::MAX_BYTES ) {
			return Errors::make( 'file_too_large', 'csv', 413, 0, 'upload' );
		}
		$ext  = (string) pathinfo( $name, PATHINFO_EXTENSION );
		$head = (string) file_get_contents( $path, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local uploaded file, first 4 KB sniff
		$zip  = 0 === strpos( $head, "PK\x03\x04" );
		if ( 'zip' === $ext && $zip ) {
			$files = $this->zip_entries( $path );
		} elseif ( 'csv' === $ext && ! $zip && false === strpos( $head, "\0" ) ) {
			$files = array( basename( $name ) => $this->open_file( $path ) );
		} else {
			return Errors::make( 'csv_invalid', 'csv', 400, 0, 'type' );
		}
		if ( $files instanceof \WP_Error ) {
			return $files;
		}
		$rows   = array();
		$counts = array(
			'accepted'    => 0,
			'skipped'     => 0,
			'pii_dropped' => 0,
		);
		$period = null;
		$read   = array();
		$known  = false;
		foreach ( $files as $fname => $fh ) {
			try {
				$res = $this->read_csv( $fh, (string) $fname );
			} finally {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- memory/upload stream
			}
			if ( null === $res ) {
				continue;
			}
			$read[] = (string) $fname;
			$known  = true;
			if ( 'filter' === $res['kind'] ) {
				$period = $period ?? $res['period'];
				continue;
			}
			foreach ( array( 'accepted', 'skipped', 'pii_dropped' ) as $k ) {
				$counts[ $k ] += $res['counts'][ $k ];
			}
			$rows = array_merge( $rows, $res['rows'] );
		}
		if ( ! $known ) {
			return Errors::make( 'csv_invalid', 'csv', 400, 0, 'header' );
		}
		if ( null === $period ) {
			if ( null === $range ) {
				return Errors::make( 'csv_invalid', 'csv', 400, 0, 'missing_range' );
			}
			$period = array(
				'start' => $range->start,
				'end'   => $range->end,
			);
		}
		$mapped = 0;
		foreach ( $rows as $i => $r ) {
			if ( 'page' === $r['kind'] ) {
				$pid                   = function_exists( 'url_to_postid' ) ? (int) url_to_postid( $r['key'] ) : 0;
				$rows[ $i ]['post_id'] = $pid;
				if ( $pid > 0 ) {
					++$mapped;
				}
			}
		}
		$pages = count(
			array_filter(
				$rows,
				static function ( $r ) {
					return 'page' === $r['kind'];
				}
			)
		);
		return array(
			'rows'       => $rows,
			'counts'     => $counts,
			'period'     => $period,
			'files_read' => $read,
			'preview'    => array_slice( $rows, 0, self::PREVIEW_ROWS ),
			'mapped'     => $mapped,
			'unmapped'   => $pages - $mapped,
		);
	}

	/**
	 * Opens a local file read-only.
	 *
	 * @param string $path Path.
	 * @return resource
	 * @throws \RuntimeException When it cannot be opened.
	 */
	private function open_file( string $path ) {
		$fh = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streamed CSV read (fgetcsv), WP_Filesystem has no stream API
		if ( false === $fh ) {
			throw new \RuntimeException( 'open' );
		}
		return $fh;
	}

	/**
	 * ZIP CSV entries as memory streams (GOO-074). Refuses traversal, absolute names, too many or too large entries.
	 *
	 * @param string $path ZIP path.
	 * @return array|\WP_Error name => resource
	 * @throws \Throwable Rethrown after closing the opened streams.
	 */
	private function zip_entries( string $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return Errors::make( 'csv_invalid', 'csv', 400, 0, 'zip_unsupported' );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::RDONLY ) ) {
			return Errors::make( 'csv_invalid', 'csv', 400, 0, 'zip_open' );
		}
		$out = array();
		try {
			if ( $zip->numFiles > self::MAX_ENTRIES ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property
				return Errors::make( 'csv_invalid', 'csv', 400, 0, 'too_many_entries' );
			}
			$total = 0;
			$stats = array();
			for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property
				$st = $zip->statIndex( $i );
				if ( ! is_array( $st ) ) {
					return Errors::make( 'csv_invalid', 'csv', 400, 0, 'zip_stat' );
				}
				$n = (string) $st['name'];
				if ( false !== strpos( $n, '..' ) || '' === $n || '/' === $n[0] || '\\' === $n[0] || 1 === preg_match( '/^[A-Za-z]:/', $n ) || false !== strpos( $n, "\0" ) ) {
					return Errors::make( 'csv_invalid', 'csv', 400, 0, 'traversal' );
				}
				if ( (int) $st['size'] > self::MAX_BYTES ) {
					return Errors::make( 'file_too_large', 'csv', 413, 0, 'entry' );
				}
				$total += (int) $st['size'];
				if ( $total > self::MAX_TOTAL_BYTES ) {
					return Errors::make( 'file_too_large', 'csv', 413, 0, 'total' );
				}
				$stats[ $i ] = $n;
			}
			foreach ( $stats as $i => $n ) {
				if ( 'csv' !== strtolower( (string) pathinfo( $n, PATHINFO_EXTENSION ) ) ) {
					continue;
				}
				$data = $zip->getFromIndex( $i, self::MAX_BYTES + 1 );
				if ( ! is_string( $data ) || strlen( $data ) > self::MAX_BYTES ) {
					return Errors::make( 'file_too_large', 'csv', 413, 0, 'entry' );
				}
				$fh = fopen( 'php://temp', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream, nothing written to disk
				fwrite( $fh, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- in-memory stream
				rewind( $fh );
				unset( $data );
				$out[ basename( $n ) ] = $fh;
			}
		} catch ( \Throwable $e ) {
			foreach ( $out as $fh ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- memory stream
			}
			throw $e;
		} finally {
			$zip->close();
		}
		if ( array() === $out ) {
			return Errors::make( 'csv_invalid', 'csv', 400, 0, 'no_csv' );
		}
		return $out;
	}

	/**
	 * Reads one CSV stream. Null when the header is not recognised.
	 *
	 * @param resource $fh    Stream.
	 * @param string   $fname File name (fallback kind).
	 * @return array|null {kind, rows, counts, period}
	 */
	private function read_csv( $fh, string $fname ): ?array {
		$first = fgets( $fh );
		if ( false === $first ) {
			return null;
		}
		$first = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $first );
		$delim = self::delimiter( $first );
		$head  = str_getcsv( rtrim( $first, "\r\n" ), $delim, '"', '\\' );
		$cols  = array_map( array( self::class, 'norm' ), $head );
		$kind  = self::kind_of( (string) ( $cols[0] ?? '' ) );
		if ( null === $kind ) {
			$base = strtolower( (string) pathinfo( $fname, PATHINFO_FILENAME ) );
			$kind = array(
				'queries' => 'query',
				'pages'   => 'page',
				'dates'   => 'date',
				'filters' => 'filter',
			)[ $base ] ?? null;
		}
		if ( null === $kind ) {
			return null;
		}
		$map = array();
		foreach ( self::METRICS as $m ) {
			$idx = false;
			foreach ( $cols as $i => $c ) {
				if ( $i > 0 && in_array( $c, self::HEADERS[ $m ], true ) ) {
					$idx = $i;
					break;
				}
			}
			$map[ $m ] = $idx;
		}
		if ( 'filter' !== $kind && in_array( false, $map, true ) ) {
			if ( count( $cols ) < 5 ) {
				return null;
			}
			// Column-order fallback: key, clicks, impressions, ctr, position.
			$map = array(
				'clicks'      => 1,
				'impressions' => 2,
				'ctr'         => 3,
				'position'    => 4,
			);
		}
		$decimal_comma = ';' === $delim || "\t" === $delim;
		$rows          = array();
		$counts        = array(
			'accepted'    => 0,
			'skipped'     => 0,
			'pii_dropped' => 0,
		);
		$period        = null;
		while ( false !== ( $cells = fgetcsv( $fh, 0, $delim, '"', '\\' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- streaming read
			if ( array( null ) === $cells ) {
				continue;
			}
			if ( 'filter' === $kind ) {
				$v = implode( ' ', array_slice( $cells, 1 ) );
				if ( null === $period && preg_match_all( '/\d{4}-\d{2}-\d{2}/', $v, $m ) && count( $m[0] ) >= 2 ) {
					$w = Window::try_make( $m[0][0], $m[0][1] );
					if ( null !== $w ) {
						$period = array(
							'start' => $w->start,
							'end'   => $w->end,
						);
					}
				}
				continue;
			}
			$key = trim( (string) ( $cells[0] ?? '' ) );
			$cl  = self::int_cell( (string) ( $cells[ $map['clicks'] ] ?? '' ) );
			$im  = self::int_cell( (string) ( $cells[ $map['impressions'] ] ?? '' ) );
			$ctr = self::pct_cell( (string) ( $cells[ $map['ctr'] ] ?? '' ), $decimal_comma );
			$pos = self::num_cell( (string) ( $cells[ $map['position'] ] ?? '' ), $decimal_comma );
			if ( '' === $key || null === $cl || null === $im || null === $ctr || null === $pos ) {
				++$counts['skipped'];
				continue;
			}
			if ( 'query' === $kind && '' !== PiiFilter::reason( $key ) ) {
				++$counts['pii_dropped'];
				continue;
			}
			if ( 'date' === $kind && ! Window::valid_date( $key ) ) {
				++$counts['skipped'];
				continue;
			}
			if ( 'page' === $kind && ( 1 !== preg_match( '#^https?://#i', $key ) || strlen( $key ) > 2048 ) ) {
				++$counts['skipped'];
				continue;
			}
			$rows[] = array(
				'kind'        => $kind,
				'origin'      => 'gsc',
				'key'         => $key,
				'clicks'      => $cl,
				'impressions' => $im,
				'ctr'         => $ctr,
				'position'    => $pos,
			);
			++$counts['accepted'];
		}
		return array(
			'kind'   => $kind,
			'rows'   => $rows,
			'counts' => $counts,
			'period' => $period,
		);
	}

	/**
	 * Delimiter of a header line: `,` `;` or tab.
	 *
	 * @param string $line Line.
	 * @return string
	 */
	public static function delimiter( string $line ): string {
		$best = ',';
		$max  = -1;
		foreach ( array( ',', ';', "\t" ) as $d ) {
			$n = substr_count( $line, $d );
			if ( $n > $max ) {
				$max  = $n;
				$best = $d;
			}
		}
		return $best;
	}

	/**
	 * Normalised header cell.
	 *
	 * @param mixed $s Cell.
	 * @return string
	 */
	public static function norm( $s ): string {
		$s = trim( (string) $s, " \t\"'\xC2\xA0" );
		$s = (string) preg_replace( '/\s+/u', ' ', $s );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/**
	 * Kind of a first header cell.
	 *
	 * @param string $c Normalised cell.
	 * @return string|null
	 */
	public static function kind_of( string $c ): ?string {
		foreach ( self::KINDS as $k ) {
			if ( in_array( $c, self::HEADERS[ $k ], true ) ) {
				return $k;
			}
		}
		return null;
	}

	/**
	 * Integer cell (thousands separators allowed); null when not a number (formula cells included).
	 *
	 * @param string $s Cell.
	 * @return int|null
	 */
	public static function int_cell( string $s ): ?int {
		$s = trim( str_replace( array( "\xC2\xA0", "\xE2\x80\xAF", ' ', ',', '.', "'" ), '', $s ) );
		return 1 === preg_match( '/^\d{1,12}$/', $s ) ? (int) $s : null;
	}

	/**
	 * Decimal cell ("3.25", "3,25", "1,234.5").
	 *
	 * @param string $s             Cell.
	 * @param bool   $decimal_comma Comma is the decimal mark when alone.
	 * @return float|null
	 */
	public static function num_cell( string $s, bool $decimal_comma ): ?float {
		$s = trim( str_replace( array( "\xC2\xA0", "\xE2\x80\xAF", ' ' ), '', $s ) );
		if ( '' === $s || 1 !== preg_match( '/^\d[\d.,]*$/', $s ) ) {
			return null;
		}
		$dot   = strrpos( $s, '.' );
		$comma = strrpos( $s, ',' );
		if ( false !== $dot && false !== $comma ) {
			$dec = $dot > $comma ? '.' : ',';
		} elseif ( false !== $comma ) {
			$dec = ( $decimal_comma || 1 !== preg_match( '/,\d{3}$/', $s ) ) ? ',' : '';
		} else {
			$dec = '.';
		}
		$thou = ',' === $dec ? '.' : ',';
		$s    = str_replace( $thou, '', $s );
		if ( ',' === $dec ) {
			$s = str_replace( ',', '.', $s );
		} elseif ( '' === $dec ) {
			$s = str_replace( ',', '', $s );
		}
		return is_numeric( $s ) ? (float) $s : null;
	}

	/**
	 * Percentage cell to a ratio ("3.2%" -> 0.032).
	 *
	 * @param string $s             Cell.
	 * @param bool   $decimal_comma Decimal comma.
	 * @return float|null
	 */
	public static function pct_cell( string $s, bool $decimal_comma ): ?float {
		$pct = false !== strpos( $s, '%' );
		$v   = self::num_cell( str_replace( '%', '', $s ), $decimal_comma );
		if ( null === $v ) {
			return null;
		}
		return $pct || $v > 1 ? round( $v / 100, 6 ) : $v;
	}
}
