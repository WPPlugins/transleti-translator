<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Core translation engine — output buffer, HTML parsing, string replacement.
 */
class Transleti_Translation_Render {

    // Fail-open grace for the render-side <title> gate (seconds): hold the page
    // at 503 this long after first detecting an untranslated <title>, then serve
    // anyway so a title that never translates cannot strand the page forever.
    private const TITLE_GATE_GRACE = 1800;

    private array $settings;
    private ?Transleti_Query $query = null;
    private ?Transleti_Machine_Translator $mt = null;
    private ?Transleti_Url_Converter $url_converter = null;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Start the output buffer to capture and translate the page.
     * Hooked to 'template_redirect' at priority 0.
     */
    public function start_output_buffer(): void {
        global $transleti_current_language;

        if ( is_admin() || $this->is_editor_frame() ) {
            return;
        }

        // Detect language from URL
        $this->get_url_converter()->detect_language();

        // On default language without editor: minimal processing (just link handling)
        if ( $transleti_current_language === $this->settings['default_language'] ) {
            return;
        }

        // Safety: skip if memory already above 80% of limit
        $limit = $this->get_memory_limit_bytes();
        if ( $limit > 0 && memory_get_usage( true ) > $limit * 0.8 ) {
            return;
        }

        mb_http_output( 'UTF-8' );
        // Gate for gettext wrapping: only emit <transleti-gettext> markers when we
        // know this buffer will strip them before sending the response. The
        // gettext-manager reads this global.
        $GLOBALS['transleti_output_buffer_started'] = true;
        // Open a callback-based output buffer that wraps the entire response.
        // The matching close lives in the shutdown function below; ob_end_flush
        // triggers translate_page() with the full buffered output and ships the
        // mutated HTML to the client.
        $start_level = ob_get_level();
        ob_start( [ $this, 'translate_page' ] );
        register_shutdown_function( static function () use ( $start_level ) {
            while ( ob_get_level() > $start_level ) {
                ob_end_flush();
            }
        } );
    }

