<?php
// Ticket form with the form-builder field. Also included by ajax.php, because
// osTicket renders the same field there after a help topic was chosen.
define('INCLUDE_DIR', getenv('STUB_DIR'));
define('OSTICKET_VERSION', '1.18.4');
require_once getenv('PLUGIN_DIR') . '/class.TurnstilePlugin.php';

$pc = new TurnstileConfig();
$pc->set('cf_site_key',   '1x00000000000000000000AA');
$pc->set('cf_secret_key', getenv('CF_SECRET'));
$pc->set('cf_hostname',   (string) getenv('CF_HOSTNAME'));
$pc->set('protect_ticket', 1);
$pc->set('fail_mode', 'closed');
$pc->set('timeout', 5);
$pc->set('theme', 'auto'); $pc->set('size', 'normal'); $pc->set('log_failures', 0);
Plugin::$testConfig = $pc;

(new TurnstilePlugin())->bootstrap();

$field = new TurnstileFormField();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $field->validateEntry($_POST['cf-turnstile-response'] ?? '');
    echo $field->errors() ? 'MARKER-TICKET-REJECTED' : 'MARKER-TICKET-CREATED';
    exit;
}
(new TurnstileFieldWidget($field))->render();
