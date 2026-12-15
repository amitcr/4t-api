<?php

declare(strict_types=1);

namespace App\Services\Http;

/**
 * GraphQLFailureLog
 *
 * Writes a readable log entry for every Scoring Engine (GraphQL) request made by
 * the API (report worker, crons, ScoringEngine proxy routes) that did not work:
 * timeout, connection failure, HTTP error, empty or invalid response, GraphQL
 * errors, empty result, or a success that took longer than 10 seconds.
 * Requests that worked are not logged.
 *
 * Files: {WordPress root}/logs/graphql/graphql-failures-YYYY-MM-DD.log (UTC day,
 * kept 30 days), the same folder and format as Plugin 1's
 * MyTemperament_GraphQL_Failure_Log, so one day's file holds both sides.
 * GRAPHQL_FAILURE_LOG_DIR in .env overrides the folder. Keep the core of the two
 * copies in step.
 *
 * API keys, Bearer tokens, passwords and tokens are masked. Email addresses are
 * partly masked. Logging never throws.
 */
class GraphQLFailureLog
{
    /** A request that works but takes longer than this is logged as SLOW. */
    const SLOW_THRESHOLD_MS = 10000;

    /** Log files older than this are deleted. */
    const RETENTION_DAYS = 30;

    /** Longest request body / response body kept in one entry. */
    const MAX_REQUEST_BODY  = 65536;
    const MAX_RESPONSE_BODY = 20480;

    const LINE = '====================================================================================================';

    /** @var array<string, string> What the API is doing right now (job, command). Set by the queue worker. */
    private static array $context = [];

    /**
     * Sets what the API is working on (e.g. the queue job), shown as "Context".
     *
     * @param array<string, string|int> $context label => value; [] clears it.
     */
    public static function setContext(array $context): void
    {
        self::$context = [];
        foreach ($context as $label => $value) {
            if ($value !== null && $value !== '') {
                self::$context[(string) $label] = (string) $value;
            }
        }
    }

    /** "Source" line for API entries. */
    public static function source(): string
    {
        $env     = getenv('APP_ENV') ?: 'unknown';
        $staging = function_exists('get_settings_option') ? (bool) get_settings_option('mytemp_settings.staging_mode') : false;
        return 'API (APP_ENV: ' . $env . ', scoring: ' . ($staging ? 'staging' : 'production') . ')';
    }

