<?php
/**
 * Engine Adapter — puente entre los adaptadores de "modo conector" (WPML, y en el
 * futuro TranslatePress) y el motor ACTUAL del plugin (Transleti_Machine_Translator
 * + gateway/billing vía Transleti_Api_Client).
 *
 * El código WPML portado del connector antiguo esperaba un objeto con la interfaz de
 * Transleti_LibreTranslate_API: translate($text,$source,$target) / translate_batch(...).
 * Este adaptador expone ESA MISMA interfaz pero por dentro:
 *   1) invierte el orden de argumentos (connector: texto,ORIGEN,DESTINO; motor actual:
 *      texto,DESTINO,ORIGEN) — si no se invierte, todo traduce al revés;
 *   2) pone el billing gate delante (check_status ACTIVE) → el usuario de WPML también
 *      necesita suscripción = monetización;
 *   3) hereda gratis DNT, guarda de script, anti-chatter y agrupación del motor actual.
 *
 * INERTE al cargar: solo define la clase, sin add_action/filter ni instanciación. No
 * afecta a nada hasta que el conmutador de modo del Core lo instancie en modo conector.
 *
 * @package Transleti
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Transleti_Engine_Adapter {

	/** @var Transleti_Machine_Translator */
	private $engine;

	/** @var Transleti_Api_Client */
	private $api_client;

	/** Cache por petición del gate de billing (null = aún no comprobado). */
	private ?bool $active_cache = null;

	public function __construct( Transleti_Machine_Translator $engine, Transleti_Api_Client $api_client ) {
		$this->engine     = $engine;
		$this->api_client = $api_client;
	}

	/**
	 * Factory equivalente a Transleti_LibreTranslate_API::from_settings() del connector.
	 * $mode se acepta por compatibilidad de firma; el motor actual es único.
	 */
	public static function from_settings( string $mode = 'wpml' ): self {
		$settings = get_option( 'transleti_settings', [] );
		if ( ! is_array( $settings ) ) {
			$settings = [];
		}
		$engine     = new Transleti_Machine_Translator( $settings );
		$api_client = new Transleti_Api_Client( (string) ( $settings['api_key'] ?? '' ) );
		return new self( $engine, $api_client );
	}

	/**
	 * Traduce un texto. Firma del connector: (texto, ORIGEN, DESTINO).
	 * Si el billing no está activo, devuelve el texto ORIGINAL sin tocar (gate seguro:
	 * no traduce, no lanza excepción, WPML se queda con el original).
	 */
	public function translate( string $text, string $source, string $target ): string {
		if ( '' === trim( $text ) ) {
			return $text;
		}
		if ( ! $this->is_active() ) {
			return $text; // gate: sin suscripción no se traduce.
		}
		// Reordenar: motor actual = (texto, DESTINO, ORIGEN).
		$result = $this->engine->translate_single( $text, $target, $source );
		return ( is_string( $result ) && '' !== $result ) ? $result : $text;
	}

	/**
	 * Traduce un lote. Firma del connector: (array textos, ORIGEN, DESTINO[, formato]).
	 * Devuelve array alineado por CLAVE con la entrada; los que no se traduzcan quedan
	 * con su texto original (el WPML-translator del connector ya reintenta por item, así
	 * que una alineación defensiva es suficiente).
	 */
	public function translate_batch( array $texts, string $source, string $target, string $format = 'text' ): array {
		if ( empty( $texts ) ) {
			return [];
		}
		if ( ! $this->is_active() ) {
			return $texts; // gate: devuelve los originales, alineados.
		}
		// Reordenar: motor actual = (array, DESTINO, ORIGEN). OJO: translate() devuelve
		// el array keyed por el STRING DE ORIGEN (no por la clave de entrada) y puede
		// OMITIR los que descartó. Alineamos por el texto original; donde no haya
		// traducción, se deja el original.
		$translated = $this->engine->translate( $texts, $target, $source );

		$out = [];
		foreach ( $texts as $key => $original ) {
			$out[ $key ] = (
				is_array( $translated )
				&& isset( $translated[ $original ] )
				&& is_string( $translated[ $original ] )
				&& '' !== $translated[ $original ]
			) ? $translated[ $original ] : $original;
		}
		return $out;
	}

	/**
	 * Estado de la API/billing (misma forma que espera el código WPML).
	 *
	 * @return array
	 */
	public function check_api_status( bool $force = false ): array {
		return $this->api_client->check_status( $force );
	}

	/** ¿El motor está operativo? (equivalente a test_connection del connector). */
	public function test_connection(): bool {
		return $this->engine->is_available();
	}

	/* ================================================================== */

	/** Gate de billing: activo solo si la suscripción valida ACTIVE para este dominio. */
	private function is_active(): bool {
		if ( null !== $this->active_cache ) {
			return $this->active_cache;
		}
		$status = $this->api_client->check_status( false );
		$this->active_cache = (
			( isset( $status['valid'] ) && true === $status['valid'] )
			|| ( isset( $status['code'] ) && 'ACTIVE' === $status['code'] )
		);
		return $this->active_cache;
	}
}
