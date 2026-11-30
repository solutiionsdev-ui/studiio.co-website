<?php
/**
 * STUDIIO.CO admin — what Claude can do with the Pipeline when Mario asks it to ("send a reminder
 * to client X", "who hasn't paid?"). admin/assistant.php is the address; admin/tools/assistant.php
 * is the command Claude runs on this Mac.
 *
 * Kept small on purpose:
 * - It reads only what those requests need. Phone numbers and emails come masked; notes, intake
 *   answers, uploads, signatures and bank details never leave.
 * - It writes only drafts into Approvals. It can't send, delete, record payments, move stages or
 *   change settings, and its drafts never go out by themselves, even with a ticked template.
 * - To get the WhatsApp or email link of a draft it has to give back the check code of exactly
 *   the text and recipient it was shown. Mario presses send himself. With n8n connected there is
 *   no link at all: he approves it in Approvals.
 * - Its key (made in Approvals → Settings, shown once) is stored only as a SHA-256, can be turned
 *   off there, and is separate from n8n's.
 */
declare(strict_types=1);

/** What it can draft: kind => [message template, label]. */
const CRM_ASSISTANT_KINDS = [
    'invoice' => ['invoice_link', 'the message that sends an invoice'],
    'reminder' => ['invoice_reminder', 'a reminder about an unpaid invoice'],
    'intake' => ['intake_reminder', 'a reminder to fill in the intake questionnaire'],
    'checklist' => ['checklist_reminder', 'a reminder about the checklist'],
    'feedback' => ['feedback_reminder', 'a reminder to send feedback'],
    'message' => ['message', 'your own words'],
];

/* --------------------------------------------------------------------------
   Key
   -------------------------------------------------------------------------- */

function crm_assistant_settings(): array
{
    $s = read_json_file(data_path('crm/assistant.json'), []);
    return ['hash' => (string) ($s['hash'] ?? ''), 'made_at' => (string) ($s['made_at'] ?? ''), 'last_used' => (string) ($s['last_used'] ?? '')];
}

/** Make a key (the old one stops working). Returned once, stored only as a hash. */
function crm_assistant_new_key(): string
{
    $key = 'sas_' . bin2hex(random_bytes(32));
    with_lock('crm-assistant', static fn() => write_atomic(data_path('crm/assistant.json'), encode_json(['hash' => hash('sha256', $key), 'made_at' => gmdate('c'), 'last_used' => ''])));
    return $key;
}

function crm_assistant_off(): void
{
    with_lock('crm-assistant', static fn() => write_atomic(data_path('crm/assistant.json'), encode_json(['hash' => '', 'made_at' => '', 'last_used' => ''])));
}

/** Is this the key? Notes when it was last used (at most once a minute). */
function crm_assistant_key_ok(string $key): bool
{
    $s = crm_assistant_settings();
    if ($s['hash'] === '' || $key === '' || !hash_equals($s['hash'], hash('sha256', $key))) {
        return false;
    }
    if ($s['last_used'] === '' || strtotime($s['last_used']) < time() - 60) {
        with_lock('crm-assistant', static function () use ($s): void {
            if (crm_assistant_settings()['hash'] === $s['hash']) { // not turned off or replaced meanwhile
                write_atomic(data_path('crm/assistant.json'), encode_json(['last_used' => gmdate('c')] + $s));
            }
        });
    }
    return true;
}

/** At most $max calls of this kind in $window seconds. */
function crm_assistant_rate_ok(string $what, int $max, int $window): bool
{
    return with_lock('crm-assistant-rate', static function () use ($what, $max, $window): bool {
        $file = data_path('ratelimit/assistant.json');
        $all = read_json_file($file, []);
        $all = is_array($all) ? $all : [];
        $recent = array_values(array_filter((array) ($all[$what] ?? []), static fn($t) => (int) $t > time() - $window));
        if (count($recent) >= $max) {
            return false;
        }
        $recent[] = time();
        $all[$what] = $recent;
        write_atomic($file, encode_json($all));
        return true;
    });
}

/* --------------------------------------------------------------------------
   Reading
   -------------------------------------------------------------------------- */

function crm_assistant_name(array $db, string $clientId): string
{
    $k = crm_index($db['clients'], $clientId);
    return $k === null ? '?' : ($db['clients'][$k]['business_name'] ?: $db['clients'][$k]['contact_name']);
}