    /** What the API was doing: queue job / CLI command / HTTP route. */
    public static function context(): array
    {
        $context = self::$context;
        if (PHP_SAPI === 'cli') {
            if (!isset($context['Run by'])) {
                $argv = $_SERVER['argv'] ?? [];
                $context['Run by'] = 'CLI ' . implode(' ', array_map('strval', array_slice((array) $argv, 0, 3)));
            }
        } elseif (!empty($_SERVER['REQUEST_URI'])) {
            // Path only: the query string can carry tokens.
            $context['HTTP'] = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . strtok((string) $_SERVER['REQUEST_URI'], '?');

            // Who sent it. Behind Cloudflare, REMOTE_ADDR can be the proxy's address.
            $client = [
                'IP'         => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '',
                'User-Agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            ];
            foreach ($client as $label => $value) {
                // Caller-supplied: one line, limited length.
                $value = substr((string) preg_replace('/[^\x20-\x7E]+/', ' ', (string) $value), 0, 300);
                $context[$label] = trim($value) !== '' ? trim($value) : '(none)';
            }
        }
        return $context;
    }

    /** "Class::method ← Class::method" of the code that called graphql(). */
    public static function callerFromTrace(array $trace): string
    {
        $parts = [];
        foreach ($trace as $frame) {
            $function = $frame['function'] ?? '';
            if (in_array($function, ['graphql', 'callerFromTrace', '{closure}'], true)) {
                continue;
            }
            $class   = $frame['class'] ?? '';
            $parts[] = ($class !== '' ? $class . '::' : '') . $function;
            if (count($parts) >= 2) {
                break;
            }
        }
        return $parts ? implode('  ←  ', $parts) : 'unknown';
    }

    // ── Shared core (same logic as the API's GraphQLFailureLog) ─────────────

    /**
     * Checks an entry and writes it when the request did not work.
     *
     * @return array|null The verdict that was logged, or null when the request worked.
     */
    public static function record( array $entry ): ?array {
        try {
            $verdict = self::inspect( $entry );
            if ( null === $verdict ) {
                return null;
            }
            self::write( self::format( $entry, $verdict ) );
            return $verdict;
        } catch ( \Throwable $e ) {
            self::fallback( 'GraphQL failure log: ' . $e->getMessage() );
            return null;
        }
    }

    /**
     * Decides whether a request failed.
     *
     * @return array|null [ 'status' => FAILED|SLOW, 'type' => label, 'reason' => one line, 'explain' => plain words ], or null if it worked.
     */
    public static function inspect( array $entry ): ?array {
        $timeout_s = (float) ( $entry['timeout_s'] ?? 30 );

        if ( ! empty( $entry['not_configured'] ) ) {
            return self::verdict( 'FAILED', 'NOT CONFIGURED', 'No GraphQL endpoint URL is set', 'The request was not sent: the Scoring Engine endpoint is blank or invalid in the plugin settings.' );
        }

        $errno = (int) ( $entry['transport_errno'] ?? 0 );
        if ( 0 !== $errno || '' !== (string) ( $entry['transport_error'] ?? '' ) ) {
            return self::transport_verdict( $errno, (string) ( $entry['transport_error'] ?? '' ), $entry, $timeout_s );
        }

        $http_code = (int) ( $entry['http_code'] ?? 0 );
        $body      = (string) ( $entry['response_body'] ?? '' );
        $decoded   = '' !== trim( $body ) ? json_decode( $body ) : null;

        if ( $http_code < 200 || $http_code >= 300 ) {
            $text   = self::status_text( $http_code );
            $reason = 'HTTP ' . $http_code . ( $text ? ' ' . $text : '' );
            $first  = self::first_graphql_error( $decoded );
            if ( $first ) {
                $reason .= ' — ' . $first;
            } elseif ( '' === trim( $body ) ) {
                $reason .= ' (empty body)';
            }
            return self::verdict( 'FAILED', 'HTTP ERROR', $reason, self::http_explain( $http_code ) );
        }

        if ( '' === trim( $body ) ) {
            return self::verdict( 'FAILED', 'EMPTY RESPONSE', 'HTTP ' . $http_code . ' with an empty body', 'The server answered but sent nothing back. The caller gets no data.' );
        }

        if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
            return self::verdict( 'FAILED', 'INVALID JSON', 'HTTP ' . $http_code . ', body is not JSON (' . json_last_error_msg() . ')', 'The server answered with something that is not JSON, often an HTML error page from a proxy or load balancer. See the response body below.' );
        }

        if ( is_object( $decoded ) && isset( $decoded->errors ) && is_array( $decoded->errors ) && count( $decoded->errors ) ) {
            $reason = self::first_graphql_error( $decoded );
            $more   = count( $decoded->errors ) - 1;
            if ( $more > 0 ) {
                $reason .= '  (+' . $more . ' more)';
            }
            return self::verdict( 'FAILED', 'GRAPHQL ERROR', $reason, 'The server received the request but the GraphQL operation returned errors.' );
        }

        if ( ! is_object( $decoded ) || ! isset( $decoded->data ) || ! is_object( $decoded->data ) ) {
            return self::verdict( 'FAILED', 'NO DATA', 'HTTP ' . $http_code . ' but the response has no "data" object', 'The response is JSON but has neither data nor errors. The caller gets nothing back.' );
        }

        $fields = get_object_vars( $decoded->data );
        if ( empty( $fields ) ) {
            return self::verdict( 'FAILED', 'EMPTY RESULT', 'HTTP ' . $http_code . ', "data" is empty', 'The operation returned an empty data object.' );
        }
        foreach ( $fields as $name => $value ) {
            if ( null === $value ) {
                return self::verdict( 'FAILED', 'EMPTY RESULT', 'data.' . $name . ' is null', 'The operation ran but returned null. This can be a real "not found", or the server failed to return the record.' );
            }
        }

        $total_ms = self::total_ms( $entry );
        if ( $total_ms > self::SLOW_THRESHOLD_MS ) {
            return self::verdict( 'SLOW', 'SLOW RESPONSE', 'Worked, but took ' . self::seconds( $total_ms ) . ' (limit for this log: ' . self::seconds( self::SLOW_THRESHOLD_MS ) . ')', 'The request succeeded, but slowly enough that a participant may have given up or retried.' );
        }

        return null;
    }

