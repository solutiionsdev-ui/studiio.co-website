<?php
/**
 * STUDIIO.CO admin — signatures on client documents.
 *
 * The client signs the agreement (and accepts the proposal) in the client portal by drawing their
 * signature (client/sign.js) or typing their name. Studiio's side of the agreement carries the owner's
 * signature, drawn once in the admin (Pipeline → a client → Documents → Your signature).
 *
 * A signature is kept as pen strokes in a 1000 × 400 box, never as an image file, so it draws sharp
 * on the page (SVG) and in the PDF (vector lines), and the server can check every number. Everything
 * about signatures stays in the private data folder: the owner's in crm/owner-signature.json, the
 * client's in the document's snapshot (crm/files/<id>-v<n>.json), with the evidence: the time, the
 * network address, the browser and the SHA-256 of the copy that was sent for signing.
 */
declare(strict_types=1);

require_once __DIR__ . '/crm.php';

const CRM_SIG_W = 1000;
const CRM_SIG_H = 400;

/**
 * Pen strokes from a browser — JSON [[x, y, x, y, …], …] in the 1000 × 400 box — checked and returned
 * as whole numbers. Throws $msg when it isn't a signature: no real ink, too many points, or anything
 * that isn't a number inside the box.
 */
function crm_sig_parse(mixed $raw, string $msg): array
{
    $data = is_string($raw) ? (strlen($raw) <= 80000 ? json_decode($raw, true) : null) : $raw;
    if (!is_array($data) || !array_is_list($data) || !$data || count($data) > 80) {
        throw new ApiError($msg);
    }
    $out = [];
    $points = 0;
    $ink = 0.0;
    $minX = $minY = PHP_INT_MAX;
    $maxX = $maxY = PHP_INT_MIN;
    foreach ($data as $s) {
        if (!is_array($s) || !array_is_list($s) || !$s || count($s) % 2 || count($s) > 3000) {
            throw new ApiError($msg);
        }
        $clean = [];
        foreach ($s as $k => $v) {
            if (!is_int($v) && !is_float($v)) {
                throw new ApiError($msg);
            }
            $v = (int) round($v);
            if ($v < 0 || $v > ($k % 2 ? CRM_SIG_H : CRM_SIG_W)) {
                throw new ApiError($msg);
            }
            $clean[] = $v;
        }
        for ($i = 0, $n = count($clean); $i < $n; $i += 2) {
            [$x, $y] = [$clean[$i], $clean[$i + 1]];
            $minX = min($minX, $x);
            $maxX = max($maxX, $x);
            $minY = min($minY, $y);
            $maxY = max($maxY, $y);
            if ($i) {
                $ink += hypot($x - $clean[$i - 2], $y - $clean[$i - 1]);
            }
        }
        $points += intdiv(count($clean), 2);
        $out[] = $clean;
    }
    if ($points > 8000 || $ink < 150 || ($maxX - $minX < 60 && $maxY - $minY < 60)) {
        throw new ApiError($msg);
    }
    return $out;
}

/** The strokes as one SVG path: smooth curves through the midpoints of the pen's points. */
function crm_sig_path(array $strokes): string
{
    $d = '';
    foreach ($strokes as $s) {
        $n = intdiv(count($s), 2);
        $d .= 'M' . $s[0] . ' ' . $s[1];
        if ($n === 1) {
            $d .= 'l0.5 0'; // a dot
            continue;
        }
        for ($i = 1; $i < $n - 1; $i++) {
            $d .= sprintf('Q%d %d %g %g', $s[2 * $i], $s[2 * $i + 1], ($s[2 * $i] + $s[2 * $i + 2]) / 2, ($s[2 * $i + 1] + $s[2 * $i + 3]) / 2);
        }
        $d .= 'L' . $s[2 * $n - 2] . ' ' . $s[2 * $n - 1];
    }
    return $d;
}

/** A signature as inline SVG (no style attribute: the client pages' CSP allows no inline styles). */
function crm_sig_svg(array $strokes, string $class = 'sig-ink'): string
{
    return '<svg class="' . crm_h($class) . '" viewBox="0 0 ' . CRM_SIG_W . ' ' . CRM_SIG_H . '" aria-hidden="true" focusable="false">'
        . '<path d="' . crm_sig_path($strokes) . '" pathLength="1" fill="none" stroke="currentColor" stroke-width="9" stroke-linecap="round" stroke-linejoin="round"/></svg>';
}

