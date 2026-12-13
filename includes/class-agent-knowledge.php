<?php
/**
 * What the wizards know, for agents: the text files of the wizards that run on this site (their own
 * files, such as a price list, and the space's pages a package took along under `knowledge/`). An
 * agent searches them by words and reads one whole; the chat of engenty goose offers both to the agents
 * an admin gives them to. Not in the REST API and not for MCP clients: what a wizard holds stays on the
 * site unless an agent is given it.
 *
 * @package Engenty_Wizards
 */

defined( 'ABSPATH' ) || exit;

/**
 * Searching and reading the wizards' files.
 */
class Engenty_Agent_Knowledge {

	const SEARCH = 'engenty-wizards/knowledge-search';

	const READ = 'engenty-wizards/knowledge-read';

	/** The kinds of file that are text. */
	const TEXT = array( 'md', 'txt', 'csv', 'json' );

	/** A passage a search gives is about this long. */
	const PASSAGE = 1200;

	/** A search gives this many passages. */
	const HITS = 6;

	/** A read gives this much of a file at once. */
	const READ_CHARS = 20000;

	/** Hooks in. */
	public static function init() {
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * The two abilities, while a live wizard has text files.
	 */
	public static function register() {
		if ( ! function_exists( 'wp_register_ability' ) || ! self::files() ) {
			return;
		}
		$meta = array(
			'annotations' => array(
				'readonly'    => true,
				'destructive' => false,
			),
			'visitors'    => true,
		);
		wp_register_ability(
			self::SEARCH,
			array(
				'label'               => __( 'Search what the wizards know', 'engenty-wizards' ),
				'description'         => 'Search the files of the wizards on this website (' . self::names() . '): price lists, product ranges, the pages they know. Gives the passages that match best, with the file they are in. Use the words the files would use.',
				'category'            => Engenty_Abilities::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'query' => array(
							'type'        => 'string',
							'description' => 'What to look for, in a few words.',
						),
					),
					'required'   => array( 'query' ),
				),
				'execute_callback'    => static fn( $input = null ) => self::search( is_array( $input ) ? $input : array() ),
				'permission_callback' => '__return_true',
				'meta'                => $meta,
			)
		);
		wp_register_ability(
			self::READ,
			array(
				'label'               => __( 'Read a wizard\'s file', 'engenty-wizards' ),
				'description'         => 'Read one file of a wizard on this website whole, as a search named it (wizard and file).',
				'category'            => Engenty_Abilities::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'wizard' => array(
							'type'        => 'string',
							'description' => 'The wizard, as the search gave it.',
						),
						'file'   => array(
							'type'        => 'string',
							'description' => 'The file, as the search gave it.',
						),
						'from'   => array(
							'type'        => 'integer',
							'description' => 'Where to go on in a long file: the `next` a read gave.',
						),
					),
					'required'   => array( 'wizard', 'file' ),
				),
				'execute_callback'    => static fn( $input = null ) => self::read( is_array( $input ) ? $input : array() ),
				'permission_callback' => '__return_true',
				'meta'                => $meta,
			)
		);
	}

	/**
	 * The text files of the live wizards: `wizard` (id), `title`, `path`.
	 *
	 * @return array<array{wizard: string, title: string, path: string}>
	 */
	private static function files() {
		static $files = null;
		if ( null !== $files ) {
			return $files;
		}
		$files = array();
		foreach ( Engenty_Packages::all() as $w ) {
			if ( 'live' !== $w['status'] ) {
				continue;
			}
			foreach ( (array) $w['files'] as $f ) {
				$path = (string) ( $f['path'] ?? '' );
				if ( in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), self::TEXT, true ) ) {
					$files[] = array(
						'wizard' => (string) $w['id'],
						'title'  => (string) $w['title'],
						'path'   => $path,
					);
				}
			}
		}
		return $files;
	}

	/**
	 * The wizards that have files, by title, for the description.
	 *
	 * @return string
	 */
	private static function names() {
		return implode( ', ', array_unique( array_column( self::files(), 'title' ) ) );
	}

	/**
	 * A file's text, or null.
	 *
	 * @param array $file One of `files()`.
	 * @return string|null
	 */
	private static function text( array $file ) {
		$asset = Engenty_Storage::get( 'wizard:' . $file['wizard'], $file['path'] );
		return $asset && is_string( $asset['data'] ) ? $asset['data'] : null;
	}

	/**
	 * The passages of a file: paragraphs put together up to about `PASSAGE`; a table's rows in groups,
	 * each with the table's head.
	 *
	 * @param string $path The file.
	 * @param string $text Its text.
	 * @return string[]
	 */
	private static function passages( $path, $text ) {
		$csv   = 'csv' === strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$lines = preg_split( '/\r\n|\r|\n/', trim( $text ) );
		$head  = $csv ? (string) array_shift( $lines ) : '';
		$parts = $csv ? $lines : preg_split( '/\n\s*\n/', trim( $text ) );
		$out   = array();
		$now   = '';
		foreach ( $parts as $part ) {
			$part = trim( (string) $part );
			if ( '' === $part ) {
				continue;
			}
			if ( '' !== $now && mb_strlen( $now ) + mb_strlen( $part ) > self::PASSAGE ) {
				$out[] = $now;
				$now   = '';
			}
			$now .= ( '' === $now ? ( $csv ? $head . "\n" : '' ) : ( $csv ? "\n" : "\n\n" ) ) . mb_substr( $part, 0, self::PASSAGE * 2 );
		}
		if ( '' !== $now ) {
			$out[] = $now;
		}
		return $out;
	}

	/**
	 * The words of a text, lower case.
	 *
	 * @param string $text The text.
	 * @return array<string, true>
	 */
	private static function words( $text ) {
		preg_match_all( '/[\p{L}\p{N}]{2,}/u', mb_strtolower( (string) $text ), $m );
		return array_fill_keys( $m[0] ?? array(), true );
	}

	/**
	 * The passages that hold the query's words best: a word counts by how few passages hold it, a word
	 * that starts one of the passage's words counts half (plural, compounds).
	 *
	 * @param array $input `query`.
	 * @return array|WP_Error `{ hits: [{ wizard, title, file, text }] }`.
	 */
	public static function search( array $input ) {
		$wanted = self::words( mb_substr( (string) ( $input['query'] ?? '' ), 0, 300 ) );
		if ( ! $wanted ) {
			return new WP_Error( 'engenty_query', 'Say what to look for.' );
		}
		$all = array();
		foreach ( self::files() as $file ) {
			$text = self::text( $file );
			if ( null === $text ) {
				continue;
			}
			foreach ( self::passages( $file['path'], $text ) as $passage ) {
				$all[] = array( $file, $passage, self::words( $file['path'] . ' ' . $passage ) );
			}
		}
		$found  = array();
		$counts = array();
		foreach ( $all as $i => list( , , $words ) ) {
			$found[ $i ] = array();
			foreach ( array_keys( $wanted ) as $word ) {
				$weight = isset( $words[ $word ] ) ? 1.0 : 0.0;
				if ( ! $weight && mb_strlen( $word ) >= 4 ) {
					foreach ( array_keys( $words ) as $one ) {
						if ( str_starts_with( $one, $word ) || ( mb_strlen( $one ) >= 4 && str_starts_with( $word, $one ) ) ) {
							$weight = 0.5;
							break;
						}
					}
				}
				if ( $weight ) {
					$found[ $i ][ $word ] = $weight;
					$counts[ $word ]      = ( $counts[ $word ] ?? 0 ) + 1;
				}
			}
		}
		$scores = array();
		foreach ( $found as $i => $words ) {
			$score = 0.0;
			foreach ( $words as $word => $weight ) {
				$score += $weight * ( 1 + log( count( $all ) / $counts[ $word ] ) );
			}
			if ( $score > 0 ) {
				$scores[ $i ] = $score;
			}
		}
		arsort( $scores );
		$hits = array();
		foreach ( array_slice( array_keys( $scores ), 0, self::HITS ) as $i ) {
			list( $file, $passage ) = $all[ $i ];
			$hits[]                 = array(
				'wizard' => $file['wizard'],
				'title'  => $file['title'],
				'file'   => $file['path'],
				'text'   => $passage,
			);
		}
		return $hits
			? array( 'hits' => $hits )
			: array(
				'hits' => array(),
				'note' => 'Nothing in the wizards\' files matches. Try other words, or say you do not know.',
			);
	}

	/**
	 * One file whole, or from where the last read stopped.
	 *
	 * @param array $input `wizard`, `file`, `from`.
	 * @return array|WP_Error `{ wizard, title, file, text, next? }`.
	 */
	public static function read( array $input ) {
		$wizard = (string) ( $input['wizard'] ?? '' );
		$path   = (string) ( $input['file'] ?? '' );
		foreach ( self::files() as $file ) {
			if ( ( $file['wizard'] === $wizard || $file['title'] === $wizard ) && $file['path'] === $path ) {
				$text = (string) self::text( $file );
				$from = max( 0, (int) ( $input['from'] ?? 0 ) );
				$part = mb_substr( $text, $from, self::READ_CHARS );
				$out  = array(
					'wizard' => $file['wizard'],
					'title'  => $file['title'],
					'file'   => $file['path'],
					'text'   => $part,
				);
				if ( $from + mb_strlen( $part ) < mb_strlen( $text ) ) {
					$out['next'] = $from + mb_strlen( $part );
				}
				return $out;
			}
		}
		return new WP_Error( 'engenty_file', 'No such file. Search first: it names the wizard and the file.' );
	}
}