    /**
     * Start the output buffer for admin-ajax.php responses that originated on
     * a translated frontend page (HivePress live search, WC mini-cart, comment
     * replies, infinite scroll, etc.).
     *
     * The target language is taken from the HTTP Referer — if the visitor is
     * browsing `/es/foo/`, their AJAX requests should come back in Spanish.
     * translate_page() already handles both JSON payloads (array_walk_recursive)
     * and HTML fragments (DOMDocument), so we reuse it as the buffer callback.
     *
     * Hooked to 'init' at priority 0 in the AJAX branch of Transleti_Core.
     */
    public function start_ajax_output_buffer(): void {
        global $transleti_current_language;

        if ( ! wp_doing_ajax() ) {
            return;
        }

        $referer = isset( $_SERVER['HTTP_REFERER'] )
            ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) )
            : '';
        if ( $referer === '' ) {
            return;
        }

        // Skip AJAX fired from the WP admin UI — those responses go to admin
        // screens, which we never translate.
        if ( strpos( $referer, '/wp-admin/' ) !== false ) {
            return;
        }

        // Skip Stripe / payment-gateway AJAX responses. They contain payment
        // intent IDs, client secrets and short alphanumeric tokens that the
        // recursive JSON walker would happily try to translate, and any
        // re-encoding cycle risks corrupting the values the JS payment SDK
        // expects byte-for-byte.
        // Read-only check on the WC AJAX action name; no state change. WC's own
        // AJAX endpoint already enforces its own nonce on the actual request.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $wc_action = isset( $_GET['wc-ajax'] ) ? sanitize_text_field( wp_unslash( $_GET['wc-ajax'] ) ) : '';
        if ( $wc_action !== '' && (
            str_contains( $wc_action, 'stripe' )
            || str_contains( $wc_action, 'payment_intent' )
            || str_contains( $wc_action, 'paypal' )
            || str_contains( $wc_action, 'klarna' )
            || str_contains( $wc_action, 'apple_pay' )
            || str_contains( $wc_action, 'google_pay' )
        ) ) {
            return;
        }

        $lang = $this->get_url_converter()->get_lang_from_url_string( $referer );
        if ( empty( $lang ) || $lang === $this->settings['default_language'] ) {
            return;
        }

        // Don't risk breaking the AJAX response if we're already tight on RAM.
        $limit = $this->get_memory_limit_bytes();
        if ( $limit > 0 && memory_get_usage( true ) > $limit * 0.8 ) {
            return;
        }

        $transleti_current_language = $lang;
        mb_http_output( 'UTF-8' );
        $GLOBALS['transleti_output_buffer_started'] = true;
        // Same callback-based pattern as start_output_buffer(); the matching
        // close lives in the shutdown function below and triggers translate_page()
        // on the buffered AJAX response.
        $start_level = ob_get_level();
        ob_start( [ $this, 'translate_page' ] );
        register_shutdown_function( static function () use ( $start_level ) {
            while ( ob_get_level() > $start_level ) {
                ob_end_flush();
            }
        } );
    }

    /**
     * Translate the entire page HTML.
     * Called as output buffer callback.
     */
    public function translate_page( string $output ): string {
        global $transleti_current_language;

        if ( empty( $output ) || empty( $transleti_current_language ) || $transleti_current_language === $this->settings['default_language'] ) {
            return $output;
        }

        // Safety: abort if memory is above 70% of limit (DOM parsing is memory-intensive)
        $limit = $this->get_memory_limit_bytes();
        if ( $limit > 0 && memory_get_usage( true ) > $limit * 0.7 ) {
            return $output;
        }

        // Skip sitemaps, REST API responses outside our filter, xmlrpc
        $url_converter = $this->get_url_converter();
        $current_url   = $url_converter->cur_page_url( false );
        if ( strpos( $current_url, 'xmlrpc.php' ) !== false ) {
            return $output;
        }

        // Handle JSON responses: wrappers can't survive a JSON serialisation
        // cycle (no DOM pipeline for JSON), so resolve them inline on string
        // values before decoding.
        $json = json_decode( $output, true );
        if ( $json !== null && $json !== $output ) {
            $gettext_json = Transleti_Core::get_instance()->get_component( 'gettext_manager' );
            if ( is_array( $json ) ) {
                array_walk_recursive( $json, function ( &$value ) use ( $gettext_json ) {
                    if ( is_string( $value ) ) {
                        if ( $gettext_json && strpos( $value, 'transleti-gettext' ) !== false ) {
                            $value = $gettext_json->process_gettext_in_html( $value );
                        }
                        if ( ! empty( trim( $value ) ) && $this->looks_like_text( $value ) ) {
                            $translated = $this->translate_string( $value );
                            if ( $translated !== null ) {
                                $value = $translated;
                            }
                        }
                    }
                } );
            }
            return wp_json_encode( $json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        }

        // Resolve gettext wrappers BEFORE DOM parse. Some plugins emit
        // wrappers inside HTML attribute values with mixed escaping (GDPR
        // Cookie uses htmlspecialchars with ENT_NOQUOTES, so `<` becomes
        // `&lt;` but `"` stays raw). DOMDocument sees the raw inner quote,
        // closes the attribute early, and mangles the wrapper's base64
        // payload into lowercased fake attributes — irreversible after the
        // fact. Running the resolver first cleans them while they're still
        // identifiable.
        $gettext = Transleti_Core::get_instance()->get_component( 'gettext_manager' );
        if ( $gettext && strpos( $output, 'transleti-gettext' ) !== false ) {
            $output = $gettext->process_gettext_in_html( $output );
        }

        // Parse HTML with DOMDocument
        // Las plantillas <script type="text/template"> se traducen aparte y
        // ANTES: su contenido es HTML, pero el analizador lo ve como un unico
        // bloque de texto opaco y el recorrido normal lo excluye a proposito.
        $output = $this->translate_script_templates( $output );

        $dom = $this->parse_html( $output );
        if ( $dom === null ) {
            return $output;
        }

        $xpath = new DOMXPath( $dom );

        // Collect translatable strings and their DOM references
        $translatable = [];
        $nodes_map    = [];

        // 0. Lo marcado como intraducible se APUNTA antes de nada. Excluirlo de
        // esta pagina no basta: la meta description se arma aparte y sin
        // etiquetas, asi que el texto protegido viaja dentro de una frase que si
        // hay que traducir. Ver Transleti_Batch_Translator::remember_protected_texts().
        $this->register_protected_texts( $xpath );

        // 1. Text nodes (excluding script, style, textarea, code, pre)
        $this->extract_text_nodes( $xpath, $translatable, $nodes_map );

        // 2. Translatable attributes (alt, title, placeholder, content of meta)
        $this->extract_attribute_nodes( $xpath, $translatable, $nodes_map );

        // 3. Page title
        $this->extract_page_title( $xpath, $translatable, $nodes_map );

        if ( empty( $translatable ) ) {
            return $output;
        }

        // Get/create translations
        $translated = $this->process_strings( $translatable, $transleti_current_language );

        // Check if we're in editor preview mode
        $is_preview = Transleti_Translation_Editor::is_preview_mode();

        // Render-side SEO title gate. The hash-based gate (class-seo-gate.php)
        // proves post_title/body are translated, but the real <title> is a
        // composite ("Post - Site - Tagline") only knowable here at render time.
        // If it came back a cache miss on a gateable secondary-language page,
        // serve the 503 pending page instead of leaking an English <title> to
        // bots. process_strings() above already registered it for the batch.
        if ( ! $is_preview ) {
            $title_idx = null;
            foreach ( $nodes_map as $ti => $node_info ) {
                if ( $node_info['type'] === 'title' ) {
                    $title_idx = $ti;
                    break;
                }
            }
            if ( $title_idx !== null && ! isset( $translated[ $title_idx ] ) ) {
                $seo_gate = Transleti_Core::get_instance()->get_component( 'seo_gate' );
                if ( $seo_gate
                    && method_exists( $seo_gate, 'is_gateable_request' )
                    && $seo_gate->is_gateable_request()
                    && $this->title_gate_hold( $translatable[ $title_idx ], $transleti_current_language ) ) {
                    global $post;
                    return $seo_gate->pending_response_html( ( is_singular() && $post ) ? $post : null );
                }
            }
        }

        // Replace strings in DOM
        foreach ( $nodes_map as $i => $node_info ) {
            $translation = $translated[ $i ] ?? null;

            if ( $node_info['type'] === 'text' ) {
                // In preview mode, wrap text nodes' parent with translate-id
                if ( $is_preview ) {
                    $parent = $node_info['node']->parentNode;
                    if ( $parent && $parent->nodeType === XML_ELEMENT_NODE ) {
                        $tid = Transleti_Translation_Editor::next_translate_id();
                        $parent->setAttribute( 'data-transleti-translate-id', $tid );
                        $parent->setAttribute( 'data-transleti-node-group', 'text' );
                        // Carry the true source string (base64) so the editor identifies
                        // the real dictionary row instead of the displayed translation.
                        $parent->setAttribute( 'data-transleti-original', base64_encode( $translatable[ $i ] ) );
                    }
                }
                if ( $translation !== null ) {
                    $node_info['node']->nodeValue = str_replace(
                        $translatable[ $i ],
                        $translation,
                        $node_info['node']->nodeValue
                    );
                }
            } elseif ( $node_info['type'] === 'attribute' ) {
                if ( $is_preview ) {
                    $tid = Transleti_Translation_Editor::next_translate_id();
                    $node_info['node']->setAttribute( 'data-transleti-translate-id-' . $node_info['attr'], $tid );
                    $node_info['node']->setAttribute( 'data-transleti-node-group', $this->get_node_group( $node_info['attr'] ) );
                    $node_info['node']->setAttribute( 'data-transleti-original', base64_encode( $translatable[ $i ] ) );
                }
                if ( $translation !== null ) {
                    $node_info['node']->setAttribute(
                        $node_info['attr'],
                        str_replace( $translatable[ $i ], $translation, $node_info['node']->getAttribute( $node_info['attr'] ) )
                    );
                }
            } elseif ( $node_info['type'] === 'title' ) {
                if ( $is_preview ) {
                    $node_info['node']->setAttribute( 'data-transleti-translate-id', Transleti_Translation_Editor::next_translate_id() );
                    $node_info['node']->setAttribute( 'data-transleti-node-group', 'meta' );
                    $node_info['node']->setAttribute( 'data-transleti-original', base64_encode( $translatable[ $i ] ) );
                }
                if ( $translation !== null ) {
                    $node_info['node']->nodeValue = $translation;
                }
            }
        }

        // SEO head backstop. RankMath/SEO plugins build the <title> and the
        // theme prints <html lang> during wp_head, when the target-language
        // context may not yet be active on some hosts (page cache / hook
        // timing) — leaving an empty <title> and lang="en" on a translated
        // page even though the body translates fine here. This output buffer
        // always runs with the correct language, so repair both now.
        if ( ! $is_preview ) {
            $this->fix_document_language( $dom );
            $this->backfill_empty_title( $dom, $xpath, $transleti_current_language );
        }

        // Handle links — add language prefix
        if ( $this->settings['force_language_to_links'] === 'yes' ) {
            $this->force_language_to_links( $dom, $xpath );
        }

        // Image translation — swap <img src>, srcset, <source>, etc. with
        // localized replacements stored by the admin. Runs after text/attr
        // substitution so altered alt/title text doesn't interfere.
        if ( class_exists( 'Transleti_Image_Translation' ) ) {
            Transleti_Image_Translation::get_instance()->process_dom( $xpath, $transleti_current_language );
        }

        // Save back to HTML
        $translated_html = $this->save_html( $dom );

        if ( empty( $translated_html ) ) {
            return $output;
        }

        // Process gettext wrapper tags (post-DOM pass — catches anything
        // introduced by render, e.g. meta tags rewritten from JSON sources).
        if ( $gettext ) {
            $translated_html = $gettext->process_gettext_in_html( $translated_html );
        }

        // The iframe preview script (translate-dom-changes.js) is enqueued
        // via wp_enqueue_scripts in Transleti_Translation_Editor::enqueue_preview_script(),
        // so it is rendered through WordPress' standard script pipeline.

        return $translated_html;
    }

    /**
     * Process translatable strings — CACHE-ONLY lookup. Never calls LibreTranslate
     * at request time: blocking the render on translation is catastrophic for SEO
     * (bot timeouts) and latency under queue load. Unknown strings fall back to
     * the original; they'll be discovered and translated by the batch cron.
     * The SEO gate (class-seo-gate.php) ensures untranslated singular pages
     * return 503 instead of being served with English fallbacks.
     *
     * We still register unknown strings in the dictionary (status=NOT_TRANSLATED)
     * so the batch can see them — but no HTTP to LT from a page render.
     *
     * @return array Translations indexed by position (missing entries = no cache hit)
     */
    public function process_strings( array $strings, string $lang_code ): array {
        $query = $this->get_query();

        $query->ensure_table( $lang_code );

        $dictionary = $query->get_existing_translations( array_values( $strings ), $lang_code );

        $translated  = [];
        $new_strings = [];

        foreach ( $strings as $i => $string ) {
            if ( isset( $dictionary[ $string ] ) && ! empty( $dictionary[ $string ]->translated ) ) {
                $translated[ $i ] = $dictionary[ $string ]->translated;
            } else {
                $new_strings[ $i ] = $string;
            }
        }

        // Register unknown strings so the batch will translate them later.
        // Dedupe: a string that appears N times on one page must only be inserted
        // once. Also check against ANY existing row (not just NOT_TRANSLATED) to
        // avoid re-inserting strings that were already registered or translated.
        if ( ! empty( $new_strings ) ) {
            $unique_originals = array_values( array_unique( $new_strings ) );
            $existing         = $query->get_string_ids( $unique_originals, $lang_code );
            $update_entries   = [];
            foreach ( $unique_originals as $string ) {
                if ( ! isset( $existing[ $string ] ) ) {
                    $update_entries[] = [
                        'id'          => null,
                        'original'    => $string,
                        'translated'  => '',
                        'status'      => Transleti_Query::NOT_TRANSLATED,
                        'original_id' => null,
                    ];
                }
            }
            if ( ! empty( $update_entries ) ) {
                $query->insert_or_update_translations( $update_entries, $lang_code );
            }
        }

        // Premium home translation (via the gateway): capture the
        // home's source strings once per content change. The worker throttles
        // (hash-gated) and submits/writes in the background — render never blocks.
        if ( function_exists( 'is_front_page' ) && is_front_page() ) {
            $premium = Transleti_Core::get_instance()->get_component( 'premium_worker' );
            if ( $premium ) {
                $premium->capture_home_strings( array_values( $strings ) );
            }
        }

        return $translated;
    }

    /**
     * Fail-open grace decision for the render-side <title> gate. Returns true =
     * hold (serve 503), false = give up and serve the page anyway. Keyed by the
     * title string so it is independent of the URL that surfaced it; the
     * transient TTL exceeds the grace window so the first-seen timestamp lives
     * through it.
     */
    private function title_gate_hold( string $title, string $lang_code ): bool {
        $tkey  = 'transleti_title_pending_' . md5( $lang_code . '|' . $title );
        $since = (int) get_transient( $tkey );
        if ( $since === 0 ) {
            set_transient( $tkey, time(), self::TITLE_GATE_GRACE + 600 );
            return true;
        }
        return ( time() - $since ) <= self::TITLE_GATE_GRACE;
    }

    /**
     * Parse HTML string into DOMDocument.
     */
    /**
     * Tipos de <script> cuyo contenido es HTML guardado, no codigo.
     *
     * El navegador NO ejecuta un script con uno de estos tipos: lo trata como
     * un trozo de texto que algun JavaScript recogera mas tarde para pintarlo
     * en la pagina. Por eso su contenido si se puede traducir, mientras que el
     * de un script de verdad no se toca jamas.
     */
    private const TIPOS_PLANTILLA = [
        'text/template',
        'text/x-template',
        'text/html',
        'text/ng-template',
        'text/x-handlebars-template',
    ];

    /**
     * Traduce el HTML que vive dentro de las plantillas <script>.
     *
     * Muchos plugins guardan ahi trozos enteros de interfaz y los inyectan
     * despues con JavaScript: el aviso de cookies es el caso tipico, y se
     * quedaba en el idioma original porque el analizador de la pagina trata
     * todo lo que hay dentro de un <script> como un unico bloque de texto
     * opaco y nuestro recorrido lo excluye a proposito.
     *
     * Se hace sobre el HTML en bruto, ANTES de analizar la pagina, porque
     * despues ya no hay forma de distinguir el marcado del contenido.
     */
    private function translate_script_templates( string $html ): string {
        if ( stripos( $html, '<script' ) === false ) {
            return $html;
        }

        $tipos = implode( '|', array_map( 'preg_quote', self::TIPOS_PLANTILLA ) );

        $resultado = preg_replace_callback(
            '#(<script\b[^>]*\btype\s*=\s*["\'](?:' . $tipos . ')["\'][^>]*>)(.*?)(</script>)#is',
            function ( $m ) {
                // Sin etiquetas dentro no hay nada que traducir por esta via;
                // podria ser JSON u otra cosa que no conviene tocar.
                if ( trim( $m[2] ) === '' || strpos( $m[2], '<' ) === false ) {
                    return $m[0];
                }

                $traducido = $this->translate_html_fragment( $m[2] );

                return $m[1] . ( $traducido !== null ? $traducido : $m[2] ) . $m[3];
            },
            $html
        );

        // Si la expresion regular se atraganta (plantillas enormes), se
        // devuelve la pagina intacta en lugar de servirla rota.
        return is_string( $resultado ) ? $resultado : $html;
    }

    /**
     * Traduce un trozo suelto de HTML y lo devuelve como estaba, sin envoltorio.
     *
     * @return string|null Null si no hay nada que traducir o algo falla.
     */
    private function translate_html_fragment( string $fragmento ): ?string {
        global $transleti_current_language;

        $dom = $this->parse_html( '<!DOCTYPE html><html><body>' . $fragmento . '</body></html>' );
        if ( ! $dom ) {
            return null;
        }

        $xpath        = new DOMXPath( $dom );
        $translatable = [];
        $nodes_map    = [];

        $this->register_protected_texts( $xpath );
        $this->extract_text_nodes( $xpath, $translatable, $nodes_map );
        $this->extract_attribute_nodes( $xpath, $translatable, $nodes_map );

        if ( empty( $translatable ) ) {
            return null;
        }

        $traducciones = $this->process_strings( $translatable, $transleti_current_language );

        foreach ( $nodes_map as $i => $info ) {
            if ( ! isset( $traducciones[ $i ] ) || $traducciones[ $i ] === '' ) {
                continue;
            }

            if ( 'text' === $info['type'] ) {
                // Se sustituye solo el texto recortado, para no perder los
                // espacios y saltos de linea que lo rodean.
                $info['node']->nodeValue = str_replace(
                    trim( $info['node']->nodeValue ),
                    $traducciones[ $i ],
                    $info['node']->nodeValue
                );
            } elseif ( 'attribute' === $info['type'] ) {
                $info['node']->setAttribute( $info['attr'], $traducciones[ $i ] );
            }
        }

        // Devolver SOLO lo de dentro del cuerpo: el envoltorio era solo para
        // poder analizarlo.
        $cuerpo = $dom->getElementsByTagName( 'body' )->item( 0 );
        if ( ! $cuerpo ) {
            return null;
        }

        $salida = '';
        foreach ( $cuerpo->childNodes as $hijo ) {
            $salida .= $dom->saveHTML( $hijo );
        }

        return $salida !== '' ? $salida : null;
    }

    private function parse_html( string $html ): ?DOMDocument {
        if ( strlen( $html ) < 10 ) {
            return null;
        }

        $dom = new DOMDocument();

        // Suppress warnings for malformed HTML
        $prev = libxml_use_internal_errors( true );

        // Wrap in proper encoding declaration
        $wrapped = '<?xml encoding="UTF-8">' . $html;
        $dom->loadHTML( $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING );

        // Remove the xml declaration node
        foreach ( $dom->childNodes as $item ) {
            if ( $item->nodeType === XML_PI_NODE ) {
                $dom->removeChild( $item );
                break;
            }
        }

        libxml_clear_errors();
        libxml_use_internal_errors( $prev );

        return $dom;
    }

    /**
     * Save DOMDocument back to HTML string.
     */
    private function save_html( DOMDocument $dom ): string {
        $html = $dom->saveHTML();

        // DOMDocument's saveHTML encodes every non-ASCII character (· → &middot;,
        // é → &eacute;, …) as a named HTML entity everywhere in the document —
        // including inside <style> and <script> blocks, where the browser does
        // NOT decode HTML entities. WordPress's separator block ships
        // `content:"···"` in its inline CSS; after our DOM round-trip that
        // becomes `content:"&middot;&middot;&middot;"`, which CSS renders as
        // literal text (and with letter-spacing:2em, splits into "& m i d d o t ;").
        // Decode entities back to UTF-8 inside script/style blocks only.
        $html = preg_replace_callback(
            '#(<(?:style|script)\b[^>]*>)(.*?)(</(?:style|script)>)#is',
            static function ( array $m ): string {
                return $m[1] . html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . $m[3];
            },
            $html
        );

        return $html;
    }

    /**
     * Extract the translatable source strings from a rendered HTML page.
     *
     * Read-only counterpart of the buffer pipeline: same parser, same three
     * extractors, same is_translatable_string() filter — but it translates
     * nothing and touches no DOM. Connector mode (WPML / TranslatePress) uses it
     * to capture the home page for premium translation, where there is no output
     * buffer of our own to capture from. Sharing the extractors is the point:
     * the captured set must match Standalone's exactly, and a second
     * implementation would drift.
     *
     * @param string $html Rendered page HTML.
     * @return string[] Unique source strings.
     */
    public function extract_source_strings( string $html ): array {
        if ( '' === trim( $html ) ) {
            return [];
        }

        $dom = $this->parse_html( $html );
        if ( $dom === null ) {
            return [];
        }

        $xpath = new DOMXPath( $dom );

        // Drop <link> elements before extracting. Their `title` attribute is head
        // chrome that no visitor ever reads — "Site » Feed", "oEmbed (JSON)",
        // "RSD" — and the attribute extractor would otherwise pick it up. In the
        // live buffer that only wastes a dictionary row; here every captured
        // string is a paid premium translation, so it must not be captured at all.
        $links = $xpath->query( '//link' );
        if ( $links !== false ) {
            foreach ( iterator_to_array( $links ) as $link ) {
                if ( $link->parentNode ) {
                    $link->parentNode->removeChild( $link );
                }
            }
        }

        $translatable = [];
        $nodes_map    = [];

        // Lo marcado como intraducible se APUNTA antes de nada. Excluirlo de esta
        // pagina no basta: la meta description se arma aparte y sin etiquetas, asi
        // que el texto protegido viaja dentro de una frase que si hay que
        // traducir. Recordandolo, la lista de «no traducir» lo respeta alli
        // tambien. Ver Transleti_Batch_Translator::remember_protected_texts().
        $this->register_protected_texts( $xpath );

        $this->extract_text_nodes( $xpath, $translatable, $nodes_map );
        $this->extract_attribute_nodes( $xpath, $translatable, $nodes_map );
        $this->extract_page_title( $xpath, $translatable, $nodes_map );

        return array_values( array_unique( $translatable ) );
    }

    /**
     * Apunta los textos que la pagina marco como intraducibles.
     *
     * Se recoge el texto del elemento marcado y tambien su `alt` y su `title`:
     * los tres acaban en sitios donde la marca ya no viaja —la meta description,
     * el `og:description`, un `title` compuesto— y ahi la unica forma de
     * respetarla es reconocer el texto.
     */
    private function register_protected_texts( DOMXPath $xpath ): void {
        $marcados = $xpath->query( Transleti_Batch_Translator::marked_elements_xpath() );

        if ( ! $marcados || $marcados->length === 0 ) {
            return;
        }

        $textos = [];

        foreach ( $marcados as $nodo ) {
            // Solo el texto de elementos HOJA. Un envoltorio marcado no contiene
            // un identificador, contiene un bloque entero: el conmutador de
            // idioma del propio plugin va marcado, y sin esta regla su contenido
            // —«🇪🇸 Español ▾ 🇺🇸 English…»— acababa en la lista de «no traducir»
            // como si fuera un codigo. Lo que se busca aqui es la hoja: el span
            // que envuelve el numero de licencia y nada mas.
            if ( ! $this->tiene_hijos_elemento( $nodo ) ) {
                $textos[] = $nodo->textContent;
            }

            if ( $nodo instanceof DOMElement ) {
                foreach ( [ 'alt', 'title' ] as $attr ) {
                    if ( $nodo->hasAttribute( $attr ) ) {
                        $textos[] = $nodo->getAttribute( $attr );
                    }
                }

                // Un `<span translate="no"><img alt="…"></span>`: la marca esta en
                // el padre y el texto util, en el atributo del hijo.
                foreach ( $nodo->getElementsByTagName( '*' ) as $hijo ) {
                    foreach ( [ 'alt', 'title' ] as $attr ) {
                        if ( $hijo->hasAttribute( $attr ) ) {
                            $textos[] = $hijo->getAttribute( $attr );
                        }
                    }
                }
            }
        }

        Transleti_Batch_Translator::remember_protected_texts( $textos );
    }

    /**
     * ¿Cuelga algun elemento de este nodo?
     */
    private function tiene_hijos_elemento( $nodo ): bool {
        if ( ! $nodo instanceof DOMElement ) {
            return false;
        }

        foreach ( $nodo->childNodes as $hijo ) {
            if ( $hijo instanceof DOMElement ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract translatable text nodes from the DOM.
     */
    private function extract_text_nodes( DOMXPath $xpath, array &$translatable, array &$nodes_map ): void {
        // Get all text nodes, excluding those inside script/style/textarea/code/pre
        $text_nodes = $xpath->query(
            '//text()[normalize-space(.) != ""]' .
            '[not(ancestor::script)]' .
            '[not(ancestor::style)]' .
            '[not(ancestor::textarea)]' .
            '[not(ancestor::code)]' .
            '[not(ancestor::pre)]' .
            '[not(ancestor::transleti-gettext)]' .
            // Never capture the logged-in admin bar: its labels ("Dashboard",
            // "Plugins", "Edit Post", "Howdy"...) are WP chrome, not site content,
            // and would pollute the dictionary + inflate per-language totals.
            '[not(ancestor::*[@id="wpadminbar"])]' .
            // `translate="no"`, `class="notranslate"` y `data-no-translation`.
            // Ver Transleti_Batch_Translator::no_translate_xpath().
            Transleti_Batch_Translator::no_translate_xpath()
        );

        if ( $text_nodes === false ) {
            return;
        }

        foreach ( $text_nodes as $node ) {
            $text = trim( $node->nodeValue );

            if ( $this->is_translatable_string( $text ) ) {
                $i = count( $translatable );
                $translatable[ $i ] = $text;
                $nodes_map[ $i ]    = [ 'node' => $node, 'type' => 'text' ];
            }
        }
    }

    /**
     * Extract translatable attributes from DOM elements.
     */
    private function extract_attribute_nodes( DOMXPath $xpath, array &$translatable, array &$nodes_map ): void {
        $attr_queries = [
            [ 'query' => '//*[@alt]',         'attr' => 'alt' ],
            [ 'query' => '//*[@title]',       'attr' => 'title' ],
            [ 'query' => '//input[@placeholder]',  'attr' => 'placeholder' ],
            [ 'query' => '//textarea[@placeholder]', 'attr' => 'placeholder' ],
            [ 'query' => '//input[@value][@type="submit"]', 'attr' => 'value' ],
            [ 'query' => '//input[@value][@type="button"]', 'attr' => 'value' ],
            [ 'query' => '//meta[@name="description"]', 'attr' => 'content' ],
            [ 'query' => '//meta[@property="og:title"]', 'attr' => 'content' ],
            [ 'query' => '//meta[@property="og:description"]', 'attr' => 'content' ],
            [ 'query' => '//meta[@property="og:site_name"]', 'attr' => 'content' ],
            [ 'query' => '//meta[@name="twitter:title"]', 'attr' => 'content' ],
            [ 'query' => '//meta[@name="twitter:description"]', 'attr' => 'content' ],
        ];

        foreach ( $attr_queries as $aq ) {
            // Los mismos marcadores que en los nodos de texto. Aqui se pregunta
            // por `ancestor-or-self`: el `alt` o el `title` viven EN el elemento
            // marcado, no en un hijo suyo, asi que mirar solo a los ancestros lo
            // dejaria pasar.
            $nodes = $xpath->query( $aq['query'] . Transleti_Batch_Translator::no_translate_xpath( true ) );
            if ( $nodes === false ) {
                continue;
            }

            foreach ( $nodes as $node ) {

                $value = trim( $node->getAttribute( $aq['attr'] ) );

                // Skip attribute values that still contain gettext wrapper remnants
                // (raw or escaped). They'll be cleaned up by the post-DOM gettext pass.
                if ( strpos( $value, 'transleti-gettext' ) !== false ) {
                    continue;
                }

                if ( $this->is_translatable_string( $value ) ) {
                    $i = count( $translatable );
                    $translatable[ $i ] = $value;
                    $nodes_map[ $i ]    = [ 'node' => $node, 'type' => 'attribute', 'attr' => $aq['attr'] ];
                }
            }
        }
    }

    /**
     * Force <html lang> to the current language. Themes print this via
     * language_attributes() during wp_head; if the language context wasn't
     * active then, it stays the site default (e.g. "en-US") on translated
     * pages. The buffer always has the right language, so fix it here.
     */
    private function fix_document_language( DOMDocument $dom ): void {
        global $transleti_current_language;
        if ( empty( $transleti_current_language ) ) {
            return;
        }
        $html = $dom->getElementsByTagName( 'html' )->item( 0 );
        if ( ! $html instanceof DOMElement ) {
            return;
        }
        // WP locale "es_ES" -> BCP-47 "es-ES".
        $html->setAttribute( 'lang', str_replace( '_', '-', $transleti_current_language ) );
    }

    /**
     * Back-fill an empty/missing <title> on a translated page. Some SEO plugins
     * (e.g. RankMath) emit an empty <title> when the language context isn't
     * active at wp_head time, leaving bots a blank title even though the body
     * is translated. Rebuild it here: prefer the already-translated og:title,
     * then derive from the queried object (singular post, blog posts page,
     * taxonomy/post-type archive), and as a last resort use the site name so a
     * translated page is never left with an empty <title>.
     */
    private function backfill_empty_title( DOMDocument $dom, DOMXPath $xpath, string $lang_code ): void {
        $head = $dom->getElementsByTagName( 'head' )->item( 0 );
        if ( ! $head instanceof DOMElement ) {
            return;
        }

        $title_nodes = $head->getElementsByTagName( 'title' );
        $title_node  = $title_nodes->length > 0 ? $title_nodes->item( 0 ) : null;

        // A non-empty title was already handled by the dictionary replacement.
        if ( $title_node && trim( $title_node->nodeValue ) !== '' ) {
            return;
        }

        // 1. Prefer the already-translated og:title (matches the SEO plugin's
        //    intended title format and is already in the target language).
        $full     = '';
        $og       = $xpath->query( '//meta[@property="og:title"]/@content' );
        $og_title = ( $og && $og->length > 0 ) ? trim( $og->item( 0 )->nodeValue ) : '';
        if ( $og_title !== '' ) {
            $full = $og_title;
        }

        // 2. Otherwise derive a source title from the queried object — covering
        //    singular posts, the blog posts page, and taxonomy / post-type
        //    archives — then translate it via the dictionary.
        if ( $full === '' ) {
            $source = '';
            if ( is_singular() ) {
                $obj    = get_queried_object();
                $source = ( $obj instanceof WP_Post ) ? $obj->post_title : '';
            } elseif ( is_home() ) {
                $pfp    = (int) get_option( 'page_for_posts' );
                $source = $pfp ? (string) get_the_title( $pfp ) : '';
            } elseif ( is_category() || is_tag() || is_tax() ) {
                $obj    = get_queried_object();
                $source = ( $obj instanceof WP_Term ) ? $obj->name : '';
            } elseif ( is_post_type_archive() ) {
                $source = (string) post_type_archive_title( '', false );
            }

            if ( $source !== '' ) {
                $source           = wp_specialchars_decode( $source, ENT_QUOTES );
                $res              = $this->process_strings( [ $source ], $lang_code );
                $translated_title = ( isset( $res[0] ) && $res[0] !== '' ) ? $res[0] : $source;
                $site_name        = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
                $full             = $site_name !== '' ? $translated_title . ' - ' . $site_name : $translated_title;
            }
        }

        // 3. Last resort: never leave a translated page with an empty <title>.
        //    The site name alone still beats a blank title for SEO and bots.
        if ( $full === '' ) {
            $full = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        }

        if ( $full === '' ) {
            return;
        }

        if ( ! $title_node ) {
            $title_node = $dom->createElement( 'title' );
            $head->appendChild( $title_node );
        }
        while ( $title_node->firstChild ) {
            $title_node->removeChild( $title_node->firstChild );
        }
        $title_node->appendChild( $dom->createTextNode( $full ) );
    }

    /**
     * Extract the page title.
     */
    private function extract_page_title( DOMXPath $xpath, array &$translatable, array &$nodes_map ): void {
        $title_nodes = $xpath->query( '//title' );
        if ( $title_nodes === false || $title_nodes->length === 0 ) {
            return;
        }

        $title_node = $title_nodes->item( 0 );
        $text       = trim( $title_node->nodeValue );

        if ( $this->is_translatable_string( $text ) ) {
            $i = count( $translatable );
            $translatable[ $i ] = $text;
            $nodes_map[ $i ]    = [ 'node' => $title_node, 'type' => 'title' ];
        }
    }

    /**
     * Force language prefix on all internal links.
     */
    private function force_language_to_links( DOMDocument $dom, DOMXPath $xpath ): void {
        global $transleti_current_language;

        $url_converter = $this->get_url_converter();
        $abs_home      = $url_converter->get_abs_home();

        // Process <a href>
        $links = $xpath->query( '//a[@href]' );
        if ( $links !== false ) {
            foreach ( $links as $link ) {
                $href = $link->getAttribute( 'href' );
                if ( empty( $href ) || $href === '#' || strpos( $href, 'javascript:' ) === 0 || strpos( $href, 'mailto:' ) === 0 || strpos( $href, 'tel:' ) === 0 ) {
                    continue;
                }

                // Skip external links
                if ( $url_converter->is_external_link( $href ) ) {
                    continue;
                }

                // Skip file URLs
                if ( $url_converter->url_is_file( $href ) ) {
                    continue;
                }

                // Skip admin links
                if ( strpos( $href, '/wp-admin' ) !== false || strpos( $href, '/wp-login' ) !== false ) {
                    continue;
                }

                // Skip language switcher links: each already points at its own
                // language, and the default language's has no prefix to detect.
                if ( $link->hasAttribute( 'data-transleti-lang' ) ) {
                    continue;
                }

                // Skip if already has language prefix
                $lang_in_url = $url_converter->get_lang_from_url_string( $href );
                if ( $lang_in_url !== null ) {
                    continue;
                }

                // Add language prefix
                $new_href = $url_converter->get_url_for_language( $transleti_current_language, $href );
                $link->setAttribute( 'href', $new_href );
            }
        }

        // Process <form action>
        $forms = $xpath->query( '//form[@action]' );
        if ( $forms !== false ) {
            foreach ( $forms as $form ) {
                $action = $form->getAttribute( 'action' );
                if ( empty( $action ) || $url_converter->is_external_link( $action ) ) {
                    continue;
                }

                // Forms that post to a real file — admin-post.php, wp-login.php,
                // wp-comments-post.php — must keep their address: under the
                // language prefix the file does not exist and the submission
                // fails. Links already skipped these; forms did not. The hidden
                // language field below still tells the handler which language
                // the visitor was on.
                $action_path = (string) wp_parse_url( $action, PHP_URL_PATH );
                $is_php_file = '' !== $action_path && 'php' === strtolower( pathinfo( $action_path, PATHINFO_EXTENSION ) );
                $is_system   = strpos( $action, '/wp-admin' ) !== false || strpos( $action, '/wp-login' ) !== false;

                $lang_in_url = $url_converter->get_lang_from_url_string( $action );
                if ( $lang_in_url === null && ! $is_php_file && ! $is_system && ! $url_converter->url_is_file( $action ) ) {
                    $form->setAttribute( 'action', $url_converter->get_url_for_language( $transleti_current_language, $action ) );
                }

                // Add hidden input with language
                $hidden = $dom->createElement( 'input' );
                $hidden->setAttribute( 'type', 'hidden' );
                $hidden->setAttribute( 'name', 'transleti-form-language' );
                $hidden->setAttribute( 'value', $url_converter->get_url_slug( $transleti_current_language ) );
                $form->appendChild( $hidden );
            }
        }
    }

    /**
     * Check if a string should be translated.
     */
    private function is_translatable_string( string $text ): bool {
        if ( empty( $text ) || strlen( $text ) < 2 ) {
            return false;
        }

        // Reject our own wrappers in any form (raw, escaped, or LT-corrupted
        // `<` → `■`). Without this, extracted wrapper HTML gets sent to LT,
        // LT mangles the tag, and the corruption is stored in the dictionary.
        if ( strpos( $text, 'transleti-gettext' ) !== false ) {
            return false;
        }

        // Skip pure numbers
        if ( is_numeric( $text ) ) {
            return false;
        }

        // A bare date has nothing to translate, changes every day — so it mints a
        // new dictionary row daily instead of reusing one — and the engines mangle
        // it (a Japanese date came back as a different day, a Chinese one with
        // "New York" spliced in). See Transleti_Batch_Translator::is_only_a_date().
        if ( Transleti_Batch_Translator::is_only_a_date( $text ) ) {
            return false;
        }

        // Skip percentages
        if ( preg_match( '/^\d+%$/', $text ) ) {
            return false;
        }

        // Skip URLs
        if ( filter_var( $text, FILTER_VALIDATE_URL ) !== false ) {
            return false;
        }

        // Skip content that looks like code/JSON
        if ( preg_match( '/^[\{\[\(]/', $text ) && preg_match( '/[\}\]\)]$/', $text ) ) {
            return false;
        }

        // Must contain at least one letter
        if ( ! preg_match( '/[a-zA-Z\x{00C0}-\x{024F}\x{0400}-\x{04FF}\x{0600}-\x{06FF}\x{3000}-\x{9FFF}\x{AC00}-\x{D7AF}]/u', $text ) ) {
            return false;
        }

        // Reject text written in a script foreign to the source language. On a
        // translated page the buffer can contain text a theme/plugin emitted
        // natively in the current locale; capturing it as a source "original"
        // pollutes the dictionary and gets amplified to every language.
        if ( ! Transleti_Batch_Translator::text_matches_source_script( $text ) ) {
            return false;
        }

        return true;
    }

    /**
     * Quick check if a value looks like displayable text.
     */
    private function looks_like_text( string $value ): bool {
        return preg_match( '/[a-zA-Z]/', $value ) === 1 && strlen( $value ) > 1;
    }

    /**
     * Check if a string looks like a URL.
     */
    private function is_url( string $string ): bool {
        return filter_var( $string, FILTER_VALIDATE_URL ) !== false;
    }

    /**
     * Translate a single string via the DB (no MT fallback).
     */
    private function translate_string( string $text ): ?string {
        global $transleti_current_language;
        $query = $this->get_query();
        $dict  = $query->get_existing_translations( [ $text ], $transleti_current_language );
        return $dict[ $text ]->translated ?? null;
    }

    /**
     * Check if we're inside the translation editor frame.
     */
    private function is_editor_frame(): bool {
        // Read-only mode flag for the editor iframe; capability + nonce are
        // enforced by Transleti_Translation_Editor::maybe_load_editor() before this
        // is reached.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if ( ! isset( $_REQUEST['transleti-edit'] ) ) {
            return false;
        }
        return sanitize_text_field( wp_unslash( $_REQUEST['transleti-edit'] ) ) === 'true';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    /**
     * Get the node group classification for an attribute.
     */
    private function get_node_group( string $attr ): string {
        return match ( $attr ) {
            'alt'         => 'images',
            'content'     => 'meta',
            'placeholder' => 'input',
            'value'       => 'input',
            default       => 'text',
        };
    }

    /**
     * Get PHP memory limit in bytes.
     */
    private function get_memory_limit_bytes(): int {
        $limit = ini_get( 'memory_limit' );
        if ( $limit === '-1' ) {
            return 0; // unlimited
        }
        $value = (int) $limit;
        $unit  = strtolower( substr( $limit, -1 ) );
        return match ( $unit ) {
            'g' => $value * 1024 * 1024 * 1024,
            'm' => $value * 1024 * 1024,
            'k' => $value * 1024,
            default => $value,
        };
    }

    private function get_query(): Transleti_Query {
        if ( ! $this->query ) {
            $this->query = Transleti_Core::get_instance()->get_component( 'query' );
        }
        return $this->query;
    }

    private function get_mt(): Transleti_Machine_Translator {
        if ( ! $this->mt ) {
            $this->mt = Transleti_Core::get_instance()->get_component( 'machine_translator' );
        }
        return $this->mt;
    }

    private function get_url_converter(): Transleti_Url_Converter {
        if ( ! $this->url_converter ) {
            $this->url_converter = Transleti_Core::get_instance()->get_component( 'url_converter' );
        }
        return $this->url_converter;
    }
}