/** "+••• 438" or "r•••@example.test": enough to recognise, not to use. */
function crm_assistant_mask(string $channel, array $o): string
{
    if ($channel === 'email') {
        [$name, $host] = array_pad(explode('@', $o['to_email'], 2), 2, '');
        return $o['to_email'] === '' ? '' : 'Email ' . mb_substr($name, 0, 1) . '•••@' . $host;
    }
    return $o['to_whatsapp'] === '' ? '' : 'WhatsApp +••• ' . substr($o['to_whatsapp'], -3);
}

/** An unpaid invoice as the assistant sees it. */
function crm_assistant_invoice(array $db, array $inv): array
{
    $today = crm_today();
    $due = max((string) $inv['due_date'], substr((string) $inv['sent_at'], 0, 10));
    $reminded = '';
    foreach ($db['outbox'] as $o) {
        if ($o['doc_id'] === $inv['id'] && $o['template'] === 'invoice_reminder' && $o['status'] === 'sent') {
            $reminded = max($reminded, substr($o['sent_at'], 0, 10));
        }
    }
    return [
        'invoice_no' => $inv['invoice_no'], 'what' => $inv['label'], 'left' => crm_usd(max(0, (float) $inv['amount'] - crm_invoice_paid($db, $inv['id']))),
        'sent' => substr((string) $inv['sent_at'], 0, 10), 'opened' => $inv['status'] === 'viewed',
        'days_since_due' => $inv['sent_at'] === '' || $due > $today ? 0 : (int) round((strtotime($today) - strtotime($due)) / 86400),
        'last_reminder' => $reminded,
    ];
}

function crm_assistant_unpaid_of(array $db, string $pid): array
{
    return array_values(array_filter(crm_invoices($db, $pid), static fn($i) => !in_array($i['status'], ['paid', 'void'], true) && (float) $i['amount'] - crm_invoice_paid($db, $i['id']) > 0));
}

/** Payments on the project that aren't tied to an invoice (they may already cover it). */
function crm_assistant_loose(array $db, string $pid): float
{
    $sum = 0.0;
    foreach ($db['payments'] as $pay) {
        if ($pay['project_id'] === $pid && ($pay['invoice_id'] ?? '') === '') {
            $sum += (float) $pay['amount'];
        }
    }
    return round($sum, 2);
}

function crm_assistant_project(array $db, array $p): array
{
    $k = crm_index($db['clients'], $p['client_id']);
    $waiting = count(array_filter($db['outbox'], static fn($o) => $o['project_id'] === $p['id'] && $o['kind'] === 'message' && $o['status'] === 'pending'));
    $loose = crm_assistant_loose($db, $p['id']);
    return [
        'project_id' => $p['id'], 'client' => crm_assistant_name($db, $p['client_id']), 'contact' => $k === null ? '' : $db['clients'][$k]['contact_name'],
        'project' => $p['title'], 'status' => $p['status'], 'stage' => CRM_STAGES[$p['stage']] ?? $p['stage'],
        'next_action' => (string) ($p['next_action'] ?? ''), 'next_action_due' => (string) ($p['next_action_due'] ?? ''), 'waiting_on' => (string) ($p['blocked_by'] ?? ''),
        'unpaid' => array_map(static fn($i) => crm_assistant_invoice($db, $i), crm_assistant_unpaid_of($db, $p['id'])),
        'drafts_waiting' => $waiting,
    ] + ($loose > 0 ? ['note' => crm_usd($loose) . ' was recorded on this project without an invoice; it may already cover one.'] : []);
}

/** Projects whose client or title matches, the open ones first. */
function crm_assistant_find(string $q): array
{
    $q = mb_strtolower(crm_text($q, 80));
    if (mb_strlen($q) < 2) {
        throw new ApiError('Give at least two letters of the client or project name.');
    }
    $db = crm_load();
    $hits = [];
    foreach ($db['projects'] as $p) {
        $k = crm_index($db['clients'], $p['client_id']);
        $c = $k === null ? ['business_name' => '', 'contact_name' => ''] : $db['clients'][$k];
        if (str_contains(mb_strtolower($c['business_name'] . "\n" . $c['contact_name'] . "\n" . $p['title']), $q)) {
            $hits[] = $p;
        }
    }
    usort($hits, static fn($a, $b) => ($b['status'] === 'open') <=> ($a['status'] === 'open'));
    return ['found' => count($hits), 'projects' => array_map(static fn($p) => crm_assistant_project($db, $p), array_slice($hits, 0, 10))];
}

