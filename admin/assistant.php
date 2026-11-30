<?php
/**
 * STUDIIO.CO admin — the address Claude's command (admin/tools/assistant.php) talks to. No admin
 * login; its own key from Approvals → Settings, as the header "X-Studiio-Key". See
 * admin/lib/crm-assistant.php for what it can and can't do.
 *
 *   GET  assistant.php?action=find&q=name | unpaid | overview | drafts
 *   POST assistant.php?action=draft   {"project_id", "kind", "invoice_no"?, "text"?}
 *   POST assistant.php?action=edit    {"id", "text"}
 *   POST assistant.php?action=dismiss {"id"}
 *   POST assistant.php?action=link    {"id", "check"}   the WhatsApp/email link, for Mario to open
 *   POST assistant.php?action=sent    {"id", "check"}   after Mario says he sent it
 */
declare(strict_types=1);

require_once __DIR__ . '/lib/crm.php';

security_headers();
header_remove('X-Powered-By');
set_exception_handler(static function (Throwable $e): void {
    if ($e instanceof ApiError) {
        respond(['error' => $e->getMessage()], $e->status);
    }
    error_log('studiio-assistant: ' . $e);
    respond(['error' => 'Server error'], 500);
});

if (!is_configured()) {
    respond(['error' => 'Not found'], 404);
}
$local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (!is_https() && !$local) {
    respond(['error' => 'Use https'], 403);
}
if (!crm_assistant_key_ok((string) ($_SERVER['HTTP_X_STUDIIO_KEY'] ?? ''))) {
    error_log('studiio-assistant: wrong or missing key from ' . client_ip());
    if (!crm_public_rate_ok(20, 600)) {
        respond(['error' => 'Too many attempts'], 429);
    }
    respond(['error' => 'Wrong or missing key'], 401);
}
if (!crm_assistant_rate_ok('calls', 120, 600)) {
    respond(['error' => 'Too many calls. Try again in a few minutes.'], 429);
}

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$in = $method === 'POST' ? request_data() : [];
if ($method === 'POST' && in_array($action, ['draft', 'edit'], true) && !crm_assistant_rate_ok('drafts', 30, 3600)) {
    respond(['error' => 'Too many drafts in an hour. Use the admin for more.'], 429);
}

switch ("$method $action") {
    case 'GET find':
        respond(crm_assistant_find(is_string($_GET['q'] ?? null) ? $_GET['q'] : ''));
    case 'GET unpaid':
        respond(crm_assistant_unpaid());
    case 'GET overview':
        respond(crm_assistant_overview());
    case 'GET drafts':
        respond(crm_assistant_drafts());
    case 'POST draft':
        respond(crm_assistant_draft($in));
    case 'POST edit':
        respond(crm_assistant_edit($in));
    case 'POST dismiss':
        respond(crm_assistant_dismiss($in));
    case 'POST link':
        respond(crm_assistant_link($in));
    case 'POST sent':
        respond(crm_assistant_sent($in));
}
respond(['error' => 'Unknown action'], 404);
