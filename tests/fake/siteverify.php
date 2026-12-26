<?php
// Stand-in for siteverify, used only by integration.py. Cloudflare's test keys
// never return an action and always report example.com, so the action and
// hostname checks need an answer the test can choose:
//   token "<hostname>|<action>"  ->  success with exactly these values
header('Content-Type: application/json');
$parts = explode('|', (string) ($_POST['response'] ?? ''), 2);
$body = array('success' => true, 'error-codes' => array(), 'hostname' => $parts[0]);
if (($parts[1] ?? '') !== '') {
    $body['action'] = $parts[1];
}
echo json_encode($body);