/** Every unpaid invoice, longest overdue first. */
function crm_assistant_unpaid(): array
{
    $db = crm_load();
    $out = [];
    foreach ($db['projects'] as $p) {
        if ($p['status'] === 'lost') {
            continue;
        }
        $loose = crm_assistant_loose($db, $p['id']);
        foreach (crm_assistant_unpaid_of($db, $p['id']) as $inv) {
            $out[] = ['client' => crm_assistant_name($db, $p['client_id']), 'project' => $p['title'], 'project_id' => $p['id']] + crm_assistant_invoice($db, $inv)
                + ($loose > 0 ? ['note' => crm_usd($loose) . ' was recorded on this project without an invoice; it may already cover this.'] : []);
        }
    }
    usort($out, static fn($a, $b) => $b['days_since_due'] <=> $a['days_since_due']);
    return ['unpaid' => $out];
}

/** What is waiting: drafts and notes in Approvals, and open projects with a next action due or waiting on Studiio. */
function crm_assistant_overview(): array
{
    $db = crm_load();
    $today = crm_today();
    $due = array_values(array_filter($db['projects'], static fn($p) => $p['status'] === 'open' && (($p['blocked_by'] ?? '') === 'studiio' || (($p['next_action_due'] ?? '') !== '' && $p['next_action_due'] <= $today))));
    return [
        'today' => $today, 'open_projects' => count(array_filter($db['projects'], static fn($p) => $p['status'] === 'open')),
        'drafts' => crm_assistant_drafts()['drafts'],
        'notes_for_you' => array_values(array_map(static fn($o) => ['client' => crm_assistant_name($db, $o['client_id']), 'text' => $o['text']], array_filter($db['outbox'], static fn($o) => $o['kind'] === 'notice' && $o['status'] === 'pending'))),
        'to_do' => array_map(static fn($p) => ['client' => crm_assistant_name($db, $p['client_id']), 'project' => $p['title'], 'next_action' => (string) ($p['next_action'] ?? ''), 'due' => (string) ($p['next_action_due'] ?? '')], array_slice($due, 0, 20)),
        'unpaid' => crm_assistant_unpaid()['unpaid'],
    ];
}

/** Ties a link to exactly what was shown: text, subject, channel and recipient. */
function crm_assistant_check(array $o): string
{
    return substr(hash('sha256', implode("\n", [$o['id'], $o['channel'], $o['to_whatsapp'], $o['to_email'], $o['subject'], $o['text']])), 0, 12);
}

function crm_assistant_draft_view(array $db, array $o): array
{
    $k = crm_index($db['projects'], $o['project_id']);
    return [
        'id' => $o['id'], 'client' => crm_assistant_name($db, $o['client_id']), 'project' => $k === null ? '' : $db['projects'][$k]['title'],
        'what' => crm_message_templates()[$o['template']] ?? 'Message', 'why' => $o['why'], 'to' => crm_assistant_mask($o['channel'], $o),
        'subject' => $o['channel'] === 'email' ? $o['subject'] : '', 'text' => $o['text'], 'check' => crm_assistant_check($o),
    ];
}

function crm_assistant_drafts(): array
{
    $db = crm_load();
    return ['drafts' => array_values(array_map(static fn($o) => crm_assistant_draft_view($db, $o), array_filter($db['outbox'], static fn($o) => $o['kind'] === 'message' && $o['status'] === 'pending')))];
}

/* --------------------------------------------------------------------------
   Drafting
   -------------------------------------------------------------------------- */

