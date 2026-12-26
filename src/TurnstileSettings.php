<?php

declare(strict_types=1);

/**
 * Aufgelöste Plugin-Konfiguration, zentral erreichbar.
 *
 * osTicket instanziiert FormField-Klassen ohne Zugriff auf die Plugin-Instanz.
 * Statt die Keys als lose static-Properties über mehrere Klassen zu verteilen
 * (so macht es das Referenz-Plugin, und es bricht bei mehreren Instanzen),
 * gibt es genau einen Ort. Das Plugin setzt ihn einmal in bootstrap().
 */
final class TurnstileSettings
{
    /**
     * Skripte, auf denen ein Formularfeld-Widget überhaupt rendern kann —
     * und der Bereich, den sie bedienen.
     *
     * Alles andere kann prinzipbedingt kein Token mitliefern: api/cron.php
     * (Mail-Abruf), api/http.php (JSON-API), ajax.php, scp/*, CLI. Dort darf
     * nicht erzwungen werden. Siehe SECURITY.md, "Out of Scope": Mail-Eingang
     * und JSON-API sind ausdrücklich nicht Aufgabe dieses Plugins.
     */
    const ENFORCE_SCRIPTS = array(
        'open.php'    => 'ticket',
        'account.php' => 'register',
    );

    /**
     * Widget action per area. Rendered as data-action and compared with the
     * `action` field of the siteverify response, so a token solved for one
     * form is not valid on another. Single source for both sides.
     */
    const ACTIONS = array(
        'ticket'   => 'ticket',
        'register' => 'register',
        'login'    => 'client-login',
        'staff'    => 'staff-login',
        'pwreset'  => 'password-reset',
    );

    /** @var array|null */
    private static $data = null;

    /** @var bool Kill-Switch: Erzwingung aus, Feldtyp bleibt registriert. */
    private static $killed = false;

    public static function load(array $values)
    {
        self::$killed = false;
        self::$data = array(
            'site_key'     => trim((string) ($values['cf_site_key'] ?? '')),
            'secret_key'   => trim((string) ($values['cf_secret_key'] ?? '')),
            'hostname'     => strtolower(trim((string) ($values['cf_hostname'] ?? ''))),
            'fail_mode'    => ($values['fail_mode'] ?? 'closed') === 'open' ? 'open' : 'closed',
            'timeout'      => (int) ($values['timeout'] ?? 5),
            'theme'        => (string) ($values['theme'] ?? 'auto'),
            'size'         => (string) ($values['size'] ?? 'normal'),
            'log'          => !empty($values['log_failures']),
            'areas'        => array(
                'ticket'   => !empty($values['protect_ticket']),
                'register' => !empty($values['protect_client_register']),
                'login'    => !empty($values['protect_client_login']),
                'staff'    => !empty($values['protect_staff_login']),
                // Neu in 1.2.0. Fehlt der Wert (Installation von vor 1.2.0,
                // Config noch nicht neu gespeichert), gilt der Schutz als an:
                // das Update schliesst die Lücke ohne Admin-Klick.
                'pwreset'  => self::flag($values, 'protect_pwreset', true),
            ),
        );
    }

    /**
     * Boolescher Config-Wert mit Vorgabe für einen fehlenden Schlüssel.
     * Ein gespeichertes false/0/'' bleibt aus, nur null/fehlend nimmt die Vorgabe.
     */
    private static function flag(array $values, $key, $default)
    {
        if (!array_key_exists($key, $values) || $values[$key] === null) {
            return (bool) $default;
        }

        return !empty($values[$key]);
    }

    public static function isLoaded()
    {
        return self::$data !== null;
    }

    public static function get($key, $default = null)
    {
        if (self::$data === null) {
            return $default;
        }

        return array_key_exists($key, self::$data) ? self::$data[$key] : $default;
    }

    /** Ist der Schutz für einen Bereich aktiv? */
    public static function protects($area)
    {
        if (self::$data === null) {
            return false;
        }

        return !empty(self::$data['areas'][$area]);
    }

