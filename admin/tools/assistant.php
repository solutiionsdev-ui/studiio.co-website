<?php
/**
 * The command Claude runs on this Mac to work with the online Pipeline when you ask it to.
 * What it can and can't do: admin/lib/crm-assistant.php.
 *
 *   php admin/tools/assistant.php setup                       store the key (you paste it; it isn't shown)
 *   php admin/tools/assistant.php find NAME                   a client or project
 *   php admin/tools/assistant.php unpaid | overview | drafts
 *   php admin/tools/assistant.php draft PROJECT_ID KIND [--invoice INV-…] [--text "…"]
 *                                                             KIND: invoice, reminder, intake, checklist, feedback, message
 *   php admin/tools/assistant.php edit DRAFT_ID --text "…"
 *   php admin/tools/assistant.php drop DRAFT_ID
 *   php admin/tools/assistant.php link DRAFT_ID CHECK         the link you open to send it yourself
 *   php admin/tools/assistant.php sent DRAFT_ID CHECK         after you sent it
 *
 * --text - reads the text from standard input. The key is kept in this Mac's Keychain and only
 * ever sent to https://studiio.co. STUDIIO_ASSISTANT_BASE (with STUDIIO_ASSISTANT_KEY) is for
 * testing and only takes a localhost address.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const SITE = 'https://studiio.co';
const KEYCHAIN = ['-s', 'studiio-assistant', '-a', 'studiio.co'];

function stop(string $why, int $code = 1): never
{
    fwrite(STDERR, $why . "\n");
    exit($code);
}

$args = array_slice($argv, 1);
$opt = [];
$words = [];
while ($args) {
    $a = array_shift($args);
    if ($a === '--text' || $a === '--invoice') {
        $opt[substr($a, 2)] = $args ? array_shift($args) : stop("$a needs a value.");
    } elseif (str_starts_with($a, '--')) {
        stop("Unknown option $a.");
    } else {
        $words[] = $a;
    }
}
if (($opt['text'] ?? '') === '-') {
    $opt['text'] = (string) stream_get_contents(STDIN);
}
$cmd = $words[0] ?? '';

if ($cmd === 'setup') {
    echo "Paste the key from Approvals → Settings → Claude, then press Return (twice; it isn't shown).\n";
    passthru('/usr/bin/security add-generic-password -U ' . implode(' ', array_map('escapeshellarg', KEYCHAIN)) . ' -w', $code);
    echo $code === 0 ? "Saved in this Mac's Keychain. Try: php admin/tools/assistant.php unpaid\n" : "Not saved.\n";
    exit($code);
}

$base = (string) (getenv('STUDIIO_ASSISTANT_BASE') ?: '');
if ($base !== '') {
    preg_match('#^http://(localhost|127\.0\.0\.1)(:\d{2,5})?$#', $base) || stop('STUDIIO_ASSISTANT_BASE only takes a localhost address.');
    $key = (string) getenv('STUDIIO_ASSISTANT_KEY');
} else {
    $base = SITE;
    $key = trim((string) shell_exec('/usr/bin/security find-generic-password ' . implode(' ', array_map('escapeshellarg', KEYCHAIN)) . ' -w 2>/dev/null'));
}
preg_match('/^sas_[0-9a-f]{64}$/', $key) || stop("No key on this Mac yet. Make one in Approvals → Settings → Claude on studiio.co/admin, then run:\n  php admin/tools/assistant.php setup");

$need = static fn(int $n, string $what): string => $words[$n] ?? stop("Missing: $what. See the top of admin/tools/assistant.php.");
[$method, $action, $body, $query] = match ($cmd) {
    'find' => ['GET', 'find', null, ['q' => implode(' ', array_slice($words, 1)) ?: stop('Find what?')]],
    'unpaid', 'overview', 'drafts' => ['GET', $cmd, null, []],
    'draft' => ['POST', 'draft', ['project_id' => $need(1, 'the project id'), 'kind' => $need(2, 'the kind'), 'invoice_no' => $opt['invoice'] ?? '', 'text' => $opt['text'] ?? ''], []],
    'edit' => ['POST', 'edit', ['id' => $need(1, 'the draft id'), 'text' => $opt['text'] ?? ''], []],
    'drop' => ['POST', 'dismiss', ['id' => $need(1, 'the draft id')], []],
    'link', 'sent' => ['POST', $cmd, ['id' => $need(1, 'the draft id'), 'check' => $need(2, 'the check code')], []],
    default => stop('Commands: setup, find, unpaid, overview, drafts, draft, edit, drop, link, sent. See the top of admin/tools/assistant.php.'),
};

$ch = curl_init("$base/admin/assistant.php?" . http_build_query(['action' => $action] + $query));
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PROTOCOLS => $base === SITE ? CURLPROTO_HTTPS : CURLPROTO_HTTP, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPHEADER => ['X-Studiio-Key: ' . $key, 'Content-Type: application/json', 'User-Agent: studiio-assistant'],
] + ($method === 'POST' ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)] : []));
$res = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$res === false && stop('Could not reach ' . $base . ': ' . curl_error($ch));
$data = json_decode((string) $res, true);
is_array($data) || stop("Unexpected answer ($status).");
$status >= 400 && stop('Not done: ' . ($data['error'] ?? "error $status"));
echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