/** Mario's own wording: one to 2000 characters, no control characters, with the link kept in. */
function crm_assistant_words(mixed $text, string $link): string
{
    $text = trim((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', str_replace("\r\n", "\n", is_string($text) ? $text : '')));
    if (mb_strlen($text) > 2000) {
        throw new ApiError('The message is too long (2000 characters at most).');
    }
    return $text !== '' && $link !== '' && !str_contains($text, $link) ? "$text\n$link" : $text;
}

/** The document a reminder is about, or an error saying why there is nothing to remind about. */
function crm_assistant_doc(array $db, array $p, string $kind, string $invoiceNo): ?array
{
    $pid = $p['id'];
    if ($kind === 'invoice' || $kind === 'reminder') {
        $open = crm_assistant_unpaid_of($db, $pid);
        if ($invoiceNo !== '') {
            $open = array_values(array_filter($open, static fn($i) => strcasecmp($i['invoice_no'], $invoiceNo) === 0));
        } else {
            $open = array_values(array_filter($open, static fn($i) => $kind === 'invoice' ? $i['sent_at'] === '' : $i['sent_at'] !== ''));
        }
        if (!$open) {
            throw new ApiError($kind === 'invoice' ? 'This project has no unpaid invoice to send.' : 'This project has no unpaid invoice that was sent.');
        }
        if (count($open) > 1) {
            throw new ApiError('More than one invoice fits: ' . implode(', ', array_column($open, 'invoice_no')) . '. Say which one.');
        }
        if ($kind === 'reminder' && $open[0]['sent_at'] === '') {
            throw new ApiError("{$open[0]['invoice_no']} hasn't been sent yet. Send the invoice first.");
        }
        return $open[0];
    }
    if ($kind === 'intake') {
        foreach ($db['documents'] as $d) {
            if ($d['project_id'] === $pid && $d['type'] === 'intake' && empty($p['intake']['submitted_at'])) {
                return $d;
            }
        }
        throw new ApiError('There is no intake questionnaire waiting for this client.');
    }
    if ($kind === 'checklist' && !array_filter($db['checklist'], static fn($i) => $i['project_id'] === $pid && $i['required'] && $i['status'] === 'waiting')) {
        throw new ApiError('Nothing required is waiting on this checklist.');
    }
    if ($kind === 'feedback' && !array_filter((array) ($p['rounds'] ?? []), static fn($r) => $r['status'] === 'shared')) {
        throw new ApiError('No round is waiting for feedback.');
    }
    if ($kind === 'checklist' || $kind === 'feedback') {
        return crm_portal_doc($db, $pid) ?? throw new ApiError('This project has no client portal link yet. Make it on the client page.');
    }
    return null;
}

/**
 * Draft a message into Approvals. in: project_id, kind, invoice_no (when there is more than one),
 * text (Mario's own words; needed for kind "message"). The same draft isn't made twice: one that
 * is already waiting comes back (with the new words, if any).
 */
function crm_assistant_draft(array $in): array
{
    $kind = crm_pick($in['kind'] ?? '', array_keys(CRM_ASSISTANT_KINDS), 'kind');
    [$template, $label] = CRM_ASSISTANT_KINDS[$kind];
    return crm_tx(static function (array &$db) use ($in, $kind, $template, $label): array {
        $p = $db['projects'][crm_project_at($db, crm_text($in['project_id'] ?? '', 20))];
        if ($p['status'] === 'lost') {
            throw new ApiError('This project is marked as lost.');
        }
        $doc = crm_assistant_doc($db, $p, $kind, crm_text($in['invoice_no'] ?? '', 30));
        $docId = $doc['id'] ?? '';
        $text = crm_assistant_words($in['text'] ?? '', $doc === null ? '' : crm_doc_link($doc));
        if ($kind === 'message' && $text === '') {
            throw new ApiError('Write the message.');
        }
        $notes = [];
        if ($doc !== null && $doc['type'] === 'invoice') {
            $loose = crm_assistant_loose($db, $p['id']);
            if ($loose > 0) {
                $notes[] = crm_usd($loose) . ' was recorded on this project without an invoice; it may already cover this one.';
            }
            $last = crm_assistant_invoice($db, $doc)['last_reminder'];
            if ($kind === 'reminder' && $last !== '') {
                $notes[] = 'A reminder for this invoice already went out on ' . crm_long_date($last) . '.';
            }
            if ($kind === 'invoice' && $doc['sent_at'] !== '') {
                $notes[] = 'This invoice was already sent on ' . crm_long_date(substr($doc['sent_at'], 0, 10)) . '.';
            }
        }
        $row = null;
        foreach ($db['outbox'] as $n => $o) {
            if ($kind !== 'message' && $o['project_id'] === $p['id'] && $o['template'] === $template && $o['doc_id'] === $docId && $o['status'] === 'pending') {
                if ($text !== '') {
                    $db['outbox'][$n]['text'] = $text;
                }
                $row = $db['outbox'][$n];
                $notes[] = 'This draft was already waiting in Approvals.';
            }
        }
        if ($row === null) {
            // An invoice's first reminder takes the automatic rule's key, so the rule won't draft it again.
            $key = $kind === 'reminder' && !crm_auto_fired($db, "invoice_reminder:$docId") ? "invoice_reminder:$docId" : 'assistant:' . crm_id();
            $row = crm_outbox_row($db, $p, 'assistant', $key, $template, $docId, 'You asked Claude.');
            if ($text !== '') {
                $row['text'] = $text;
            }
            $row['by'] = 'assistant';
            $db['outbox'][] = $row;
            crm_log($db, $p, 'assistant', 'automation', "Drafted for your approval, at your request: $label");
        }
        if (crm_assistant_mask($row['channel'], $row) === '') {
            $notes[] = 'This client has no phone number with a country code and no email, so it can\'t be sent yet.';
        }
        return ['draft' => crm_assistant_draft_view($db, $row), 'notes' => $notes];
    });
}

function crm_assistant_pending(array $db, string $id): int
{
    $k = crm_index($db['outbox'], crm_text($id, 20));
    if ($k === null || $db['outbox'][$k]['kind'] !== 'message' || $db['outbox'][$k]['status'] !== 'pending') {
        throw new ApiError('That draft isn\'t waiting any more.', 404);
    }
    return $k;
}

/** Change the words of a waiting draft. */
function crm_assistant_edit(array $in): array
{
    return crm_tx(static function (array &$db) use ($in): array {
        $k = crm_assistant_pending($db, (string) crm_text($in['id'] ?? '', 20));
        $o = $db['outbox'][$k];
        $d = $o['doc_id'] === '' ? null : crm_index($db['documents'], $o['doc_id']);
        $text = crm_assistant_words($in['text'] ?? '', $d === null ? '' : crm_doc_link($db['documents'][$d]));
        if ($text === '') {
            throw new ApiError('The message is empty.');
        }
        $db['outbox'][$k]['text'] = $text;
        return ['draft' => crm_assistant_draft_view($db, $db['outbox'][$k])];
    });
}

/** Drop a waiting draft that was made here. Others are dismissed in Approvals. */
function crm_assistant_dismiss(array $in): array
{
    return crm_tx(static function (array &$db) use ($in): array {
        $k = crm_assistant_pending($db, (string) crm_text($in['id'] ?? '', 20));
        if ($db['outbox'][$k]['rule'] !== 'assistant') {
            throw new ApiError('Only drafts made by the assistant can be dropped here. Dismiss this one in Approvals.', 403);
        }
        $db['outbox'][$k] = ['status' => 'dismissed', 'by' => 'assistant', 'approved_at' => gmdate('c')] + $db['outbox'][$k];
        return ['ok' => true];
    });
}

/* --------------------------------------------------------------------------
   Sending: a link Mario opens, then "I sent it"
   -------------------------------------------------------------------------- */

/** The waiting draft, if the check code still matches what was shown. */
function crm_assistant_shown(array $db, array $in): int
{
    if (crm_n8n_connected()) {
        throw new ApiError('n8n is connected, so this is approved in the admin: ' . crm_public_base() . '/admin/#/inbox', 409);
    }
    $k = crm_assistant_pending($db, (string) crm_text($in['id'] ?? '', 20));
    if (!hash_equals(crm_assistant_check($db['outbox'][$k]), crm_text($in['check'] ?? '', 12))) {
        throw new ApiError('The draft changed since it was shown (a payment, or an edit). Show it again and ask again.', 409);
    }
    return $k;
}

/** The WhatsApp or email link with the message ready. Nothing is sent or logged by this. */
function crm_assistant_link(array $in): array
{
    $db = crm_load();
    $o = $db['outbox'][crm_assistant_shown($db, $in)];
    if (crm_assistant_mask($o['channel'], $o) === '') {
        throw new ApiError('This client has no phone number with a country code and no email. Add one on the client page.');
    }
    return ['to' => crm_assistant_mask($o['channel'], $o), 'open' => crm_outbox_open($o)];
}

/** Mario says he sent it: logged, and the invoice is marked sent. */
function crm_assistant_sent(array $in): array
{
    return crm_tx(static function (array &$db) use ($in): array {
        $k = crm_assistant_shown($db, $in);
        crm_outbox_mark_sent($db, $db['outbox'][$k]['id'], 'manual', 'assistant');
        return ['ok' => true, 'logged' => 'Sent (' . (CRM_MESSAGE_CHANNELS[$db['outbox'][$k]['channel']] ?? '') . ') to ' . crm_assistant_name($db, $db['outbox'][$k]['client_id'])];
    });
}
