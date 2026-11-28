<?php
// Runs inside WordPress with Contact Form 7 and this plugin active: wp eval-file tests/empty-store-webhook-test.php
// Coinsnap answers the webhook list of a store without webhooks with 400 {"message":"No webhooks found."},
// not with 200 []. That reply means "no webhook", so the form's webhook must be registered. Other errors stay errors.
if (!defined('ABSPATH')) { exit; }

$failures = 0;
$check = function (bool $ok, string $label) use (&$failures) {
    echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    if (!$ok) { $failures++; }
};

$form_id = wp_insert_post(['post_type' => 'wpcf7_contact_form', 'post_status' => 'publish', 'post_title' => 'Empty store test']);
update_post_meta($form_id, '_cf7_coinsnap_provider', 'coinsnap');
update_post_meta($form_id, '_cf7_coinsnap_store_id', 'fake-store');
update_post_meta($form_id, '_cf7_coinsnap_api_key', 'fake-key');

$plugin = CoinsnapCf7::get_instance();
$setForm = function (int $id) use ($plugin) { // the form the plugin works on is private state
    $p = new ReflectionProperty('CoinsnapCf7', '_postid');
    $p->setAccessible(true);
    $p->setValue($plugin, $id);
};
$setForm($form_id);

$calls = [];
$listStatus = 400;
$fake = function ($pre, $args, $url) use (&$calls, &$listStatus, $plugin) {
    $method = $args['method'] ?? 'GET';
    $calls[] = $method . ' ' . $url;
    $reply = function ($body, $code = 200) {
        return ['headers' => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary(['content-type' => 'application/json']),
            'body' => wp_json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
    };
    if (preg_match('~/webhooks$~', $url) && $method === 'GET') {
        return $listStatus === 400 ? $reply(['message' => 'No webhooks found.'], 400) : $reply(['message' => 'error'], $listStatus);
    }
    if (preg_match('~/webhooks$~', $url) && $method === 'POST') {
        return $reply(['id' => '7', 'secret' => 'NEWSECRET', 'url' => $plugin->get_webhook_url(), 'events' => ['New']]);
    }
    return $reply(['storeId' => 'fake-store', 'name' => 'Store']);
};
add_filter('pre_http_request', $fake, 10, 3);

$posted = function () use (&$calls) {
    return count(array_filter($calls, function ($c) { return strpos($c, 'POST ') === 0 && substr($c, -9) === '/webhooks'; }));
};
// What saving the form's settings and the connection check do: look for the webhook, register it when it is missing.
$connect = function () use ($plugin) {
    try {
        if ($plugin->webhookExists($plugin->getApiUrl(), $plugin->getApiKey(), $plugin->getStoreId())) {
            return 'exists';
        }
        return $plugin->registerWebhook($plugin->getApiUrl(), $plugin->getApiKey(), $plugin->getStoreId()) ? 'registered' : 'register failed';
    } catch (\Throwable $e) {
        return 'error ' . $e->getCode();
    }
};

// 1. A store without webhooks (400 "No webhooks found."): the webhook is registered and its secret stored.
$result = $connect();
$check($result === 'registered', 'empty store: the webhook is registered (got: ' . $result . ')');
$check($posted() === 1, 'empty store: one webhook is created');
$check(CoinsnapCf7_Security::webhook_secret($form_id, 'coinsnap', 'fake-store') === 'NEWSECRET', 'empty store: the webhook secret is stored for the form');

// 2. Real API errors on the list are still errors: nothing is created.
foreach ([401, 429, 500] as $status) {
    delete_post_meta($form_id, '_cf7_coinsnap_webhook');
    $calls = [];
    $listStatus = $status;
    $result = $connect();
    $check($result === 'error ' . $status, $status . ' on the list stays an error (got: ' . $result . ')');
    $check($posted() === 0, $status . ' on the list: no webhook is created');
}

remove_filter('pre_http_request', $fake, 10);
wp_delete_post($form_id, true);
$setForm(0);

echo $failures === 0 ? "ALL PASSED\n" : "FAILURES: {$failures}\n";
if ($failures > 0) { exit(1); }