    /** Builds the readable block for one entry. */
    public static function format( array $entry, array $verdict ): string {
        $query     = (string) ( $entry['query'] ?? '' );
        $timeout_s = (float) ( $entry['timeout_s'] ?? 30 );
        $info      = is_array( $entry['curl_info'] ?? null ) ? $entry['curl_info'] : array();
        $out       = array();

        $out[] = self::LINE;
        $out[] = '[' . self::now() . ' UTC] ' . str_pad( $verdict['status'], 7 ) . ' ' . $verdict['type'] . ' — ' . self::mask_text( $verdict['reason'] );
        $out[] = self::LINE;
        $out[] = self::row( 'Why', $verdict['explain'] );
        $out[] = self::row( 'Operation', self::operation( $query ) );
        $out[] = self::row( 'Caller', (string) ( $entry['caller'] ?? '' ) ?: 'unknown' );
        $out[] = self::row( 'Source', (string) ( $entry['source'] ?? '' ) );
        $out[] = self::row( 'URL', ( $entry['method'] ?? 'POST' ) . ' ' . ( (string) ( $entry['url'] ?? '' ) ?: '(none)' ) );
        $out[] = self::row( 'Timing', self::timing_line( $entry, $info, $timeout_s ) );

        $net = array();
        if ( ! empty( $info['primary_ip'] ) ) {
            $net[] = $info['primary_ip'] . ( ! empty( $info['primary_port'] ) ? ':' . $info['primary_port'] : '' );
        }
        $resp_headers = is_array( $entry['response_headers'] ?? null ) ? $entry['response_headers'] : array();
        foreach ( array( 'cf-ray', 'x-amzn-requestid', 'x-amzn-trace-id', 'x-request-id', 'server' ) as $h ) {
            $value = self::header_value( $resp_headers, $h );
            if ( null !== $value && '' !== $value ) {
                $net[] = $h . ': ' . $value;
            }
        }
        if ( $net ) {
            $out[] = self::row( 'Server', implode( '   ', $net ) );
        }

        $context = is_array( $entry['context'] ?? null ) ? $entry['context'] : array();
        if ( $context ) {
            $pairs = array();
            foreach ( $context as $label => $value ) {
                $pairs[] = $label . ' ' . $value;
            }
            $out[] = self::row( 'Context', implode( ' | ', $pairs ) );
        }

        $errno = (int) ( $entry['transport_errno'] ?? 0 );
        if ( 0 !== $errno || '' !== (string) ( $entry['transport_error'] ?? '' ) ) {
            $out[] = self::row( 'Error', ( $errno > 0 ? 'cURL ' . $errno . ': ' : '' ) . (string) ( $entry['transport_error'] ?? '' ) );
        }

        $out[] = '';
        $out[] = '--- Request headers ---   (API key, Bearer token and cookies masked)';
        $req_headers = is_array( $entry['request_headers'] ?? null ) ? $entry['request_headers'] : array();
        if ( $req_headers ) {
            foreach ( self::mask_headers( $req_headers ) as $name => $value ) {
                $out[] = $name . ': ' . $value;
            }
        } else {
            $out[] = '(none)';
        }

        $out[] = '';
        $out[] = '--- Request query ---   (passwords and tokens [REDACTED], emails partly masked)';
        $out[] = '' !== trim( $query ) ? rtrim( self::mask_text( self::dedent( $query ) ) ) : '(empty)';

        $out[] = '';
        $out[] = '--- Request variables ---';
        $variables = $entry['variables'] ?? array();
        $out[] = ( empty( $variables ) ) ? '(none)' : self::pretty( self::mask_value( $variables ) );

        $out[] = '';
        $body  = (string) ( $entry['body'] ?? '' );
        $out[] = '--- Request body (exact JSON sent, ' . strlen( $body ) . ' bytes, masked) ---';
        $out[] = '' !== $body ? self::cut( self::mask_json_body( $body ), self::MAX_REQUEST_BODY ) : '(empty)';

        $out[] = '';
        $http_code = (int) ( $entry['http_code'] ?? 0 );
        if ( null === ( $entry['response_body'] ?? null ) && 0 === $http_code ) {
            $out[] = '--- Response: none (the request did not get an answer) ---';
        } else {
            $resp_body = (string) ( $entry['response_body'] ?? '' );
            $out[]     = '--- Response: HTTP ' . $http_code . ( self::status_text( $http_code ) ? ' ' . self::status_text( $http_code ) : '' ) . ', ' . strlen( $resp_body ) . ' bytes ---';
            if ( $resp_headers ) {
                foreach ( self::mask_headers( $resp_headers ) as $name => $value ) {
                    $out[] = $name . ': ' . $value;
                }
                $out[] = '';
            }
            if ( '' === trim( $resp_body ) ) {
                $out[] = '(empty body)';
            } else {
                $decoded = json_decode( $resp_body );
                $out[]   = null !== $decoded || 'null' === trim( $resp_body )
                    ? self::cut( self::pretty( self::mask_value( $decoded ) ), self::MAX_RESPONSE_BODY )
                    : self::cut( self::mask_text( $resp_body ), self::MAX_RESPONSE_BODY );
            }
        }

        $out[] = '';
        $out[] = '';
        return implode( "\n", $out );
    }

