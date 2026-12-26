<?php

declare(strict_types=1);

/**
 * Serverseitige Validierung eines Turnstile-Tokens gegen die siteverify-API.
 *
 * Eigenschaften laut Cloudflare-Doku (Stand 2026-05-05):
 *  - Token ist maximal 2048 Zeichen lang
 *  - Token ist 300 Sekunden gültig
 *  - Token ist EINMALIG verwendbar; ein Replay liefert 'timeout-or-duplicate'
 *
 * Aus der Einmaligkeit folgt der Request-Cache: osTicket validiert ein
 * Formular innerhalb eines Requests mehrfach (Validierung + Speichern).
 * Ohne Cache scheitert der zweite Aufruf mit 'timeout-or-duplicate' und
 * das Formular wäre nie absendbar.
 *
 * Bewusst NICHT verwendet: idempotency_key. Ein deterministischer Key würde
 * Cloudflare dazu bringen, bei einem echten Replay über Request-Grenzen
 * hinweg das ursprüngliche Erfolgsergebnis zurückzugeben — also genau den
 * Replay-Schutz aushebeln, den wir haben wollen.
 *
 * @see https://developers.cloudflare.com/turnstile/get-started/server-side-validation/
 */
final class TurnstileVerifier
{
    /** Konstante Endpoint-URL. Wird nie aus Config oder Request gebaut. */
    const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    const MAX_TOKEN_LENGTH = 2048;

    /**
     * Cloudflare's official test secrets (pass, fail, already spent).
     *
     * siteverify answers them with the hostname "example.com" and without an
     * action, so neither can match. They accept only the public dummy token
     * and therefore protect nothing, with or without these checks.
     *
     * @see https://developers.cloudflare.com/turnstile/troubleshooting/testing/
     */
    const TEST_SECRETS = array(
        '1x0000000000000000000000000000000AA',
        '2x0000000000000000000000000000000AA',
        '3x0000000000000000000000000000000AA',
    );

    /** Ergebnis-Cache pro Request: sha256(token + erwartete Werte) => Ergebnis-Array. */
    private static $cache = array();

    /** Deckel gegen unbegrenztes Wachstum des Caches. */
    const CACHE_LIMIT = 32;

