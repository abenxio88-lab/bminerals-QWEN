<?php
/**
 * Balochistan Minerals - Two-Way Hostinger Mailbox Sync Engine
 * 1. Ingests unread incoming inquiries from Hostinger INBOX into Trade Desk.
 * 2. Scans Hostinger INBOX.Sent folder to automatically detect replies sent from mail.hostinger.com
 *    and transitions the corresponding inquiry status from "New" to "Contacted".
 */

header('Content-Type: application/json; charset=utf-8');
ob_start();
@set_time_limit(120);

$bmSyncResponded = false;
function bmSyncSendJson(array $payload, int $statusCode = 200): void {
    global $bmSyncResponded;
    $bmSyncResponded = true;
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
    }
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $json = json_encode($payload, $flags);
    if ($json === false) {
        $json = json_encode([
            'success' => false,
            'error'   => 'Failed to encode mail sync response: ' . json_last_error_msg(),
        ]);
    }
    echo $json;
    exit;
}

register_shutdown_function(function () {
    global $bmSyncResponded;
    if ($bmSyncResponded) {
        return;
    }
    $err = error_get_last();
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
    if ($err && in_array($err['type'], $fatalTypes, true)) {
        bmSyncSendJson([
            'success' => false,
            'error'   => 'Mail sync fatal error: ' . $err['message'] . ' (line ' . $err['line'] . ')',
        ], 500);
    }
    $leftover = '';
    while (ob_get_level() > 0) {
        $leftover .= (string)ob_get_clean();
    }
    if (trim($leftover) === '') {
        bmSyncSendJson([
            'success' => false,
            'error'   => 'Mail sync terminated unexpectedly without output.',
        ], 500);
    }
});

