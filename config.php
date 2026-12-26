<?php

declare(strict_types=1);

/**
 * Konfiguration des Turnstile-Plugins.
 *
 * Alle Schutzbereiche sind einzeln schaltbar. Default für Login-Bereiche ist
 * AUS — sie werden erst nach erfolgreichem Smoke-Test aktiviert (Aussperr-Schutz).
 */

require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.forms.php';

class TurnstileConfig extends PluginConfig
{
    /**
     * Übersetzungs-Helfer. osTicket lädt Plugin-Sprachdateien nicht
     * automatisch; wir bleiben bewusst bei Klartext-Deutsch.
     */
    public function getOptions()
    {
        return array(

            'sec_keys' => new SectionBreakField(array(
                'label' => 'Cloudflare Keys',
                'hint'  => 'Aus dem Cloudflare-Dashboard: Turnstile > Widget anlegen. '
                         . 'Der Secret Key wird ausschließlich serverseitig verwendet.',
            )),

            'cf_site_key' => new TextboxField(array(
                'label'         => 'Site Key',
                'required'      => true,
                'hint'          => 'Oeffentlich, landet im HTML.',
                'configuration' => array(
                    'size'         => 60,
                    'length'       => 80,
                    'autocomplete' => 'off',
                ),
            )),

            'cf_secret_key' => new TextboxField(array(
                'label'         => 'Secret Key',
                'required'      => true,
                'widget'        => 'PasswordWidget',
                'hint'          => 'Geheim. Wird nie im HTML, nie im Log und nie in einer '
                                 . 'Fehlermeldung ausgegeben.',
                'configuration' => array(
                    'size'   => 60,
                    'length' => 80,
                ),
            )),

            'cf_hostname' => new TextboxField(array(
                'label'         => 'Erwarteter Hostname (Pflicht bei aktivem Schutz)',
                'required'      => false,
                // Not 'required': with all areas off, or with test keys, the
                // configuration has to stay savable. pre_save() decides.
                'hint'          => 'z. B. support.example.com — das Feld "hostname" der '
                                 . 'siteverify-Antwort muss übereinstimmen. Zeigen mehrere '
                                 . 'Hostnames auf diese Instanz, alle durch Komma getrennt '
                                 . 'eintragen.',
                'configuration' => array(
                    'size'         => 60,
                    'length'       => 255,
                    'autocomplete' => 'off',
                ),
            )),

            'sec_scope' => new SectionBreakField(array(
                'label' => 'Schutzbereiche',
                'hint'  => 'Jeder Bereich einzeln schaltbar. Reihenfolge der Aktivierung: '
                         . 'erst Ticketformular, dann Registrierung, dann Client-Login, '
                         . 'zuletzt Staff-Login.',
            )),

            'protect_ticket' => new BooleanField(array(
                'label'         => 'Gast-Ticketformular',
                'default'       => true,
                'configuration' => array(
                    'desc' => 'Erzwingt die Prüfung, sobald das Feld "Cloudflare Turnstile" '
                            . 'im Formular-Builder einem Formular zugeordnet ist. '
                            . 'Aus = Feld wird gerendert, aber nicht erzwungen (Break-Glass).',
                ),
            )),

            'protect_client_register' => new BooleanField(array(
                'label'         => 'Client-Registrierung',
                'default'       => false,
                'configuration' => array(
                    'desc' => 'Schützt account.php (Registrierung). Nutzt denselben '
                            . 'Formular-Builder-Mechanismus über das User-Formular.',
                ),
            )),

            'protect_client_login' => new BooleanField(array(
                'label'         => 'Client-Login',
                'default'       => false,
                'configuration' => array(
                    'desc' => 'Schützt login.php. Widget wird per Output-Buffer in das '
                            . 'Formular injiziert, Prüfung läuft vor der Authentifizierung.',
                ),
            )),

            'protect_staff_login' => new BooleanField(array(
                'label'         => 'Staff-Login (Vorsicht)',
                'default'       => false,
                'configuration' => array(
                    'desc' => 'Schützt scp/login.php. ACHTUNG: Bei Fail-Mode "closed" und '
                            . 'einer Cloudflare-Störung sperrt das ALLE Agenten aus. '
                            . 'Erst aktivieren, wenn der dokumentierte Kill-Switch getestet ist.',
                ),
            )),

            'protect_pwreset' => new BooleanField(array(
                'label'         => 'Passwort vergessen (Client + Staff)',
                'default'       => true,
                'configuration' => array(
                    'desc' => 'Schützt pwreset.php und scp/pwreset.php. Ohne Schutz lassen '
                            . 'sich dort beliebig viele Reset-Mails auslösen und Benutzernamen '
                            . 'durchprobieren. Gilt nach dem Update auf 1.2.0 sofort, auch '
                            . 'ohne erneutes Speichern.',
                ),
            )),

            'sec_behaviour' => new SectionBreakField(array(
                'label' => 'Verhalten',
            )),

            'fail_mode' => new ChoiceField(array(
                'label'   => 'Verhalten bei nicht erreichbarem Cloudflare',
                'default' => 'closed',
                'choices' => array(
                    'closed' => 'Fail closed — Absenden wird blockiert (sicher)',
                    'open'   => 'Fail open — Absenden wird durchgelassen (verfügbar)',
                ),
                'hint'    => 'Betrifft ausschließlich Netzwerk-/Timeout-Fehler gegenüber '
                           . 'Cloudflare, NICHT ungültige oder fehlende Tokens. '
                           . 'Die werden immer abgelehnt.',
            )),

            'timeout' => new ChoiceField(array(
                'label'   => 'Timeout siteverify',
                'default' => '5',
                'choices' => array(
                    '3'  => '3 Sekunden',
                    '5'  => '5 Sekunden',
                    '10' => '10 Sekunden',
                ),
                'hint'    => 'Gesamt-Timeout. Connect-Timeout ist die Hälfte davon.',
            )),

            'theme' => new ChoiceField(array(
                'label'   => 'Widget-Theme',
                'default' => 'auto',
                'choices' => array(
                    'auto'  => 'Automatisch',
                    'light' => 'Hell',
                    'dark'  => 'Dunkel',
                ),
            )),

            'size' => new ChoiceField(array(
                'label'   => 'Widget-Größe',
                'default' => 'normal',
                'choices' => array(
                    'normal'   => 'Normal',
                    'flexible' => 'Flexibel (volle Breite)',
                    'compact'  => 'Kompakt',
                ),
            )),

            'log_failures' => new BooleanField(array(
                'label'         => 'Fehlversuche protokollieren',
                'default'       => true,
                'configuration' => array(
                    'desc' => 'Schreibt Fehlercode, Bereich und IP nach error_log(). '
                            . 'Niemals Secret Key, niemals das vollständige Token.',
                ),
            )),
        );
    }