    /**
     * Prüft ein Token.
     *
     * @param mixed $token   Rohwert aus dem Request (nicht vertrauenswürdig).
     * @param array $options secret, timeout, hostname, helpdesk_host,
     *                       request_host, action, fail_mode, log, area
     *
     * @return array{ok:bool, reason:string, codes:array, message:string}
     *         reason: ok | missing | too_long | rejected | unreachable | misconfigured
     */
    public static function verify($token, array $options)
    {
        $secret   = isset($options['secret']) ? trim((string) $options['secret']) : '';
        $timeout  = isset($options['timeout']) ? (int) $options['timeout'] : 5;
        $failMode = isset($options['fail_mode']) ? (string) $options['fail_mode'] : 'closed';
        $doLog    = !empty($options['log']);
        $area     = isset($options['area']) ? (string) $options['area'] : 'unknown';

        // Fail-Fast: ohne Secret niemals stillschweigend durchlassen.
        if ($secret === '') {
            self::log($doLog, $area, 'misconfigured', 'secret key empty');
            return self::result(false, 'misconfigured',
                'Die Sicherheitsprüfung ist nicht vollständig konfiguriert. '
                . 'Bitte wenden Sie sich an den Betreiber.');
        }

        if (!is_string($token)) {
            $token = '';
        }
        $token = trim($token);

        if ($token === '') {
            return self::result(false, 'missing',
                'Bitte bestätigen Sie die Sicherheitsprüfung.');
        }

        // Längen-Cap vor jedem weiteren Verarbeiten: verhindert, dass ein
        // Riesen-Payload Speicher und einen Outbound-Request kostet.
        if (strlen($token) > self::MAX_TOKEN_LENGTH) {
            self::log($doLog, $area, 'too_long', 'length=' . strlen($token));
            return self::result(false, 'too_long',
                'Die Sicherheitsprüfung ist ungültig. Bitte laden Sie die Seite neu.');
        }

        // The expected values are part of the key: a token accepted for one
        // area must not be served from the cache for another one.
        $cacheKey = hash('sha256', $token . "\0" . ($options['action'] ?? '')
            . "\0" . ($options['hostname'] ?? ''));
        if (isset(self::$cache[$cacheKey])) {
            return self::$cache[$cacheKey];
        }

        $http = self::call($secret, $token, $timeout);

        if ($http['transport_error']) {
            // Netzwerk-/Timeout-Fehler: hier — und nur hier — greift der Fail-Mode.
            self::log($doLog, $area, 'unreachable', $http['error']);

            if ($failMode === 'open') {
                $res = self::result(true, 'unreachable', '');
                // Fail-open-Ergebnisse werden NICHT gecacht: der nächste
                // Request soll wieder einen echten Versuch machen.
                return $res;
            }

            return self::cache($cacheKey, self::result(false, 'unreachable',
                'Die Sicherheitsprüfung ist momentan nicht erreichbar. '
                . 'Bitte versuchen Sie es in einigen Minuten erneut.'));
        }

        $body = json_decode($http['body'], true);

        if (!is_array($body)) {
            self::log($doLog, $area, 'unreachable', 'unparseable response, http=' . $http['status']);
            if ($failMode === 'open') {
                return self::result(true, 'unreachable', '');
            }
            return self::cache($cacheKey, self::result(false, 'unreachable',
                'Die Sicherheitsprüfung konnte nicht abgeschlossen werden. '
                . 'Bitte versuchen Sie es erneut.'));
        }

        $codes = isset($body['error-codes']) && is_array($body['error-codes'])
            ? array_map('strval', $body['error-codes'])
            : array();

        if (empty($body['success'])) {
            self::log($doLog, $area, 'rejected', implode(',', $codes));
            return self::cache($cacheKey, self::result(false, 'rejected',
                self::userMessage($codes), $codes));
        }

        // Erfolg laut Cloudflare — jetzt die Zusatzprüfung: Ohne sie wäre ein
        // Token gültig, das für ein anderes Formular oder auf einer anderen
        // Domain desselben Widgets erzeugt wurde.
        $origin = self::checkOrigin($body, $options);
        if ($origin['reason'] !== '') {
            self::log($doLog, $area, $origin['reason'], $origin['detail']);
        }
        if (!$origin['ok']) {
            return self::cache($cacheKey, self::result(false, 'rejected',
                'Die Sicherheitsprüfung gehört nicht zu dieser Seite. '
                . 'Bitte laden Sie die Seite neu.'));
        }

        return self::cache($cacheKey, self::result(true, 'ok', ''));
    }

    /**
     * Was the token solved on this site and for this form?
     *
     * Pure decision on a successful siteverify response; public so it can be
     * tested without Cloudflare.
     *
     * Without a configured hostname (installations from before it became
     * mandatory) the token must come from the helpdesk URL or from the host the
     * visitor addressed. The second one keeps alias domains working. It is
     * taken from the request, so this fallback is only as strong as the web
     * server's virtual host setup; the configured hostname is not.
     *
     * One case is let through with a log line: the request host is an internal
     * name, i.e. a reverse proxy replaced the Host header. The public name is
     * unknown then, and rejecting would lock out real visitors.
     *
     * @param array $body    Decoded response with success = true.
     * @param array $options See verify().
     *
     * @return array{ok:bool, reason:string, detail:string}
     */
    public static function checkOrigin(array $body, array $options)
    {
        $testing = self::isTestSecret($options['secret'] ?? '');

        $action = (string) ($options['action'] ?? '');
        $got    = isset($body['action']) && is_string($body['action']) ? $body['action'] : '';
        if ($action !== '' && !$testing && $got !== $action) {
            return self::origin(false, 'action_mismatch', 'got=' . $got . ' expected=' . $action);
        }

        $got = isset($body['hostname']) && is_string($body['hostname'])
            ? self::normalizeHost($body['hostname'])
            : '';

        $configured = self::parseHostnames($options['hostname'] ?? '');
        if ($configured) {
            return in_array($got, $configured, true)
                ? self::origin(true)
                : self::origin(false, 'hostname_mismatch',
                    'got=' . $got . ' expected=' . implode(',', $configured));
        }

        if ($testing) {
            return self::origin(true);
        }

        $request = (string) ($options['request_host'] ?? '');
        $own     = array_values(array_unique(array_filter(
            array((string) ($options['helpdesk_host'] ?? ''), $request),
            'strlen'
        )));

        if (in_array($got, $own, true)) {
            return self::origin(true);
        }

        $detail = 'got=' . $got . ' own=' . implode(',', $own) . ' (no expected hostname configured)';

        if (!$own || ($request !== '' && self::isInternalHost($request))) {
            return self::origin(true, 'hostname_unverified', $detail);
        }

        return self::origin(false, 'hostname_mismatch', $detail);
    }

