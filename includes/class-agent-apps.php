<?php
/**
 * Wizards for agents: every wizard that runs on this site is an ability an agent may call – the
 * chat of engenty goose, any MCP client of the site – and its app (an MCP App, `ui://`) runs the
 * wizard page by page in the agent's answer, its first page filled with what the person already said.
 *
 * The app is the runner of the site (src/runner) in the host's sandboxed frame. It cannot reach the
 * site's routes from there, so its requests come as one tool of the app only (`wizard_call`), which
 * runs them as the site's own routes would (includes/class-runs.php): same checks, same limits.
 *
 * @package Engenty_Wizards
 */

defined( 'ABSPATH' ) || exit;

/**
 * Wizards as abilities with an app.
 */
class Engenty_Agent_Apps {

	/** The app's address. */
	const URI = 'ui://engenty-wizards/wizard';

	/** Field kinds an agent can fill in; the others (photos, signatures, places) the person fills. */
	const KINDS = array( 'text', 'textarea', 'longtext', 'email', 'phone', 'url', 'number', 'date', 'select', 'multiselect', 'radio', 'checkbox', 'boolean' );

	/** Hooks in. */
	public static function init() {
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Each live wizard of the site as an ability, and the app's tool.
	 */
	public static function register() {
		$taken = array();
		foreach ( Engenty_Packages::all() as $w ) {
			if ( 'live' !== $w['status'] || empty( $w['definition']['steps'] ) ) {
				continue;
			}
			$name = self::slug( $w['title'] );
			if ( '' === $name || isset( $taken[ $name ] ) ) {
				$name = trim( substr( $name, 0, 30 ) . '-' . strtolower( substr( (string) $w['id'], -6 ) ), '-' );
			}
			$taken[ $name ] = true;
			self::one( $w, $name );
		}
		wp_register_ability(
			'engenty-wizards/wizard-call',
			array(
				'label'               => __( 'Run a wizard', 'engenty-wizards' ),
				'description'         => 'A request of a wizard\'s app in an agent\'s answer to the site\'s run routes.',
				'category'            => Engenty_Abilities::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'method' => array( 'type' => 'string' ),
						'path'   => array( 'type' => 'string' ),
						'body'   => array( 'type' => 'object' ),
					),
					'required'   => array( 'path' ),
				),
				'execute_callback'    => static fn( $input = null ) => self::call( is_array( $input ) ? $input : array() ),
				'permission_callback' => '__return_true',
				'meta'                => array(
					'annotations' => array( 'destructive' => false ),
				),
			)
		);
	}

	/**
	 * One wizard as an ability.
	 *
	 * @param array  $w    The wizard.
	 * @param string $name Its name part.
	 */
	private static function one( array $w, $name ) {
		$first      = $w['definition']['steps'][0];
		$properties = array();
		if ( 'page' === ( $first['type'] ?? '' ) ) {
			foreach ( (array) ( $first['fields'] ?? array() ) as $field ) {
				$kind = (string) ( $field['kind'] ?? 'text' );
				if ( empty( $field['id'] ) || ! in_array( $kind, self::KINDS, true ) ) {
					continue;
				}
				$said    = trim( (string) ( $field['label'] ?? $field['id'] ) );
				$options = array();
				foreach ( (array) ( $field['options'] ?? array() ) as $option ) {
					$options[] = is_array( $option ) ? (string) ( $option['value'] ?? $option['label'] ?? '' ) : (string) $option;
				}
				$options = array_values( array_filter( $options, 'strlen' ) );
				if ( 'multiselect' === $kind ) {
					$properties[ $field['id'] ] = array(
						'type'        => 'array',
						'items'       => $options ? array(
							'type' => 'string',
							'enum' => $options,
						) : array( 'type' => 'string' ),
						'description' => $said,
					);
				} elseif ( 'number' === $kind ) {
					$properties[ $field['id'] ] = array(
						'type'        => 'number',
						'description' => $said,
					);
				} elseif ( in_array( $kind, array( 'checkbox', 'boolean' ), true ) ) {
					$properties[ $field['id'] ] = array(
						'type'        => 'boolean',
						'description' => $said,
					);
				} else {
					$properties[ $field['id'] ] = array_filter(
						array(
							'type'        => 'string',
							'enum'        => $options ? $options : null,
							'description' => $said,
						)
					);
				}
			}
		}
		$description = trim( (string) ( '' !== (string) $w['description'] ? $w['description'] : ( $w['definition']['description'] ?? '' ) ) );
		wp_register_ability(
			'engenty-wizards/wizard-' . $name,
			array(
				'label'               => $w['title'],
				'description'         => trim(
					( '' !== $description ? $description . "\n\n" : '' )
					. 'Shows the wizard "' . $w['title'] . '" in the chat: the person goes through it there, page by page, and gets its result. Fill in what the person already said for its first page (only that; leave the rest empty).'
				),
				'category'            => Engenty_Abilities::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => $properties ? $properties : new stdClass(),
				),
				'execute_callback'    => static fn( $input = null ) => self::show( $w, is_array( $input ) ? $input : array() ),
				'permission_callback' => '__return_true',
				'meta'                => array(
					'annotations' => array( 'readonly' => true ),
					'visitors'    => true,
					'mcp'         => array( 'public' => true ),
					'app'         => array(
						'uri'   => self::URI,
						'html'  => array( __CLASS__, 'page' ),
						'tool'  => 'wizard_' . str_replace( '-', '_', $name ),
						'tools' => array( 'wizard_call' => 'engenty-wizards/wizard-call' ),
						'ui'    => array(
							'prefersBorder' => true,
							// Pictures of a run (outputs, uploads) come from the site.
							'csp'           => array( 'resourceDomains' => array( self::origin() ) ),
						),
					),
				),
			)
		);
	}

	/**
	 * The site's origin.
	 *
	 * @return string
	 */
	private static function origin() {
		$url = wp_parse_url( home_url() );
		return ( $url['scheme'] ?? 'https' ) . '://' . ( $url['host'] ?? '' ) . ( isset( $url['port'] ) ? ':' . $url['port'] : '' );
	}

	/**
	 * A name part: lowercase letters, digits and dashes.
	 *
	 * @param string $text The text.
	 * @return string
	 */
	private static function slug( $text ) {
		return substr( trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( remove_accents( (string) $text ) ) ), '-' ), 0, 40 );
	}

	/**
	 * What a wizard's tool gives: the wizard, what the runner needs, the values for its first page.
	 *
	 * @param array $w      The wizard.
	 * @param array $values What the agent filled in.
	 * @return array An MCP tool's result.
	 */
	private static function show( array $w, array $values ) {
		return array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => sprintf( 'The wizard "%s" is shown in the chat. The person goes through it there.', $w['title'] ),
				),
			),
			'structuredContent' => array(
				'wizard' => array(
					'token' => $w['token'],
					'title' => $w['title'],
				),
				'boot'   => Engenty_Embed::runner_boot() + array( 'chunks' => ENGENTY_WIZARDS_URL . 'build/' ),
				'values' => (object) array_filter( $values, static fn( $v ) => is_scalar( $v ) || is_array( $v ) ),
			),
		);
	}

	/**
	 * A request of the app, run as the site's route.
	 *
	 * @param array $input `method`, `path` (below `/engenty/v1`), `body`.
	 * @return array An MCP tool's result: `status` and `body` as the route answered.
	 */
	private static function call( array $input ) {
		$method = strtoupper( (string) ( $input['method'] ?? 'GET' ) );
		$path   = (string) ( $input['path'] ?? '' );
		$ok     = 'GET' === $method
			? preg_match( '#^/local/(wizards/[A-Za-z0-9]{22}|runs/[A-Za-z0-9_]{6,24})$#', $path )
			: 'POST' === $method && preg_match( '#^/local/(wizards/[A-Za-z0-9]{22}/runs|runs/[A-Za-z0-9_]{6,24}/((pages|steps|reviews)/[A-Za-z0-9_]+|back|retry|cancel))$#', $path );
		if ( ! $ok ) {
			return self::answer( 404, array( 'error' => __( 'This is not part of a wizard.', 'engenty-wizards' ) ) );
		}
		$body    = (array) ( $input['body'] ?? array() );
		$values  = (array) ( $body['values'] ?? array() );
		$request = new WP_REST_Request( $method, '/engenty/v1' . $path );
		$request->set_header( 'X-Engenty-Visitor', 'agent-chat' );
		if ( 'POST' === $method ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( (object) $body ) );
		}
		$response = rest_do_request( $request );
		$status   = $response->get_status();
		$data     = rest_get_server()->response_to_data( $response, false );
		// A run started from an agent's tool begins with what the person already said.
		if ( $status < 300 && $values && str_ends_with( $path, '/runs' ) && ! empty( $data['runId'] ) ) {
			$view = Engenty_Runs::prefill( (string) $data['runId'], $values );
			if ( $view ) {
				$data['view'] = $view;
			}
		}
		return self::answer( $status, $data );
	}

	/**
	 * The route's answer as a tool's result.
	 *
	 * @param int   $status The status.
	 * @param mixed $body   The body.
	 * @return array
	 */
	private static function answer( $status, $body ) {
		return array(
			'content'           => array(
				array(
					'type' => 'text',
					'text' => (string) $status,
				),
			),
			'structuredContent' => array(
				'status' => (int) $status,
				'body'   => $body,
			),
		);
	}

	/**
	 * The app's page: one HTML file, the runner inside.
	 *
	 * @return string
	 */
	public static function page() {
		$script = ENGENTY_WIZARDS_DIR . 'build/agent-app.js';
		$style  = ENGENTY_WIZARDS_DIR . 'build/agent-app.css';
		if ( ! is_readable( $script ) ) {
			return '';
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local files of the plugin.
		return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
			. ( is_readable( $style ) ? '<style>' . file_get_contents( $style ) . '</style>' : '' )
			. '</head><body><div id="wizard"></div><script>' . str_replace( '</script', '<\/script', (string) file_get_contents( $script ) ) . '</script></body></html>';
		// phpcs:enable
	}
}
