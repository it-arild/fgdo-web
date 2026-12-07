<?php
/**
 * Interesseskjema for www.fgdo.no
 * Tar imot skjemaet og sender det som e-post via Uniweb sin SMTP-server.
 * Krever bare PHP (7.4 eller nyere) med OpenSSL. Ingen ekstra biblioteker.
 *
 * Innstillinger (server, brukernavn, passord) ligger i config.php.
 */

declare(strict_types=1);

$cfg = require __DIR__ . '/config.php';

// ---------------------------------------------------------------
// Hjelpefunksjoner
// ---------------------------------------------------------------

function tilbake(array $cfg, string $status): void
{
    $neste = (string)($_POST['_next'] ?? '');
    $host  = strtolower((string)parse_url($neste, PHP_URL_HOST));
    if ($neste === '' || !in_array($host, $cfg['tillatte_domener'], true)) {
        $neste = $cfg['standard_side'];
    }
    $neste = strtok($neste, '?#');
    header('Location: ' . $neste . '?' . $status, true, 303);
    exit;
}

function rens(string $s, int $maks): string
{
    $s = str_replace(["\r\n", "\r"], "\n", trim($s));
    $s = preg_replace('/[^\P{C}\n]/u', '', $s) ?? '';   // fjern kontrolltegn unntatt linjeskift
    return mb_substr($s, 0, $maks);
}

function enlinje(string $s, int $maks): string
{
    return rens(str_replace("\n", ' ', $s), $maks);
}

function smtp_les($fp): string
{
    $svar = '';
    while (($linje = fgets($fp, 515)) !== false) {
        $svar .= $linje;
        if (strlen($linje) < 4 || $linje[3] === ' ') {
            break;
        }
    }
    return $svar;
}

function smtp_kommando($fp, string $kommando, array $forventet, ?string $etikett = null): string
{
    if ($kommando !== '') {
        fwrite($fp, $kommando . "\r\n");
    }
    $svar = smtp_les($fp);
    $kode = (int)substr($svar, 0, 3);
    if (!in_array($kode, $forventet, true)) {
        throw new RuntimeException('SMTP-feil etter "' . ($etikett ?? strtok($kommando, ' ')) . '": ' . trim($svar));
    }
    return $svar;
}

function smtp_send(array $s, string $til, string $emne, string $tekst, ?string $svarTil): void
{
    $prefiks = $s['sikkerhet'] === 'ssl' ? 'ssl://' : 'tcp://';
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $fp = @stream_socket_client($prefiks . $s['server'] . ':' . $s['port'], $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        throw new RuntimeException("Får ikke kontakt med SMTP-serveren: $errstr ($errno)");
    }
    stream_set_timeout($fp, 20);

    $vert = $_SERVER['SERVER_NAME'] ?? 'fgdo.no';
    smtp_kommando($fp, '', [220]);
    smtp_kommando($fp, 'EHLO ' . $vert, [250]);
    if ($s['sikkerhet'] === 'tls') {
        smtp_kommando($fp, 'STARTTLS', [220]);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
            throw new RuntimeException('STARTTLS mislyktes');
        }
        smtp_kommando($fp, 'EHLO ' . $vert, [250]);
    }
    smtp_kommando($fp, 'AUTH LOGIN', [334]);
    smtp_kommando($fp, base64_encode($s['brukernavn']), [334], 'brukernavn');
    smtp_kommando($fp, base64_encode($s['passord']), [235], 'passord (feil brukernavn eller passord?)');
    smtp_kommando($fp, 'MAIL FROM:<' . $s['fra_adresse'] . '>', [250]);
    smtp_kommando($fp, 'RCPT TO:<' . $til . '>', [250, 251]);
    smtp_kommando($fp, 'DATA', [354]);

    $koding = fn(string $t) => '=?UTF-8?B?' . base64_encode($t) . '?=';
    $hoder = [
        'Date: ' . date('r'),
        'From: ' . $koding($s['fra_navn']) . ' <' . $s['fra_adresse'] . '>',
        'To: <' . $til . '>',
        'Subject: ' . $koding($emne),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($s['fra_adresse'], '@'), 1) . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];
    if ($svarTil) {
        $hoder[] = 'Reply-To: <' . $svarTil . '>';
    }
    $melding = implode("\r\n", $hoder) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($tekst), 76, "\r\n")) . "\r\n";
    fwrite($fp, $melding . ".\r\n");
    smtp_kommando($fp, '', [250]);
    smtp_kommando($fp, 'QUIT', [221]);
    fclose($fp);
}