    private static function origin($ok, $reason = '', $detail = '')
    {
        return array('ok' => $ok, 'reason' => $reason, 'detail' => $detail);
    }

    public static function isTestSecret($secret)
    {
        return in_array(trim((string) $secret), self::TEST_SECRETS, true);
    }

    /**
     * Expected hostname setting to list: comma or whitespace separated.
     *
     * @return string[]
     */
    public static function parseHostnames($value)
    {
        $parts = preg_split('/[\s,]+/', strtolower((string) $value), -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique($parts ?: array()));
    }

    /**
     * Host without port and trailing dot, lowercase; '' if malformed.
     */
    public static function normalizeHost($value)
    {
        $host = strtolower(trim((string) $value));
        $host = rtrim((string) preg_replace('/:\d+\z/', '', $host), '.');

        return preg_match('/^(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])\z/', $host) ? $host : '';
    }

    /** A name that cannot be the public address of a site: IP, single label, private suffix. */
    public static function isInternalHost($host)
    {
        return strpos($host, '.') === false
            || $host[0] === '['
            || filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/\.(?:local|localhost|localdomain|internal|intranet|lan|home\.arpa)\z/', $host) === 1;
    }

    /**
     * Führt den HTTPS-POST aus. Kapselt cURL, damit der Aufrufer
     * Transport- von Fachfehlern trennen kann.
     *
     * @return array{transport_error:bool, error:string, status:int, body:string}
     */
    private static function call($secret, $token, $timeout)
    {
        $timeout = max(2, min(30, (int) $timeout));

        $payload = array(
            'secret'   => $secret,
            'response' => $token,
        );

        $ip = self::clientIp();
        if ($ip !== null) {
            $payload['remoteip'] = $ip;
        }

        $ch = curl_init();
        curl_setopt_array($ch, array(
            CURLOPT_URL            => self::ENDPOINT,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($payload, '', '&'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => max(1, (int) ceil($timeout / 2)),
            // TLS-Verifikation bleibt an. Niemals abschalten.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Keine Redirects: der Endpoint ist fix, ein Redirect wäre ein Angriffssignal.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => array(
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
                'Expect:',
            ),
            CURLOPT_USERAGENT      => 'osTicket-Turnstile/1.0',
        ));

        $body   = curl_exec($ch);
        $errNo  = curl_errno($ch);
        $errMsg = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errNo !== 0 || $body === false) {
            return array(
                'transport_error' => true,
                // curl_error enthält keine Secrets — Payload wird nicht mitgeloggt.
                'error'           => 'curl(' . $errNo . '): ' . $errMsg,
                'status'          => $status,
                'body'            => '',
            );
        }

        if ($status !== 200) {
            return array(
                'transport_error' => true,
                'error'           => 'http status ' . $status,
                'status'          => $status,
                'body'            => '',
            );
        }