/** Draws the strokes in a PDF, in a $w-wide box whose bottom-left corner is ($x, $y). */
function crm_sig_pdf(Pdf $pdf, array $strokes, float $x, float $y, float $w): void
{
    $k = $w / CRM_SIG_W;
    $top = $y + CRM_SIG_H * $k;
    foreach ($strokes as $s) {
        $pts = [];
        for ($i = 0, $n = count($s); $i < $n; $i += 2) {
            $pts[] = [$x + $s[$i] * $k, $top - $s[$i + 1] * $k];
        }
        $pdf->polyline($pts, max(0.6, 9 * $k), CRM_INK);
    }
}

/* --------------------------------------------------------------------------
   The owner's signature (Studiio's side of every agreement)
   -------------------------------------------------------------------------- */

function crm_owner_sig_file(): string
{
    return data_path('crm/owner-signature.json');
}

/** ['name', 'strokes', 'saved_at'] or null when it hasn't been drawn yet. */
function crm_owner_sig(): ?array
{
    $s = read_json_file(crm_owner_sig_file());
    return is_array($s) && is_string($s['name'] ?? null) && is_array($s['strokes'] ?? null) && $s['strokes'] ? $s : null;
}

/** What the admin shows: the name, the drawing and when it was saved (null when there is none). */
function crm_owner_sig_view(): ?array
{
    $s = crm_owner_sig();
    return $s ? ['name' => $s['name'], 'svg' => crm_sig_svg($s['strokes']), 'saved_at' => (string) ($s['saved_at'] ?? '')] : null;
}

/** Save (or with "clear", remove) the owner's signature. Agreements made from now on carry it. */
function crm_owner_sig_save(array $in, string $by): ?array
{
    $file = crm_owner_sig_file();
    if (!empty($in['clear'])) {
        if (is_file($file)) {
            @copy($file, "$file.bak");
            @unlink($file);
        }
        return null;
    }
    $name = crm_text($in['name'] ?? '', 80);
    if (mb_strlen($name) < 2) {
        throw new ApiError('Type the name to show under your signature.');
    }
    $strokes = crm_sig_parse($in['strokes'] ?? null, 'Draw your signature in the box first (a little longer than a dot).');
    if (is_file($file)) {
        @copy($file, "$file.bak");
    }
    write_atomic($file, encode_json(['name' => $name, 'strokes' => $strokes, 'saved_at' => gmdate('c'), 'by' => $by]));
    return crm_owner_sig_view();
}

/* --------------------------------------------------------------------------
   The signature block in a document
   -------------------------------------------------------------------------- */

/** Wording for signature blocks (labels.json → sign), with a fallback for each key. */
function crm_sign_label(string $key, array $vars = []): string
{
    static $fallback = [
        'for_studiio' => 'For Studiio', 'for_client' => 'For {{business_name}}', 'name_label' => 'Name', 'signature_label' => 'Signature',
        'date_label' => 'Date', 'not_signed' => 'Not signed yet', 'how_drawn' => 'signature drawn by hand', 'how_typed' => 'name typed as the signature',
        'fingerprint' => 'Document fingerprint (SHA-256 of the copy sent for signing): {{hash}}', 'signed_title' => 'Signed', 'accepted_title' => 'Accepted',
    ];
    $v = crm_tpl_json('labels')['sign'][$key] ?? $fallback[$key] ?? $key;
    return crm_tpl_vars(is_string($v) ? $v : $key, $vars);
}

/**
 * A new signature block. Agreements have two places: Studiio's, signed with the owner's signature
 * when there is one, and the client's, empty until they sign. Proposals only have the client's.
 */
function crm_sig_block(array $vars, bool $studiio): array
{
    $parties = [];
    if ($studiio) {
        $o = crm_owner_sig();
        $parties[] = ['role' => 'studiio', 'label' => crm_sign_label('for_studiio'), 'name' => $o['name'] ?? (string) ($vars['contact_person'] ?? ''),
            'date' => $o ? crm_today() : '', 'kind' => $o ? 'drawn' : '', 'strokes' => $o['strokes'] ?? []];
    }
    $parties[] = ['role' => 'client', 'label' => crm_sign_label('for_client', ['business_name' => (string) ($vars['business_name'] ?? '')]),
        'name' => '', 'date' => '', 'kind' => '', 'strokes' => []];
    return ['t' => 'sig', 'labels' => [crm_sign_label('name_label'), crm_sign_label('signature_label'), crm_sign_label('date_label'), crm_sign_label('not_signed')], 'parties' => $parties];
}

/** Has this party signed? */
function crm_sig_signed(array $p): bool
{
    return ($p['date'] ?? '') !== '' && ($p['kind'] ?? '') !== '';
}