    /** "mutation createParticipantSession" from the query text. */
    public static function operation( string $query ): string {
        $type = 'query';
        $name = '';
        if ( preg_match( '/^\s*(query|mutation|subscription)\b\s*([A-Za-z_]\w*)?/', $query, $m ) ) {
            $type = $m[1];
            $name = $m[2] ?? '';
        }
        $field = preg_match( '/\{\s*([A-Za-z_]\w*)/', $query, $f ) ? $f[1] : '';
        if ( '' === $field && '' === $name ) {
            return '(unknown)';
        }
        $label = $type . ' ' . ( '' !== $field ? $field : $name );
        if ( '' !== $name && '' !== $field && $name !== $field ) {
            $label .= '   (operation name: ' . $name . ')';
        }
        return $label;
    }

    // ── Masking ─────────────────────────────────────────────────────────────

    public static function is_sensitive_key( string $key ): bool {
        return (bool) preg_match( '/pass(word|wd)?$|password|token|secret|api[-_]?key|authorization|jwt|cookie/i', $key );
    }

    /** Shows only the last 4 characters: "****abcd (40 chars)". */
    public static function mask_secret( string $value ): string {
        $value = (string) $value;
        $len   = strlen( $value );
        if ( 0 === $len ) {
            return '(empty)';
        }
        if ( preg_match( '/^(Bearer|Basic)\s+(.+)$/i', $value, $m ) ) {
            return $m[1] . ' ' . self::mask_secret( $m[2] );
        }
        return $len <= 8 ? '[REDACTED]' : '****' . substr( $value, -4 ) . ' (' . $len . ' chars)';
    }

    public static function mask_headers( array $headers ): array {
        $out = array();
        foreach ( $headers as $name => $value ) {
            $value = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
            if ( preg_match( '/cookie/i', (string) $name ) ) {
                $out[ $name ] = '[REDACTED]';
            } elseif ( '' === $value ) {
                $out[ $name ] = '(empty)';
            } elseif ( self::is_sensitive_key( (string) $name ) ) {
                $out[ $name ] = self::mask_secret( $value );
            } else {
                $out[ $name ] = $value;
            }
        }
        return $out;
    }

