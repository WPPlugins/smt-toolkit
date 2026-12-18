<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Thin wrapper around the OpenAI HTTP API.
 * Handles both chat completions (intent parsing) and embeddings.
 */
class SMTTOOL_AI_Search_API {

    // Keep the configured provider/models and existing embedding-vector contract on supported WordPress versions.
    // phpcs:ignore PluginCheck.CodeAnalysis.AIProvider.DirectIntegration -- Optional, documented integration uses the merchant's OpenAI key; AI Client migration requires separate model/vector compatibility work.
    const BASE_URL = 'https://api.openai.com/v1';

    private string $api_key;

    public function __construct( string $api_key ) {
        $this->api_key = $api_key;
    }

    /* ------------------------------------------------------------------ */

    /**
     * Chat completion - used for intent parsing.
     *
     * @param array  $messages  OpenAI message array
     * @param string $model     defaults to gpt-4o-mini ("nano" tier)
     * @return array|WP_Error   full decoded response body
     */
    public function chat( array $messages, string $model = 'gpt-4o-mini' ): array|\WP_Error {
        return $this->post( '/chat/completions', [
            'model'       => $model,
            'messages'    => $messages,
            'temperature' => 0,
            'max_tokens'  => 400,
        ] );
    }

    /**
     * Create an embedding vector for a text string.
     *
     * @param string $text
     * @param string $model defaults to text-embedding-3-small (cheapest)
     * @return array|WP_Error  float[] embedding vector
     */
    public function embed( string $text, string $model = 'text-embedding-3-small' ): array|\WP_Error {
        // text-embedding-3 family caps at 8192 tokens. mb_substr(...,8000)
        // counts CHARS, not tokens, and Cyrillic averages ~3 tokens/char in
        // BPE → can exceed the budget. Approximate: cap chars based on whether
        // the text is mostly multibyte. 6000 bytes ~ safe for any script.
        $byte_len = strlen( $text );
        if ( $byte_len > 6000 ) {
            // Safe upper bound regardless of script.
            $text = mb_substr( $text, 0, (int) ( mb_strlen( $text ) * 6000 / max( 1, $byte_len ) ) );
        }
        $resp = $this->post( '/embeddings', [
            'model' => $model,
            'input' => $text,
        ] );
        if ( is_wp_error( $resp ) ) return $resp;
        $vec = $resp['data'][0]['embedding'] ?? null;
        if ( ! is_array( $vec ) ) {
            return new \WP_Error( 'embed_empty', 'Empty embedding response from OpenAI.' );
        }
        return $vec;
    }

    /* ------------------------------------------------------------------ */

    private function post( string $endpoint, array $body ): array|\WP_Error {
        if ( empty( $this->api_key ) ) {
            return new \WP_Error( 'no_api_key', __( 'OpenAI API key is not configured.', 'smt-toolkit' ) );
        }

        $response = wp_remote_post( self::BASE_URL . $endpoint, [
            'timeout' => 20,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type'  => 'application/json',
            ],
            'body' => wp_json_encode( $body ),
        ] );

        if ( is_wp_error( $response ) ) return $response;

        $code    = (int) wp_remote_retrieve_response_code( $response );
        $raw     = wp_remote_retrieve_body( $response );
        $decoded = json_decode( $raw, true );

        if ( $code !== 200 ) {
            // Guard: $decoded may be null when the response body is not valid JSON.
            $msg = ( is_array( $decoded ) ? ( $decoded['error']['message'] ?? '' ) : '' )
                ?: "OpenAI HTTP {$code}";
            return new \WP_Error( 'openai_http_' . $code, $msg );
        }

        return $decoded;
    }
}