/** The block on the client's page. $fresh: the client has just signed, so their signature draws itself in. */
function crm_sig_html(array $b, bool $fresh = false): string
{
    [$lName, , $lDate, $lWait] = $b['labels'];
    $out = '<div class="sigs" id="signatures">';
    foreach ($b['parties'] as $p) {
        $signed = crm_sig_signed($p);
        $ink = '';
        if ($signed && $p['kind'] === 'drawn' && $p['strokes']) {
            $ink = crm_sig_svg($p['strokes'], 'sig-ink' . ($fresh && $p['role'] === 'client' ? ' sig-new' : ''));
        } elseif ($signed && $p['kind'] === 'typed') {
            $ink = '<span class="sig-typed' . ($fresh && $p['role'] === 'client' ? ' sig-new' : '') . '">' . crm_h($p['name']) . '</span>';
        }
        $out .= '<div class="sig-party' . ($signed ? ' signed' : '') . '"' . ($p['role'] === 'client' && !$signed ? ' data-sig-slot' : '') . '>'
            . '<p class="label">' . crm_h($p['label']) . '</p>'
            . '<div class="sig-box">' . ($ink !== '' ? $ink : '<span class="sig-wait">' . crm_h($lWait) . '</span>') . '</div>'
            . '<dl class="sig-meta"><div><dt>' . crm_h($lName) . '</dt><dd>' . crm_h($p['name'] !== '' ? $p['name'] : '—') . '</dd></div>'
            . '<div><dt>' . crm_h($lDate) . '</dt><dd>' . crm_h($signed ? crm_long_date($p['date']) : '—') . '</dd></div></dl>'
            . implode('', array_map(static fn($e) => '<p class="sig-proof">' . crm_h((string) $e) . '</p>', $p['evidence'] ?? []))
            . '</div>';
    }
    return $out . "</div>\n";
}

/**
 * The block in the PDF: one column per party with the label, the signature on a line, the name and
 * the date; the evidence lines run full width underneath. Moves $y down past it.
 */
function crm_sig_pdf_block(Pdf $pdf, array $b, float $L, float $width, float &$y, callable $ensure): void
{
    [$lName, , $lDate] = $b['labels'];
    $gap = 28.0;
    $colW = ($width - $gap) / 2;
    $boxW = min(180.0, $colW);
    $boxH = $boxW * CRM_SIG_H / CRM_SIG_W;
    $ensure(40 + $boxH + 40);
    $y -= 22;
    $top = $y;
    $low = $y;
    foreach (array_values($b['parties']) as $n => $p) {
        $x = $L + $n * ($colW + $gap);
        $pdf->text($x, $top, mb_strtoupper($p['label']), false, 7.5, CRM_GREY, 1.6);
        $base = $top - 10 - $boxH;
        if (crm_sig_signed($p) && $p['kind'] === 'drawn' && $p['strokes']) {
            crm_sig_pdf($pdf, $p['strokes'], $x, $base + 2, $boxW);
        } elseif (crm_sig_signed($p) && $p['kind'] === 'typed') {
            $pdf->oblique($x + 4, $base + 10, $p['name'], 20, CRM_INK);
        }
        $pdf->line($x, $base, $x + $colW, $base, 0.6, CRM_RULE);
        $pdf->text($x, $base - 15, $lName . ': ' . $p['name'], false, 9.5, CRM_INK);
        $pdf->text($x, $base - 29, $lDate . ': ' . (crm_sig_signed($p) ? crm_long_date($p['date']) : ''), false, 9.5, CRM_INK);
        $low = min($low, $base - 29);
    }
    $y = $low - 8;
    foreach ($b['parties'] as $p) {
        foreach ($p['evidence'] ?? [] as $e) {
            foreach (crm_pdf_wrap([[(string) $e, false]], $width, 7.5) as $line) {
                $ensure(11);
                $y -= 11;
                $pdf->text($L, $y, implode('', array_column($line, 0)), false, 7.5, CRM_GREY);
            }
        }
    }
    $y -= 6;
}

/** Fill the client's place in the document's signature block (or add a block at the end when it has none). */
function crm_sig_place(array &$snap, array $party, string $title): void
{
    $placed = false;
    foreach ($snap['blocks'] as $bk => $b) {
        if ($b['t'] !== 'sig') {
            continue;
        }
        foreach ($b['parties'] as $pk => $p) {
            if ($p['role'] === 'client' && !$placed) {
                $snap['blocks'][$bk]['parties'][$pk] = $party + $p;
                $placed = true;
            }
        }
    }
    if (!$placed) { // documents made before signature blocks, and proposals
        $block = crm_sig_block(['business_name' => (string) ($snap['prepared_for'] ?? '')], false);
        $block['parties'][0] = $party + $block['parties'][0];
        $snap['blocks'][] = ['t' => 'label', 'text' => $title];
        $snap['blocks'][] = $block;
    }
}