    /** Masks values under sensitive keys and emails, in arrays/objects of any depth. */
    public static function mask_value( $value, string $key = '' ) {
        if ( '' !== $key && self::is_sensitive_key( $key ) && ( is_scalar( $value ) && '' !== (string) $value ) ) {
            return '[REDACTED]';
        }
        if ( is_object( $value ) ) {
            // Stays an object, so an empty one prints as {} and not [].
            $out = new \stdClass();
            foreach ( get_object_vars( $value ) as $k => $v ) {
                $out->$k = self::mask_value( $v, (string) $k );
            }
            return $out;
        }
        if ( is_array( $value ) ) {
            $out = array();
            foreach ( $value as $k => $v ) {
                $out[ $k ] = self::mask_value( $v, (string) $k );
            }
            return $out;
        }
        if ( is_string( $value ) ) {
            return self::mask_text( $value );
        }
        return $value;
    }

    /**
     * Masks secrets inside free text: GraphQL literals (password: "x"), JSON pairs
     * ("accessToken":"x"), JWTs, and email addresses.
     */
    public static function mask_text( string $text ): string {
        $text = preg_replace_callback(
            '/("?)([A-Za-z_][\w\-]*)\1(\s*:\s*)"((?:[^"\\\\]|\\\\.)*)"/',
            static function ( $m ) {
                return self::is_sensitive_key( $m[2] ) && '' !== $m[4]
                    ? $m[1] . $m[2] . $m[1] . $m[3] . '"[REDACTED]"'
                    : $m[0];
            },
            $text
        ) ?? $text;
        $text = preg_replace( '/eyJ[\w\-]+\.[\w\-]+\.[\w\-]+/', '[REDACTED JWT]', $text ) ?? $text;
        $text = preg_replace( '/\b([A-Za-z0-9._%+\-]{1,2})[A-Za-z0-9._%+\-]*@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})\b/', '$1***@$2', $text ) ?? $text;
        return $text;
    }