        return array(
            'transport_error' => false,
            'error'           => '',
            'status'          => $status,
            'body'            => (string) $body,
        );
    }

    /**
     * Ermittelt die Client-IP für das optionale remoteip-Feld.
     *
     * Hinweis: Der Origin ist unter seiner IP direkt erreichbar, CF-Connecting-IP
     * ist damit fälschbar. Das ist hier hinnehmbar, weil remoteip bei siteverify
     * rein informativ ist und keine Entscheidung beeinflusst. Verlassen wir uns
     * an anderer Stelle auf die IP, muss sie gegen die Cloudflare-Ranges
     * geprüft werden.
     */
    private static function clientIp()
    {
        $candidates = array();

        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $candidates[] = $_SERVER['HTTP_CF_CONNECTING_IP'];
        }
        if (!empty($_SERVER['REMOTE_ADDR'])) {
            $candidates[] = $_SERVER['REMOTE_ADDR'];
        }

        foreach ($candidates as $candidate) {
            $candidate = trim((string) $candidate);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }

        return null;
    }

    private const MSG_EXPIRED = 'Die Sicherheitsprüfung ist abgelaufen. '
        . 'Bitte laden Sie die Seite neu und versuchen Sie es erneut.';
    private const MSG_MISSING = 'Bitte bestätigen Sie die Sicherheitsprüfung.';
    // Konfigurationsfehler auf unserer Seite — Detail nur ins Log.
    private const MSG_CONFIG = 'Die Sicherheitsprüfung ist nicht korrekt konfiguriert. '
        . 'Bitte wenden Sie sich an den Betreiber.';
    private const MSG_DEFAULT = 'Die Sicherheitsprüfung war nicht erfolgreich. Bitte versuchen Sie es erneut.';

    /** Cloudflare-Fehlercode => Meldung für den Endnutzer. */
    private const USER_MESSAGES = [
        'timeout-or-duplicate'   => self::MSG_EXPIRED,
        'invalid-input-response' => self::MSG_EXPIRED,
        'missing-input-response' => self::MSG_MISSING,
        'missing-input-secret'   => self::MSG_CONFIG,
        'invalid-input-secret'   => self::MSG_CONFIG,
        'bad-request'            => self::MSG_CONFIG,
    ];

    /**
     * Übersetzt Cloudflare-Fehlercodes in eine Meldung für den Endnutzer.
     * Der erste bekannte Code gewinnt. Interne Codes werden bewusst NICHT durchgereicht.
     */
    private static function userMessage(array $codes)
    {
        foreach ($codes as $code) {
            if (is_string($code) && isset(self::USER_MESSAGES[$code])) {
                return self::USER_MESSAGES[$code];
            }
        }

        return self::MSG_DEFAULT;
    }

    /**
     * Schreibt eine Zeile nach error_log().
     * Enthält niemals den Secret Key und niemals das vollständige Token.
     */
    private static function log($enabled, $area, $reason, $detail)
    {
        if (!$enabled) {
            return;
        }

        $ip = self::clientIp();

        error_log(sprintf(
            '[turnstile] area=%s reason=%s ip=%s detail=%s',
            preg_replace('/[^a-z0-9_.-]/i', '', (string) $area),
            preg_replace('/[^a-z0-9_.-]/i', '', (string) $reason),
            $ip !== null ? $ip : '-',
            preg_replace('/[^a-z0-9_,.:= ()-]/i', '', substr((string) $detail, 0, 200))
        ));
    }

    private static function result($ok, $reason, $message, array $codes = array())
    {
        return array(
            'ok'      => (bool) $ok,
            'reason'  => (string) $reason,
            'codes'   => $codes,
            'message' => (string) $message,
        );
    }

    private static function cache($key, array $result)
    {
        if (count(self::$cache) >= self::CACHE_LIMIT) {
            array_shift(self::$cache);
        }
        self::$cache[$key] = $result;

        return $result;
    }

    /** Nur für Tests. */
    public static function resetCache()
    {
        self::$cache = array();
    }
}