    /**
     * Wird vor dem Speichern der Config aufgerufen.
     * Fängt die Konstellationen ab, die sonst erst im Produktivbetrieb auffallen.
     *
     * WICHTIG — osTicket wertet $errors als reinen Abbruch-Kanal aus
     * (include/class.plugin.php:127):
     *
     *     && $this->pre_save($clean, $errors)
     *     && count($errors) === 0
     *
     * JEDER Eintrag in $errors verhindert das Speichern, auch ein rein
     * informativer. Warnungen gehen deshalb über osTicket::setWarning() und
     * niemals über $errors. Sonst lässt sich die Config nicht speichern
     * und das Plugin meldet anschliessend "nicht konfiguriert".
     */
    public function pre_save(&$config, &$errors)
    {
        if (!function_exists('curl_init')) {
            $errors['err'] = 'Die PHP-Extension cURL fehlt. Ohne sie kann das Token '
                           . 'nicht serverseitig geprüft werden. Installation: php-curl.';
            return false;
        }

        $site   = isset($config['cf_site_key']) ? trim((string) $config['cf_site_key']) : '';
        $secret = isset($config['cf_secret_key']) ? trim((string) $config['cf_secret_key']) : '';

        if ($site === '' || $secret === '') {
            $errors['err'] = 'Site Key und Secret Key sind beide erforderlich.';
            return false;
        }

        // Fail-Fast statt still-unsicherer Default: ohne Keys darf kein
        // Schutzbereich aktiv sein.
        $anyProtection = !empty($config['protect_ticket'])
            || !empty($config['protect_client_register'])
            || !empty($config['protect_client_login'])
            || !empty($config['protect_staff_login'])
            || !empty($config['protect_pwreset']);

        $warnings = array();

        if (!$anyProtection) {
            $warnings[] = 'Kein Schutzbereich aktiv — das Plugin tut aktuell nichts.';
        }

        if (!empty($config['protect_staff_login']) && ($config['fail_mode'] ?? 'closed') === 'closed') {
            $warnings[] = 'Staff-Login ist geschützt und Fail-Mode ist "closed". '
                        . 'Eine Cloudflare-Störung sperrt damit alle Agenten aus. '
                        . 'Kill-Switch bereithalten (siehe docs/INSTALL.md, Abschnitt 8: '
                        . 'https://github.com/studio-prisma/osticket-plugin-turnstile'
                        . '/blob/main/docs/INSTALL.md).';
        }

        $testing = TurnstileVerifier::isTestSecret($secret);
        if ($testing && $anyProtection) {
            $warnings[] = 'Cloudflare-Testschlüssel eingetragen: Die Prüfung schützt nicht. '
                        . 'Vor dem Livegang durch echte Schlüssel ersetzen.';
        }

        $hosts = TurnstileVerifier::parseHostnames($config['cf_hostname'] ?? '');
        foreach ($hosts as $host) {
            if (!preg_match('/^[a-z0-9.-]+\z/', $host)) {
                $errors['err'] = 'Erwarteter Hostname enthält ungültige Zeichen. '
                               . 'Nur Buchstaben, Ziffern, Punkt und Bindestrich, '
                               . 'mehrere Hostnames durch Komma getrennt.';
                return false;
            }
        }

        $current = TurnstileSettings::requestHost();

        if ($hosts) {
            $config['cf_hostname'] = implode(',', $hosts);

            // A typo here rejects every token, so name the address in use.
            if ($current !== '' && !in_array($current, $hosts, true)
                && !TurnstileVerifier::isInternalHost($current)
            ) {
                $warnings[] = 'Der erwartete Hostname enthält nicht die Adresse, unter der '
                            . 'diese Seite gerade geöffnet ist (' . $current . '). '
                            . 'Formulare auf dieser Adresse werden abgelehnt.';
            }
        } elseif ($anyProtection && !$testing) {
            // Ohne Hostname prüft siteverify nur, dass das Token echt ist —
            // nicht, dass es zu dieser Seite gehört.
            $example = TurnstileSettings::helpdeskHost() ?: ($current ?: 'support.example.com');
            $errors['err'] = 'Der erwartete Hostname fehlt. Er ist Pflicht, sobald ein '
                           . 'Schutzbereich aktiv ist, zum Beispiel: ' . $example;
            return false;
        }

        self::warn($warnings);

        return true;
    }

    /**
     * Zuletzt erzeugte Warnungen. Nur für Tests — die Zustellung an die
     * Admin-Oberfläche läuft über $ost und ist ohne osTicket nicht prüfbar.
     *
     * @var string[]
     */
    public static $lastWarnings = array();

    /**
     * Reicht Warnungen an die Admin-Oberfläche durch.
     *
     * Bewusst NICHT über $errors — siehe pre_save(). osTicket::setWarning()
     * überschreibt sich selbst, deshalb wird zu einem Text zusammengefasst.
     *
     * @param string[] $warnings
     */
    private static function warn(array $warnings)
    {
        self::$lastWarnings = $warnings;

        if (!$warnings) {
            return;
        }

        global $ost;

        if (isset($ost) && method_exists($ost, 'setWarning')) {
            $ost->setWarning(implode(' | ', $warnings));
        }
    }
}