    /** Re-encodes the sent JSON body with secrets masked (falls back to text masking). */
    private static function mask_json_body( string $body ): string {
        $decoded = json_decode( $body );
        if ( is_object( $decoded ) || is_array( $decoded ) ) {
            $masked = self::mask_value( $decoded );
            $json   = json_encode( $masked, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
            if ( false !== $json ) {
                return $json;
            }
        }
        return self::mask_text( $body );
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private static function verdict( string $status, string $type, string $reason, string $explain ): array {
        return array( 'status' => $status, 'type' => $type, 'reason' => $reason, 'explain' => $explain );
    }

    private static function transport_verdict( int $errno, string $error, array $entry, float $timeout_s ): array {
        $info     = is_array( $entry['curl_info'] ?? null ) ? $entry['curl_info'] : array();
        $detail   = ( $errno > 0 ? 'cURL ' . $errno . ': ' : '' ) . $error;
        $is_timeout = 28 === $errno || preg_match( '/timed?\s*out/i', $error );

        if ( $is_timeout ) {
            $connected = ! empty( $info['connect_time'] ) && (float) $info['connect_time'] > 0;
            if ( $connected ) {
                $explain = 'Connected to the server, but no complete response arrived within ' . self::seconds( $timeout_s * 1000 ) . '. The Scoring Engine is slow or stuck on this operation.';
            } elseif ( $info ) {
                $explain = 'Could not even open a connection within ' . self::seconds( $timeout_s * 1000 ) . '. The server or the network path to it is not responding.';
            } else {
                $explain = 'No complete response arrived within ' . self::seconds( $timeout_s * 1000 ) . '.';
            }
            return self::verdict( 'FAILED', 'TIMEOUT', 'No response within ' . self::seconds( $timeout_s * 1000 ) . ' (' . $detail . ')', $explain );
        }

        $hints = array(
            6  => 'The host name could not be resolved (DNS).',
            7  => 'The connection was refused or the host is unreachable: the server is down, restarting, or blocking this site.',
            35 => 'The TLS/SSL handshake failed.',
            51 => 'The server\'s SSL certificate did not match the host name.',
            52 => 'The server closed the connection without sending any data (empty reply).',
            55 => 'Sending the request failed (connection dropped).',
            56 => 'The connection was reset while receiving the response.',
            58 => 'Problem with the local SSL client certificate.',
            60 => 'The server\'s SSL certificate could not be verified.',
        );
        $explain = $hints[ $errno ] ?? 'The request could not be completed at the network level, so no response was received.';
        return self::verdict( 'FAILED', 'CONNECTION FAILED', $detail, $explain );
    }

    private static function first_graphql_error( $decoded ): string {
        if ( ! is_object( $decoded ) || empty( $decoded->errors ) || ! is_array( $decoded->errors ) ) {
            return '';
        }
        $error   = $decoded->errors[0];
        $code    = is_object( $error ) && isset( $error->extensions->code ) ? (string) $error->extensions->code : '';
        $message = is_object( $error ) && isset( $error->message ) ? (string) $error->message : 'GraphQL error';
        $path    = is_object( $error ) && ! empty( $error->path ) && is_array( $error->path ) ? ' [path: ' . implode( '.', $error->path ) . ']' : '';
        return ( '' !== $code ? $code . ': ' : '' ) . $message . $path;
    }

    private static function http_explain( int $code ): string {
        if ( 401 === $code || 403 === $code ) {
            return 'The server rejected the credentials (App ID / API key or Bearer token).';
        }
        if ( 429 === $code ) {
            return 'The server is rate limiting this site.';
        }
        if ( 502 === $code || 503 === $code || 504 === $code ) {
            return 'A proxy or load balancer in front of the Scoring Engine could not get an answer from it (down, restarting, overloaded, or too slow).';
        }
        if ( $code >= 500 ) {
            return 'The Scoring Engine had an internal error.';
        }
        if ( $code >= 400 ) {
            return 'The server rejected the request as invalid.';
        }
        return 'The server answered with a status that is not a success.';
    }

    private static function status_text( int $code ): string {
        $texts = array(
            200 => 'OK', 204 => 'No Content', 301 => 'Moved Permanently', 302 => 'Found', 400 => 'Bad Request', 401 => 'Unauthorized',
            403 => 'Forbidden', 404 => 'Not Found', 405 => 'Method Not Allowed', 408 => 'Request Timeout', 409 => 'Conflict', 413 => 'Payload Too Large',
            422 => 'Unprocessable Entity', 429 => 'Too Many Requests', 500 => 'Internal Server Error', 501 => 'Not Implemented',
            502 => 'Bad Gateway', 503 => 'Service Unavailable', 504 => 'Gateway Timeout',
        );
        return $texts[ $code ] ?? '';
    }

    private static function total_ms( array $entry ): float {
        $info = is_array( $entry['curl_info'] ?? null ) ? $entry['curl_info'] : array();
        if ( ! empty( $info['total_time'] ) ) {
            return (float) $info['total_time'] * 1000;
        }
        return (float) ( $entry['elapsed_ms'] ?? 0 );
    }

    private static function timing_line( array $entry, array $info, float $timeout_s ): string {
        $parts = array( 'total ' . self::ms( self::total_ms( $entry ) ) );
        $steps = array(
            'dns'        => 'namelookup_time',
            'connect'    => 'connect_time',
            'tls'        => 'appconnect_time',
            'first byte' => 'starttransfer_time',
        );
        foreach ( $steps as $label => $key ) {
            if ( isset( $info[ $key ] ) && (float) $info[ $key ] > 0 ) {
                $parts[] = $label . ' ' . self::ms( (float) $info[ $key ] * 1000 );
            }
        }
        $line = implode( ' | ', $parts ) . '   (timeout ' . self::seconds( $timeout_s * 1000 ) . ')';
        if ( ! $info ) {
            $line .= '   [detailed timing not available]';
        }
        return $line;
    }

    private static function header_value( array $headers, string $name ): ?string {
        foreach ( $headers as $key => $value ) {
            if ( 0 === strcasecmp( (string) $key, $name ) ) {
                return is_array( $value ) ? implode( ', ', $value ) : (string) $value;
            }
        }
        return null;
    }

    private static function row( string $label, string $value ): string {
        return str_pad( $label, 11 ) . ': ' . $value;
    }

    private static function ms( float $ms ): string {
        return number_format( $ms, 0, '.', ',' ) . ' ms';
    }

    private static function seconds( float $ms ): string {
        return rtrim( rtrim( number_format( $ms / 1000, 1, '.', '' ), '0' ), '.' ) . ' s';
    }

    private static function now(): string {
        $time = microtime( true );
        return gmdate( 'Y-m-d H:i:s', (int) $time ) . sprintf( '.%03d', (int) ( ( $time - floor( $time ) ) * 1000 ) );
    }

    private static function pretty( $value ): string {
        $json = json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
        return false !== $json ? $json : var_export( $value, true );
    }

    /** Removes the common leading indentation of a heredoc-style query. */
    private static function dedent( string $text ): string {
        $lines  = explode( "\n", str_replace( "\r\n", "\n", trim( $text, "\r\n" ) ) );
        $indent = null;
        foreach ( $lines as $line ) {
            if ( '' === trim( $line ) ) {
                continue;
            }
            $len    = strlen( $line ) - strlen( ltrim( $line, " \t" ) );
            $indent = null === $indent ? $len : min( $indent, $len );
        }
        if ( ! $indent ) {
            return implode( "\n", $lines );
        }
        return implode( "\n", array_map( static fn( $l ) => substr( $l, min( $indent, strlen( $l ) - strlen( ltrim( $l, " \t" ) ) ) ), $lines ) );
    }

    private static function cut( string $text, int $max ): string {
        return strlen( $text ) > $max ? substr( $text, 0, $max ) . "\n... [cut: " . strlen( $text ) . ' bytes in total]' : $text;
    }

    // ── Writing ─────────────────────────────────────────────────────────────

    /** Folder for the log files: GRAPHQL_FAILURE_LOG_DIR, else {WP root}/logs/graphql, else api/logs/graphql. */
    public static function log_dir(): string
    {
        $override = getenv('GRAPHQL_FAILURE_LOG_DIR');
        if ($override) {
            return rtrim($override, '/\\');
        }
        $apiRoot = dirname(__DIR__, 3);
        $wpRoot  = dirname($apiRoot);
        if (file_exists($wpRoot . '/wp-config.php') || is_dir($wpRoot . '/logs')) {
            return $wpRoot . '/logs/graphql';
        }
        return $apiRoot . '/logs/graphql';
    }

    private static function write(string $text): void
    {
        $dir = self::log_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            self::fallback('GraphQL failure log: cannot create ' . $dir . ". Entry:\n" . $text);
            return;
        }
        self::protect_dir($dir);

        $file    = $dir . '/graphql-failures-' . gmdate('Y-m-d') . '.log';
        $newFile = !file_exists($file);
        if (@file_put_contents($file, $text, FILE_APPEND | LOCK_EX) === false) {
            self::fallback('GraphQL failure log: cannot write ' . $file . ". Entry:\n" . $text);
            return;
        }
        if ($newFile) {
            self::prune($dir);
        }
    }

    /** The WP logs folder is inside the web root: block direct access. */
    private static function protect_dir(string $dir): void
    {
        if (!file_exists($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "# Scoring Engine failure logs: not for the web.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n");
        }
        if (!file_exists($dir . '/index.php')) {
            @file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
    }

    private static function prune(string $dir): void
    {
        $cutoff = time() - self::RETENTION_DAYS * 86400;
        foreach ((array) glob($dir . '/graphql-failures-*.log') as $old) {
            if (is_string($old) && @filemtime($old) < $cutoff) {
                @unlink($old);
            }
        }
    }

    private static function fallback(string $message): void
    {
        \App\Core\Logger::error($message);
    }
}