    /** Options-Array für TurnstileVerifier::verify(). */
    public static function verifierOptions($area)
    {
        $hostname = (string) self::get('hostname', '');

        return array(
            'secret'    => self::get('secret_key', ''),
            'timeout'   => self::get('timeout', 5),
            'hostname'  => $hostname,
            // Only needed (and only looked up) while no hostname is configured.
            'helpdesk_host' => $hostname === '' ? self::helpdeskHost() : '',
            'request_host'  => $hostname === '' ? self::requestHost() : '',
            'action'    => self::actionForArea($area),
            'fail_mode' => self::get('fail_mode', 'closed'),
            'log'       => self::get('log', true),
            'area'      => $area,
        );
    }

    /** Widget action of an area, '' for an unknown one. */
    public static function actionForArea($area)
    {
        return isset(self::ACTIONS[$area]) ? self::ACTIONS[$area] : '';
    }

    /**
     * Action for a form-builder widget rendered by $scriptName.
     *
     * Not the same question as areaForScript(): osTicket loads the ticket form
     * through ajax.php once a help topic is chosen, but the visitor submits it
     * to open.php. Without an action on that fragment every ticket would be
     * rejected. So everything except the registration page counts as ticket
     * form; where nothing is enforced, the value has no effect.
     */
    public static function actionForRender($scriptName)
    {
        $area = self::areaForScript($scriptName);

        return self::actionForArea($area !== '' ? $area : 'ticket');
    }

    /**
     * Host of the helpdesk URL from the osTicket settings, '' if unknown.
     *
     * The login gate runs inside osTicket::start(), before main.inc.php sets
     * $cfg. In that case the core config is read directly.
     */
    public static function helpdeskHost()
    {
        global $cfg;

        try {
            $config = $cfg;
            if (!is_object($config) || !method_exists($config, 'getUrl')) {
                if (!class_exists('OsticketConfig', false)) {
                    return '';
                }
                $config = new OsticketConfig();
            }
            $url = trim((string) $config->getUrl());
        } catch (Throwable $t) {
            return '';
        }

        if ($url === '') {
            return '';
        }
        if (strpos($url, '//') === false) {
            $url = '//' . $url;
        }

        return TurnstileVerifier::normalizeHost((string) parse_url($url, PHP_URL_HOST));
    }

    /** Host the visitor addressed, '' if missing or malformed. */
    public static function requestHost()
    {
        return TurnstileVerifier::normalizeHost(
            isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : ''
        );
    }

    /**
     * Legt die Erzwingung still, ohne den Feldtyp abzumelden.
     *
     * Ein bootstrap(), das vor FormField::addFieldTypes() aussteigt, macht den
     * Typ 'turnstile' unauflösbar. Jede Formular-Instanziierung stirbt dann in
     * FormField::getImpl() ("Class name must be a valid object or a string") —
     * Agenten-UI, Kundenportal und Mail-Import gleichermaßen. Der Kill-Switch
     * darf also nur die Prüfung abschalten, nie die Registrierung.
     */
    public static function kill()
    {
        self::$killed = true;
    }

    public static function isKilled()
    {
        return self::$killed;
    }

    /**
     * Reine Entscheidung aus einem Skriptpfad: Welcher Bereich wird hier
     * bedient, und darf hier überhaupt erzwungen werden?
     *
     * Public und ohne $_SERVER-Zugriff, damit sie sich wie
     * TurnstileLoginGate::needsBuffer() ohne Webserver testen lässt.
     *
     * @return string '' (nicht erzwingbar) | 'ticket' | 'register'
     */
    public static function areaForScript($scriptName)
    {
        $script = str_replace('\\', '/', (string) $scriptName);

        if ($script === '') {
            return '';
        }

        $base = basename($script);

        return isset(self::ENFORCE_SCRIPTS[$base])
            ? self::ENFORCE_SCRIPTS[$base]
            : '';
    }

    /**
     * Schutzbereich des laufenden Requests.
     * Wird von Formularfeldern genutzt, die selbst nicht wissen, wo sie stehen.
     *
     * '' bedeutet: hier kann kein Widget rendern, also wird auch nicht geprüft.
     */
    public static function currentArea()
    {
        return self::areaForScript(
            isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : ''
        );
    }
}