function bmSanitizeUtf8(string $text): string {
    if ($text === '') return '';
    if (function_exists('mb_convert_encoding')) {
        $text = @mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
    if (function_exists('iconv')) {
        $clean = @iconv('UTF-8', 'UTF-8//IGNORE', (string)$text);
        if ($clean !== false) $text = $clean;
    }
    return (string)$text;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/flag-helper.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/mail-helpers.php';

// Must have Email Desk permission to trigger sync, then release session lock immediately so parallel page clicks NEVER block
requirePermission('draft_reply', true);
$allMailboxes = function_exists('getConfiguredMailboxes') ? getConfiguredMailboxes() : [
    'sales' => [
        'user' => defined('MAIL_IMAP_USER') ? MAIL_IMAP_USER : 'sales@balochistanminerals.com',
        'pass' => defined('MAIL_IMAP_PASS') ? MAIL_IMAP_PASS : '',
    ],
];
releaseSessionLock();

if (function_exists('imap_timeout')) {
    @imap_timeout(IMAP_OPENTIMEOUT, 5);
    @imap_timeout(IMAP_READTIMEOUT, 8);
    @imap_timeout(IMAP_WRITETIMEOUT, 8);
    @imap_timeout(IMAP_CLOSETIMEOUT, 3);
}

$pdo = getDB();
if (!$pdo) {
    bmSyncSendJson(['success' => false, 'error' => 'Database connection unavailable.']);
}

// Check if PHP IMAP extension is installed
if (!function_exists('imap_open')) {
    bmSyncSendJson([
        'success' => false,
        'warning' => 'PHP IMAP extension is not enabled in local PHP. On Hostinger production, IMAP extension is enabled.',
        'synced_count' => 0,
        'info' => 'Configure PHP imap extension locally or sync directly from production Hostinger.'
    ]);
}

// Ensure email_messages body_text/body_html can hold >64KB HTML emails without SQLSTATE[22001] truncation errors
try {
    $colCheck = $pdo->query("SHOW COLUMNS FROM `email_messages` WHERE Field IN ('body_text','body_html')")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($colCheck as $col) {
        if (strtolower((string)($col['Type'] ?? '')) === 'text') {
            $field = $col['Field'];
            $pdo->exec("ALTER TABLE `email_messages` MODIFY COLUMN `{$field}` MEDIUMTEXT NULL");
        }
    }
} catch (Throwable $e) {
    // Non-fatal: continue sync even if ALTER is skipped
}

/**
 * Maps legacy/non-standard MIME charset names (e.g. KS_C_5601-1987) to PHP mbstring-supported names.
 */
function normalizeMailCharsetName(string $rawCharset): string {
    $cs = $rawCharset;
    if (strpos($cs, ';') !== false) {
        $cs = explode(';', $cs)[0];
    }
    $cs = strtoupper(trim($cs, " \t\n\r\0\x0B\"'"));
    if ($cs === '') return 'UTF-8';

    $aliases = [
        'UTF8'             => 'UTF-8',
        'UNICODE-1-1-UTF-8'=> 'UTF-8',
        'ANSI_X3.4-1968'   => 'ASCII',
        'US-ASCII'         => 'ASCII',
        'LATIN1'           => 'ISO-8859-1',
        'ISO8859-1'        => 'ISO-8859-1',
        'ISO_8859-1'       => 'ISO-8859-1',
        'ISO8859-15'       => 'ISO-8859-15',
        'WIN-1250'         => 'Windows-1250',
        'WIN-1251'         => 'Windows-1251',
        'WIN-1252'         => 'Windows-1252',
        'WIN-1254'         => 'Windows-1254',
        'WIN-1256'         => 'Windows-1256',
        'KS_C_5601-1987'   => 'UHC',
        'KS_C_5601-1989'   => 'UHC',
        'KSC_5601'         => 'UHC',
        'KSC5601'          => 'UHC',
        'KS_C_5601'        => 'UHC',
        'WINDOWS-949'      => 'UHC',
        'X-WINDOWS-949'    => 'UHC',
        'MS949'            => 'UHC',
        'CP949'            => 'CP949',
        'GB2312'           => 'GB18030',
        'GB_2312-80'       => 'GB18030',
        'X-GBK'            => 'CP936',
        'GBK'              => 'CP936',
        'MS936'            => 'CP936',
        'BIG5'             => 'BIG-5',
        'CN-BIG5'          => 'BIG-5',
        'CP950'            => 'BIG-5',
        'SHIFT_JIS'        => 'SJIS-win',
        'SHIFT-JIS'        => 'SJIS-win',
        'X-SJIS'           => 'SJIS-win',
        'MS932'            => 'SJIS-win',
        'WINDOWS-31J'      => 'SJIS-win',
        'CP932'            => 'SJIS-win',
    ];

    return $aliases[$cs] ?? $cs;
}

/**
 * Checks whether PHP mbstring recognizes the given encoding (including aliases) without throwing ValueError.
 */
function isMbEncodingSupported(string $encoding): bool {
    static $supportedMap = null;
    if ($supportedMap === null) {
        $supportedMap = [];
        if (function_exists('mb_list_encodings')) {
            foreach (mb_list_encodings() as $enc) {
                $supportedMap[strtoupper($enc)] = true;
                if (function_exists('mb_encoding_aliases')) {
                    try {
                        foreach (@mb_encoding_aliases($enc) as $alias) {
                            $supportedMap[strtoupper($alias)] = true;
                        }
                    } catch (Throwable $e) {
                        // Ignore encoding without aliases
                    }
                }
            }
        }
    }
    return isset($supportedMap[strtoupper($encoding)]);
}

/**
 * Safely converts an arbitrary email payload from a declared MIME charset to valid UTF-8.
 */
function convertEmailTextToUtf8(string $text, string $declaredCharset): string {
    if ($text === '') return '';
    $charset = normalizeMailCharsetName($declaredCharset);
    if ($charset === '' || strtoupper($charset) === 'UTF-8') {
        return bmSanitizeUtf8($text);
    }

    if (function_exists('mb_convert_encoding')) {
        if (isMbEncodingSupported($charset)) {
            try {
                $converted = @mb_convert_encoding($text, 'UTF-8', $charset);
                if (is_string($converted) && $converted !== '') {
                    return bmSanitizeUtf8($converted);
                }
            } catch (Throwable $e) {
                // Fall through to iconv / auto-detect fallback
            }
        }
    }

    if (function_exists('iconv')) {
        $converted = @iconv($charset, 'UTF-8//IGNORE', $text);
        if (is_string($converted) && $converted !== '') {
            return bmSanitizeUtf8($converted);
        }
    }

    if (function_exists('mb_detect_encoding') && function_exists('mb_convert_encoding')) {
        try {
            $detected = @mb_detect_encoding($text, ['UTF-8', 'Windows-1252', 'ISO-8859-1', 'UHC', 'EUC-KR', 'GB18030', 'BIG-5', 'SJIS-win'], true);
            if ($detected && strtoupper($detected) !== 'UTF-8') {
                $converted = @mb_convert_encoding($text, 'UTF-8', $detected);
                if (is_string($converted) && $converted !== '') {
                    return bmSanitizeUtf8($converted);
                }
            }
        } catch (Throwable $e) {
            // Fall through to UTF-8 sanitizer
        }
    }

    return bmSanitizeUtf8($text);
}

/**
 * Decodes MIME-encoded email headers safely to UTF-8.
 */
function decodeMimeHeaderText($value) {
    $raw = (string)$value;
    if ($raw === '') return '';

    // Normalize legacy encoded-word charset tags (e.g. =?ks_c_5601-1987?B?...?=) so iconv/mbstring decode them properly
    $normalized = preg_replace_callback('/=\?([^?]+)\?/i', function ($m) {
        $mapped = normalizeMailCharsetName($m[1]);
        if (strtoupper($mapped) === 'UHC') $mapped = 'CP949';
        return '=?' . $mapped . '?';
    }, $raw);
    if (!is_string($normalized) || $normalized === '') {
        $normalized = $raw;
    }

    if (function_exists('iconv_mime_decode')) {
        $decoded = @iconv_mime_decode($normalized, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if ($decoded !== false) return trim(bmSanitizeUtf8($decoded));
    }
    if (function_exists('mb_decode_mimeheader')) {
        try {
            return trim(bmSanitizeUtf8((string)@mb_decode_mimeheader($normalized)));
        } catch (Throwable $e) {
            // Fall back to imap_utf8 below
        }
    }
    return trim(bmSanitizeUtf8((string)@imap_utf8($normalized)));
}

/**
 * Decodes an IMAP part payload according to transfer encoding and converts charset to UTF-8.
 */
function decodeImapPartPayload($raw, $encoding, $params = []) {
    $text = (string)$raw;
    if ((int)$encoding === 3) {
        $decoded = base64_decode($text, true);
        if ($decoded !== false) $text = $decoded;
    } elseif ((int)$encoding === 4) {
        $text = quoted_printable_decode($text);
    }

    $charset = 'UTF-8';
    foreach ($params as $p) {
        if (isset($p->attribute) && strtolower($p->attribute) === 'charset' && !empty($p->value)) {
            $charset = (string)$p->value;
            break;
        }
    }
    return convertEmailTextToUtf8($text, $charset);
}

// Hostinger Mail Settings (supports both sales@ and info@ mailboxes)
$mailHost = defined('MAIL_IMAP_HOST') ? MAIL_IMAP_HOST : 'imap.hostinger.com';
$mailPort = defined('MAIL_IMAP_PORT') ? MAIL_IMAP_PORT : 993;

$activeBoxes = array_values(array_filter($allMailboxes, function ($box) {
    return !empty($box['user']) && !empty($box['pass']);
}));

if (empty($activeBoxes)) {
    bmSyncSendJson([
        'success' => true,
        'synced_count' => 0,
        'synced_inbound' => 0,
        'synced_sent' => 0,
        'message' => 'Hostinger email password not yet saved. Configure MAIL_IMAP_PASS / INFO_MAIL_PASS secrets or Mail Settings.'
    ]);
}

$syncedInbound = 0;
$syncedSent = 0;
$syncedBoxLabels = [];
$warnings = [];
$ownAddresses = array_map(function ($b) {
    return strtolower(trim($b['user']));
}, $allMailboxes);

$mineralKeywords = [
    'chromite'     => 'Chromite Ore',
    'barite'       => 'Barite',
    'iron'         => 'Iron Ore',
    'copper'       => 'Copper Ore',
    'antimony'     => 'Antimony',
    'stibnite'     => 'Antimony',
    'fluor'        => 'Fluorspar',
    'magnesite'    => 'Magnesite',
    'bauxite'      => 'Bauxite Ore',
    'manganese'    => 'Manganese Ore',
    'lead'         => 'Lead & Zinc Ore',
    'zinc'         => 'Lead & Zinc Ore',
    'marble'       => 'Marble (Balochistan & Iranian)',
    'travertine'   => 'Travertine',
    'pietra'       => 'Pietra Grey Marble',
    'persian silk' => 'Persian Silk Marble',
    'tundra grey'  => 'Persian Silk Marble',
    'silver steam' => 'Marble (Balochistan & Iranian)',
    'sorange'      => 'Sorange-Degari Coal',
    'degari'       => 'Sorange-Degari Coal',
    'mach'         => 'Mach-Anjira Coal',
    'anjira'       => 'Mach-Anjira Coal',
    'coal'         => 'Sorange-Degari Coal',
    'gypsum'       => 'Gypsum Ore',
    'phosphate'    => 'Phosphate Rock',
];

$isManual  = isset($_GET['manual']) && $_GET['manual'] === '1';
$sinceDate = date("j-M-Y", strtotime($isManual ? "-14 days" : "-3 days"));
$autoCooldownFile = sys_get_temp_dir() . '/bm_imap_last_auto_sync.json';
if (!$isManual && is_file($autoCooldownFile)) {
    $cdData = @json_decode((string)@file_get_contents($autoCooldownFile), true);
    if (is_array($cdData) && !empty($cdData['ts']) && (time() - (int)$cdData['ts']) < 120) {
        bmSyncSendJson([
            'success'          => true,
            'skipped_cooldown' => true,
            'synced_count'     => 0,
            'synced_inbound'   => 0,
            'synced_sent'      => 0,
            'warnings'         => [],
            'message'          => 'Mailboxes recently synced.',
        ]);
    }
}
@file_put_contents($autoCooldownFile, json_encode(['ts' => time()]));

/**
 * Prevents repeated background IMAP login storms when Hostinger blocks or rejects a mailbox.
 */
function getImapBackoffFile($mailUser) {
    return sys_get_temp_dir() . '/bm_imap_backoff_' . md5(strtolower(trim((string)$mailUser))) . '.json';
}

function getImapBackoffState($mailUser) {
    $file = getImapBackoffFile($mailUser);
    if (!is_file($file)) return null;
    $data = @json_decode((string)@file_get_contents($file), true);
    if (!is_array($data) || empty($data['until'])) return null;
    if ((int)$data['until'] <= time()) {
        @unlink($file);
        return null;
    }
    return $data;
}

function setImapBackoffState($mailUser, $seconds, $reason) {
    $file = getImapBackoffFile($mailUser);
    @file_put_contents($file, json_encode([
        'until'  => time() + (int)$seconds,
        'reason' => (string)$reason,
    ]));
}

function clearImapBackoffState($mailUser) {
    $file = getImapBackoffFile($mailUser);
    if (is_file($file)) @unlink($file);
}

try {
foreach ($activeBoxes as $box) {
    $mailUser = $box['user'];
    $mailPass = $box['pass'];

    $backoff = getImapBackoffState($mailUser);
    if ($backoff !== null && !$isManual) {
        // Skip background auto-sync while mailbox is in cooldown so Hostinger does not extend IP/tuple lockout
        continue;
    }

    $syncedBoxLabels[] = $mailUser;

    // ------------------------------------------
    // PASS 1: SCAN INBOX (Recent 14 days, deduped by Message-ID)
    // Ensures emails already opened on phone/Webmail still land cleanly in Admin
    // ------------------------------------------
    $inboxPath = "{" . $mailHost . ":" . $mailPort . "/imap/ssl/novalidate-cert}INBOX";
    $inboxStream = @imap_open($inboxPath, $mailUser, $mailPass);

    if (!$inboxStream) {
        $lastErr = function_exists('imap_last_error') ? imap_last_error() : 'Connection failed';
        if (function_exists('imap_errors')) @imap_errors();
        if (function_exists('imap_alerts')) @imap_alerts();
        $errText = $lastErr ?: 'Unable to connect to IMAP INBOX';

        // Back off for 15 minutes on auth failure / temporary blacklist and DO NOT hammer PASS 2 Sent folders
        if (preg_match('/blacklisted|authenticate|login\s*failed|auth/i', $errText)) {
            setImapBackoffState($mailUser, 900, $errText);
        }
        $warnings[] = $mailUser . ': ' . $errText;
        logAdminNotification($pdo, 'warning', 'mail_sync', "Mailbox Sync Issue ({$mailUser})", $errText, null, 'email-desk.php', 15);
        continue;
    }

    clearImapBackoffState($mailUser);

    $recentEmails = @imap_search($inboxStream, 'SINCE "' . $sinceDate . '"');
    if ($recentEmails) {
        // Process oldest -> newest so DB auto-increment IDs stay aligned with chronological arrival; cap to latest 40 to prevent gateway timeouts
        sort($recentEmails, SORT_NUMERIC);
        if (count($recentEmails) > 40) {
            $recentEmails = array_slice($recentEmails, -40);
        }
        foreach ($recentEmails as $emailNumber) {
            try {
            $overview = @imap_fetch_overview($inboxStream, $emailNumber, 0);
            $header   = @imap_headerinfo($inboxStream, $emailNumber);
            if (empty($header->from[0]->mailbox) || empty($header->from[0]->host)) {
                continue;
            }

            $fromEmail = strtolower(trim($header->from[0]->mailbox . '@' . $header->from[0]->host));
            if (in_array($fromEmail, $ownAddresses, true) || preg_match('/^(mailer-daemon|postmaster)@/i', $fromEmail)) {
                continue;
            }

            $fromName  = bmSanitizeUtf8(!empty($header->from[0]->personal) ? decodeMimeHeaderText($header->from[0]->personal) : $header->from[0]->mailbox);
            $subject   = bmSanitizeUtf8(!empty($overview[0]->subject) ? decodeMimeHeaderText($overview[0]->subject) : 'Inbound Inquiry');
            $subjectDb = function_exists('mb_substr') ? mb_substr($subject, 0, 250, 'UTF-8') : substr($subject, 0, 250);
            $msgId     = !empty($header->message_id) ? trim($header->message_id) : ('<msg-' . md5($mailUser . '|' . $fromEmail . '|' . $subject . '|' . ($overview[0]->date ?? $emailNumber)) . '>');

            // Strict deduplication across both inquiries and email_messages (with HTML/attachment backfill only when actually missing body or unresolved CIDs)
            $chkInq = $pdo->prepare("SELECT id, message FROM inquiries WHERE email_message_id = ?");
            $chkInq->execute([$msgId]);
            $existingInqRow = $chkInq->fetch(PDO::FETCH_ASSOC);
            $chkMsg = $pdo->prepare("SELECT id, body_text, body_html, attachments FROM email_messages WHERE message_id = ?");
            $chkMsg->execute([$msgId]);
            $existingMsgRow = $chkMsg->fetch(PDO::FETCH_ASSOC);

            if ($existingInqRow || $existingMsgRow) {
                $existingBodyText = trim((string)($existingMsgRow['body_text'] ?? ''));
                $existingBodyHtml = trim((string)($existingMsgRow['body_html'] ?? ''));
                $needsHtmlBackfill = $existingMsgRow && ($existingBodyText === '' || ($existingBodyHtml === '' && strpos($existingBodyText, '[cid:') !== false));
                if ($needsHtmlBackfill) {
                    $parts = extractImapMessageParts($inboxStream, $emailNumber, true);
                    $cleanBody = bmSanitizeUtf8($parts['body_text'] !== '' ? $parts['body_text'] : '(No plain-text message body)');
                    $attJson   = !empty($existingMsgRow['attachments'])
                        ? $existingMsgRow['attachments']
                        : encodeAttachmentsMeta($parts['attachments']);
                    $newHtml   = $existingBodyHtml !== ''
                        ? $existingMsgRow['body_html']
                        : ($parts['body_html'] !== null ? bmSanitizeUtf8($parts['body_html']) : null);

                    $updMsg = $pdo->prepare("UPDATE email_messages SET body_text = ?, body_html = ?, attachments = ? WHERE id = ?");
                    $updMsg->execute([$cleanBody, $newHtml, $attJson, (int)$existingMsgRow['id']]);
                }
                if ($existingInqRow && strpos((string)($existingInqRow['message'] ?? ''), '[cid:') !== false) {
                    $cleanedLeadMsg = bmSanitizeUtf8(cleanEmailPlainText($existingInqRow['message']));
                    $pdo->prepare("UPDATE inquiries SET message = ? WHERE id = ?")->execute([$cleanedLeadMsg, (int)$existingInqRow['id']]);
                }
                continue;
            }

            $parts     = extractImapMessageParts($inboxStream, $emailNumber, true);
            $cleanBody = bmSanitizeUtf8($parts['body_text'] !== '' ? $parts['body_text'] : '(No plain-text message body)');
            $bodyHtml  = $parts['body_html'] !== null ? bmSanitizeUtf8($parts['body_html']) : null;
            $attJson   = encodeAttachmentsMeta($parts['attachments']);

            // Detect mineral
            $detectedMineral = 'General Mineral';
            $fullTextLower = strtolower($subject . ' ' . $cleanBody);
            foreach ($mineralKeywords as $kw => $minName) {
                if (strpos($fullTextLower, $kw) !== false) {
                    $detectedMineral = $minName;
                    break;
                }
            }

            $fullMessage = bmSanitizeUtf8("Subject: " . $subject . "\n\n" . $cleanBody);
            $detectedCountry = detectCountryName('', $fromEmail, '', $fromName, $fullMessage);
            $parsedTs = !empty($header->date) ? strtotime($header->date) : false;
            $receivedAt = date('Y-m-d H:i:s', ($parsedTs !== false && $parsedTs > 0) ? $parsedTs : time());

            // Thread into existing buyer inquiry if email already exists, else create new inquiry
            $existStmt = $pdo->prepare("SELECT id FROM inquiries WHERE LOWER(email) = ? ORDER BY id DESC LIMIT 1");
            $existStmt->execute([$fromEmail]);
            $existingLead = $existStmt->fetch(PDO::FETCH_ASSOC);

            if ($existingLead) {
                $inquiryId = (int)$existingLead['id'];
                $note = "[" . date('M d, Y H:i', strtotime($receivedAt)) . "] Inbound reply received in " . $mailUser . "\nSubject: " . $subjectDb . "\n-------------------\n";
                $upLead = $pdo->prepare("UPDATE inquiries SET internal_notes = CONCAT(?, COALESCE(internal_notes, '')) WHERE id = ?");
                $upLead->execute([$note, $inquiryId]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO inquiries 
                    (buyer_name, email, country, inquiry_type, source, email_message_id, mineral_type, message, status, created_at) 
                    VALUES (?, ?, ?, 'Email Inbound', ?, ?, ?, ?, 'New', ?)");
                $stmt->execute([$fromName, $fromEmail, $detectedCountry, $mailUser, $msgId, $detectedMineral, $fullMessage, $receivedAt]);
                $inquiryId = (int)$pdo->lastInsertId();
            }

            // Always archive into email_messages so Email Desk & 360° Dossier show rich HTML, CID images & attachments
            $emStmt = $pdo->prepare("INSERT INTO email_messages
                (inquiry_id, direction, from_email, to_email, subject, body_text, body_html, attachments, status, message_id, sent_at)
                VALUES (?, 'inbound', ?, ?, ?, ?, ?, ?, 'Received', ?, ?)");
            $emStmt->execute([$inquiryId, $fromEmail, $mailUser, $subjectDb, $cleanBody, $bodyHtml, $attJson, $msgId, $receivedAt]);

            logAdminNotification(
                $pdo,
                'info',
                'inbound_email',
                "New Email in {$mailUser}",
                "{$fromName} ({$fromEmail}) — {$subjectDb}",
                $inquiryId,
                'dashboard.php',
                0,
                $receivedAt
            );

            $syncedInbound++;
            } catch (Throwable $msgErr) {
                $warnings[] = $mailUser . ' (msg #' . $emailNumber . '): ' . $msgErr->getMessage();
            }
        }
    }

    // ------------------------------------------
    // PASS 2: SCAN INBOX.Sent (Sent Outbound Mailbox via imap_reopen on existing stream)
    // Avoids extra TLS login attempts per cycle while detecting Webmail replies
    // ------------------------------------------
    $sentFolderNames = ['INBOX.Sent', 'Sent', 'Sent Items', 'INBOX/Sent'];
    $sentStream = false;

    foreach ($sentFolderNames as $folder) {
        $sentPath = "{" . $mailHost . ":" . $mailPort . "/imap/ssl/novalidate-cert}" . $folder;
        if (@imap_reopen($inboxStream, $sentPath)) {
            $sentStream = $inboxStream;
            break;
        }
    }

    if ($sentStream) {
        $recentSent = @imap_search($sentStream, 'SINCE "' . $sinceDate . '"');

        if ($recentSent) {
            sort($recentSent, SORT_NUMERIC);
            if (count($recentSent) > 40) {
                $recentSent = array_slice($recentSent, -40);
            }
            foreach ($recentSent as $sentMsgNo) {
                try {
                $header = @imap_headerinfo($sentStream, $sentMsgNo);
                if (empty($header->to[0]->mailbox) || empty($header->to[0]->host)) continue;

                $toEmail = strtolower(trim($header->to[0]->mailbox . '@' . $header->to[0]->host));
                $msgId   = !empty($header->message_id) ? trim($header->message_id) : ('<sent-' . md5($mailUser . '|' . $toEmail . '|' . ($header->date ?? $sentMsgNo)) . '>');
                $subject = bmSanitizeUtf8(!empty($header->subject) ? decodeMimeHeaderText($header->subject) : 'Export Reply');
                $subjectDb = function_exists('mb_substr') ? mb_substr($subject, 0, 250, 'UTF-8') : substr($subject, 0, 250);
                $parsedSentTs = !empty($header->date) ? strtotime($header->date) : false;
                $sentTs  = ($parsedSentTs !== false && $parsedSentTs > 0) ? $parsedSentTs : time();
                $sentDate = date('M d, Y H:i', $sentTs);
                $sentAtSql = date('Y-m-d H:i:s', $sentTs);

                // Find matching open inquiry in database
                $matchStmt = $pdo->prepare("SELECT id, status, buyer_name FROM inquiries WHERE LOWER(email) = ? ORDER BY id DESC LIMIT 1");
                $matchStmt->execute([$toEmail]);
                $inquiry = $matchStmt->fetch(PDO::FETCH_ASSOC);

                if ($inquiry) {
                    $chkMsg = $pdo->prepare("SELECT id, body_text, body_html, attachments FROM email_messages WHERE message_id = ?");
                    $chkMsg->execute([$msgId]);
                    $existingSentRow = $chkMsg->fetch(PDO::FETCH_ASSOC);

                    if ($inquiry['status'] === 'New') {
                        $note = "[" . $sentDate . "] Replied via Hostinger Webmail (" . $mailUser . ") to " . $toEmail . "\nSubject: " . $subjectDb . "\n-------------------\n";
                        $up = $pdo->prepare("UPDATE inquiries SET status = 'Contacted', internal_notes = CONCAT(?, COALESCE(internal_notes, '')) WHERE id = ?");
                        $up->execute([$note, $inquiry['id']]);
                        $syncedSent++;
                    }

                    if (!$existingSentRow) {
                        $sentParts = extractImapMessageParts($sentStream, $sentMsgNo, true);
                        $log = $pdo->prepare("INSERT INTO email_messages 
                            (inquiry_id, direction, from_email, to_email, subject, body_text, body_html, attachments, status, message_id, sent_at) 
                            VALUES (?, 'outbound', ?, ?, ?, ?, ?, ?, 'Sent', ?, ?)");
                        $log->execute([
                            $inquiry['id'],
                            $mailUser,
                            $toEmail,
                            $subjectDb,
                            bmSanitizeUtf8($sentParts['body_text']),
                            $sentParts['body_html'] !== null ? bmSanitizeUtf8($sentParts['body_html']) : null,
                            encodeAttachmentsMeta($sentParts['attachments']),
                            $msgId,
                            $sentAtSql
                        ]);
                    } elseif (trim((string)($existingSentRow['body_text'] ?? '')) === '' && trim((string)($existingSentRow['body_html'] ?? '')) === '') {
                        $sentParts = extractImapMessageParts($sentStream, $sentMsgNo, true);
                        $attJson   = !empty($existingSentRow['attachments'])
                            ? $existingSentRow['attachments']
                            : encodeAttachmentsMeta($sentParts['attachments']);
                        $pdo->prepare("UPDATE email_messages SET body_text = ?, body_html = ?, attachments = ? WHERE id = ?")
                            ->execute([
                                bmSanitizeUtf8($sentParts['body_text']),
                                $sentParts['body_html'] !== null ? bmSanitizeUtf8($sentParts['body_html']) : null,
                                $attJson,
                                (int)$existingSentRow['id']
                            ]);
                    }
                }
                } catch (Throwable $sentErr) {
                    $warnings[] = $mailUser . ' (sent #' . $sentMsgNo . '): ' . $sentErr->getMessage();
                }
            }
        }
    }

    @imap_close($inboxStream);
    if (function_exists('imap_errors')) @imap_errors();
    if (function_exists('imap_alerts')) @imap_alerts();
}
} catch (Throwable $e) {
    bmSyncSendJson([
        'success' => false,
        'error'   => 'Mail sync exception: ' . $e->getMessage(),
    ], 500);
}

$totalSynced = $syncedInbound + $syncedSent;
bmSyncSendJson([
    'success' => true,
    'synced_count' => $totalSynced,
    'synced_inbound' => $syncedInbound,
    'synced_sent' => $syncedSent,
    'mailboxes' => $syncedBoxLabels,
    'warnings' => $warnings,
    'message' => "Hostinger Two-Way Sync Complete (" . implode(', ', $syncedBoxLabels) . "): {$syncedInbound} new inbound email(s) synced; {$syncedSent} webmail reply update(s)."
]);