// ---------------------------------------------------------------
// Kontroller forespørselen
// ---------------------------------------------------------------

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ' . $cfg['standard_side'], true, 303);
    exit;
}

// Bare godta innsending fra egne sider
$opphav = (string)($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
$opphavVert = strtolower((string)parse_url($opphav, PHP_URL_HOST));
if ($opphav !== '' && !in_array($opphavVert, $cfg['tillatte_domener'], true)) {
    tilbake($cfg, 'feil=1');
}

// Skjult felt som bare roboter fyller ut: lat som alt gikk bra
if (trim((string)($_POST['_honey'] ?? '')) !== '') {
    tilbake($cfg, 'sendt=1');
}

// Enkel sperre: maks antall innsendinger per IP per time
$ip  = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? 'ukjent');
$fil = sys_get_temp_dir() . '/fgdo-skjema-' . hash('sha256', $ip);
$tider = array_filter(
    is_file($fil) ? (array)json_decode((string)file_get_contents($fil), true) : [],
    fn($t) => is_int($t) && $t > time() - 3600
);
if (count($tider) >= $cfg['maks_per_time']) {
    tilbake($cfg, 'feil=2');
}

// ---------------------------------------------------------------
// Les og sjekk feltene
// ---------------------------------------------------------------

$navn      = enlinje((string)($_POST['navn'] ?? ''), 120);
$adresse   = enlinje((string)($_POST['adresse'] ?? ''), 200);
$postnr    = enlinje((string)($_POST['postnr'] ?? ''), 4);
$sted      = enlinje((string)($_POST['sted'] ?? ''), 100);
$telefon   = enlinje((string)($_POST['telefon'] ?? ''), 30);
$epost     = enlinje((string)($_POST['epost'] ?? ''), 200);
$kommentar = rens((string)($_POST['kommentar'] ?? ''), 5000);

$gyldig = $navn !== ''
    && $telefon !== '' && preg_match('/^[0-9 +()\-]{5,30}$/', $telefon)
    && ($postnr === '' || preg_match('/^[0-9]{4}$/', $postnr))
    && ($epost === '' || filter_var($epost, FILTER_VALIDATE_EMAIL));
if (!$gyldig) {
    tilbake($cfg, 'feil=1');
}

$tekst = "Nytt interesseskjema fra www.fgdo.no\n"
       . str_repeat('=', 40) . "\n\n"
       . "Navn:      $navn\n"
       . "Adresse:   $adresse\n"
       . "Postnr.:   $postnr\n"
       . "Sted:      $sted\n"
       . "Telefon:   $telefon\n"
       . "E-post:    $epost\n\n"
       . "Kommentar:\n" . ($kommentar !== '' ? $kommentar : '(ingen)') . "\n\n"
       . str_repeat('-', 40) . "\n"
       . 'Sendt ' . date('d.m.Y \k\l. H:i') . "\n";

try {
    smtp_send($cfg['smtp'], $cfg['mottaker'], 'Interesseskjema: ' . $navn, $tekst, $epost !== '' ? $epost : null);
} catch (Throwable $e) {
    error_log('[fgdo-skjema] ' . $e->getMessage());
    tilbake($cfg, 'feil=3');
}

$tider[] = time();
@file_put_contents($fil, json_encode(array_values($tider)), LOCK_EX);

tilbake($cfg, 'sendt=1');
