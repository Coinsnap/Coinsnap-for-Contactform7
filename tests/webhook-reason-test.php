<?php
// Runs inside WordPress with Contact Form 7 and this plugin active: wp eval-file tests/webhook-reason-test.php
// When the payment server refuses a form's webhook, its status and reason must reach the log and wp-admin
// (plain text, short): "Webhook URL must be a valid HTTPS URL.", "... is not reachable", or the store's webhook limit.
if (!defined('ABSPATH')) { exit; }

$failures = 0;
$check = function (bool $ok, string $label) use (&$failures) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) { $failures++; }
};

$form_id = wp_insert_post(['post_type' => 'wpcf7_contact_form', 'post_status' => 'publish', 'post_title' => 'Webhook reason test']);
update_post_meta($form_id, '_cf7_coinsnap_provider', 'coinsnap');
update_post_meta($form_id, '_cf7_coinsnap_store_id', 'fake-store');
update_post_meta($form_id, '_cf7_coinsnap_api_key', 'SECRET-API-KEY');

$plugin = CoinsnapCf7::get_instance();
$setForm = function (int $id) use ($plugin) { // the form the plugin works on is private state
    $p = new ReflectionProperty('CoinsnapCf7', '_postid');
    $p->setAccessible(true);
    $p->setValue($plugin, $id);
};
$setForm($form_id);

$webhookReply = [400, ['message' => 'Webhook URL must be a valid HTTPS URL.']];
$fake = function ($pre, $args, $url) use (&$webhookReply, $plugin) {
    $method = $args['method'] ?? 'GET';
    $reply = function ($body, $code = 200) use ($args, $url) {
        $response = ['headers' => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary(['content-type' => 'application/json']),
            'body' => wp_json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
        do_action('http_api_debug', $response, 'response', 'Requests', $args, $url); // WordPress does this after every real request
        return $response;
    };
    if (preg_match('~/webhooks$~', $url) && $method === 'POST') {
        return $reply($webhookReply[1], $webhookReply[0]);
    }
    return $reply(['storeId' => 'fake-store', 'name' => 'Store']);
};
add_filter('pre_http_request', $fake, 10, 3);

$logFile = tempnam(sys_get_temp_dir(), 'cs-log');
$oldLog = ini_get('error_log');
ini_set('log_errors', '1');
ini_set('error_log', $logFile);
$ourLog = function () use ($logFile) { return implode("\n", preg_grep('/coinsnap-for-contact-form-7/', explode("\n", (string) file_get_contents($logFile)))); };
$register = function () use ($plugin) { return $plugin->registerWebhook($plugin->getApiUrl(), $plugin->getApiKey(), $plugin->getStoreId()); };
$reason = function () use ($plugin) { return method_exists($plugin, 'webhook_error_text') ? $plugin->webhook_error_text() : '(no reason kept)'; };

try {
    // 1. Not an HTTPS address.
    $check($register() === false, 'refused webhook: registerWebhook fails');
    $check($reason() === '(status 400): Webhook URL must be a valid HTTPS URL.', 'refused webhook: status and reason are kept for wp-admin (' . $reason() . ')');
    $check(strpos($ourLog(), 'webhook register failed (status 400): Webhook URL must be a valid HTTPS URL.') !== false, 'refused webhook: status and reason are logged');

    // 2. The store's webhook limit: named, with the hint that every form uses its own webhook.
    $webhookReply = [403, ['message' => 'This store has reached its webhook limit. Please contact support to raise it.']];
    $register();
    $check(strpos($reason(), '(status 403): This store has reached its webhook limit.') === 0, 'webhook limit: named (' . $reason() . ')');
    $check(strpos($reason(), 'Each form with Coinsnap enabled uses its own webhook') !== false, 'webhook limit: says that every form uses its own webhook');

    // 3. Markup is removed and long text is cut.
    $webhookReply = [400, ['message' => '<script>alert(1)</script>' . str_repeat('x', 400)]];
    $register();
    $check(strpos($reason(), '<') === false && strlen($reason()) <= 220, 'reason: plain text, at most about 200 characters');

    // 4. Accepted: no reason left; nothing secret was logged.
    $webhookReply = [200, ['id' => '7', 'secret' => 'WEBHOOK-SECRET', 'url' => $plugin->get_webhook_url(), 'events' => ['New']]];
    $check($register() === true && $reason() === '', 'accepted webhook: no reason left');
    $log = $ourLog();
    $check($log !== '' && strpos($log, 'SECRET-API-KEY') === false && strpos($log, 'WEBHOOK-SECRET') === false, 'log: no API key or webhook secret');
} finally {
    remove_filter('pre_http_request', $fake, 10);
    ini_set('error_log', (string) $oldLog);
    @unlink($logFile);
    wp_delete_post($form_id, true);
    $setForm(0);
}

echo $failures === 0 ? "ALL PASSED\n" : "FAILURES: {$failures}\n";
if ($failures > 0) { exit(1); }
