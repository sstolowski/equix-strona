<?php
// Formularz kontaktowy equix.pl – wysyła zgłoszenie e-mailem.
// Hasło skrzynki (i ewentualnie inny odbiorca) w pliku equix-kontakt.php na serwerze WebH (folder strony albo katalog domowy),
// poza katalogiem strony i poza repozytorium:
//   <?php return ['haslo' => 'HASLO_DO_info@equix.pl'];
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function koniec($ok, $kod = 200) { http_response_code($kod); echo json_encode(['ok' => $ok]); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') koniec(false, 405);

// Domyślnie zgłoszenia idą na skrzynkę firmową (adres złożony z części, żeby nie łapały go proste roboty).
// Plik equix-kontakt.php w katalogu domowym serwera, jeśli istnieje, nadpisuje te ustawienia.
$domyslny = 'info' . '@' . 'equix' . '.pl';
$cfg = ['do' => $domyslny, 'od' => $domyslny];
// plik z hasłem: w folderze strony albo w katalogu domowym (PHP nic z niego nie wyświetla)
foreach ([__DIR__, dirname(__DIR__, 2)] as $kat) { $cfgPlik = $kat . '/equix-kontakt.php'; if (is_file($cfgPlik)) break; }
if (is_file($cfgPlik)) { $c = require $cfgPlik; if (is_array($c)) $cfg = array_merge($cfg, $c); }
if (empty($cfg['do']) || !filter_var($cfg['do'], FILTER_VALIDATE_EMAIL)) koniec(false, 500);
$od = filter_var($cfg['od'] ?? '', FILTER_VALIDATE_EMAIL) ? $cfg['od'] : $domyslny;

// bot wypełnił ukryte pole – udajemy sukces, nic nie wysyłamy
if (!empty($_POST['pole-bot'])) koniec(true);
// wysłane szybciej niż 3 s od otwarcia strony (albo bez pomiaru) – bot, udajemy sukces
if ((int)($_POST['ms'] ?? 0) < 3000) koniec(true);

// prosty limit: najwyżej 5 wysłanych wiadomości z jednego adresu IP na godzinę (nieudane próby się nie liczą)
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$limitPlik = sys_get_temp_dir() . '/equix-kontakt-' . md5($ip);
$czasy = array_filter(explode(',', @file_get_contents($limitPlik) ?: ''), fn($t) => $t && $t > time() - 3600);
if (count($czasy) >= 5) koniec(false, 429);

function pole($n, $max = 200) {
  $v = trim((string)($_POST[$n] ?? ''));
  $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
  return mb_substr($v, 0, $max);
}

$tematy = ['trening' => 'Trening jeździecki', 'aplikacja' => 'Aplikacja lub automatyzacja', 'engineering' => 'Logistyka', 'inne' => 'Inne'];
$temat = $tematy[pole('temat', 20)] ?? 'Inne';
$imie = pole('imie', 120);
$kontakt = pole('kontakt', 120);
$wiad = pole('wiadomosc', 5000);

if ($imie === '' || $kontakt === '') koniec(false, 400);
if ($temat === 'Inne' && mb_strlen($wiad) < 6) koniec(false, 400);

$pytania = ['poziom' => 'Poziom', 'cel' => 'Cel', 'miejsce' => 'Miejsce', 'czego' => 'Czego dotyczy', 'osoby' => 'Ile osób', 'termin-a' => 'Kiedy zacząć', 'zakres' => 'Zakres', 'skala' => 'Skala', 'termin-e' => 'Kiedy zacząć'];
$h = fn($t) => htmlspecialchars($t, ENT_QUOTES, 'UTF-8');
$wiersze = ['Temat' => $temat, 'Imię i nazwisko' => $imie, 'E-mail lub telefon' => $kontakt];
foreach ($pytania as $k => $etykieta) { $v = pole($k, 80); if ($v !== '') $wiersze[$etykieta] = $v; }
$tresc = '<div style="font:16px/1.5 -apple-system,Segoe UI,Arial,sans-serif;color:#14213D">';
foreach ($wiersze as $k => $v) $tresc .= '<b>' . $h($k) . ':</b> ' . $h($v) . '<br>';
if ($wiad !== '') $tresc .= '<p><b>Wiadomość:</b><br>' . nl2br($h($wiad)) . '</p>';
// przyciski do szybkiej odpowiedzi: telefon → Zadzwoń i SMS, e-mail → Odpowiedz
$btn = fn($href, $txt) => '<a href="' . $h($href) . '" style="display:inline-block;margin:16px 8px 0 0;padding:10px 18px;border-radius:10px;background:#5CC4A4;color:#14213D;font-weight:700;text-decoration:none">' . $txt . '</a>';
$cyfry = preg_replace('/[^\d+]/', '', $kontakt);
if (filter_var($kontakt, FILTER_VALIDATE_EMAIL)) $tresc .= '<div>' . $btn('mailto:' . $kontakt, 'Odpowiedz') . '</div>';
elseif (strlen(preg_replace('/\D/', '', $cyfry)) >= 9) $tresc .= '<div>' . $btn('tel:' . $cyfry, 'Zadzwoń') . $btn('sms:' . $cyfry, 'SMS') . '</div>';
$tresc .= '<p style="color:#8A93A6;font-size:13px">Wysłano z formularza na equix.pl</p></div>';

$naglowki = [
  'From: EQUIX formularz <' . $od . '>',
  'Content-Type: text/html; charset=UTF-8',
  'Content-Transfer-Encoding: base64',
];
if (filter_var($kontakt, FILTER_VALIDATE_EMAIL)) $naglowki[] = 'Reply-To: ' . $kontakt;

$tytul = '=?UTF-8?B?' . base64_encode('Zapytanie z equix.pl – ' . $temat . ' – ' . $imie) . '?=';
// Wysyłka przez serwer pocztowy WebH z logowaniem (hasło skrzynki tylko w pliku na serwerze).
function smtpWyslij($cfg, $od, $do, $tytul, $tresc, $naglowki) {
  $host = $cfg['smtp'] ?? 'smtp.webh.email';
  $s = @stream_socket_client('ssl://' . $host . ':465', $en, $es, 15);
  if (!$s) { $GLOBALS['blad'] = "polaczenie z $host: $es"; return false; }
  stream_set_timeout($s, 15);
  $czytaj = function () use ($s) { $o = ''; while (($l = fgets($s, 515)) !== false) { $o .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $o; };
  $kmd = function ($c, $kod) use ($s, $czytaj) { if ($c !== null) fwrite($s, $c . "\r\n"); $o = $czytaj(); if (strncmp($o, (string)$kod, 3) === 0) return true; $GLOBALS['blad'] = 'serwer: ' . trim($o); return false; };
  $ok = $kmd(null, 220) && $kmd('EHLO equix.pl', 250) && $kmd('AUTH LOGIN', 334)
     && $kmd(base64_encode($cfg['login'] ?? $od), 334) && $kmd(base64_encode($cfg['haslo']), 235)
     && $kmd('MAIL FROM:<' . $od . '>', 250) && $kmd('RCPT TO:<' . $do . '>', 250) && $kmd('DATA', 354);
  if ($ok) {
    $wiad = 'To: <' . $do . ">\r\n" . 'Subject: ' . $tytul . "\r\n" . 'Date: ' . date('r') . "\r\n" . 'MIME-Version: 1.0' . "\r\n" . implode("\r\n", $naglowki) . "\r\n\r\n";
    $wiad .= rtrim(chunk_split(base64_encode($tresc), 76, "\r\n"));
    $ok = $kmd($wiad . "\r\n.", 250);
  }
  @fwrite($s, "QUIT\r\n"); fclose($s);
  return $ok;
}
// WebH wyłącza mail(), więc bez hasła nie ma jak wysłać
$wyslano = !empty($cfg['haslo']) && smtpWyslij($cfg, $od, $cfg['do'], $tytul, $tresc, $naglowki);
if ($wyslano) { $czasy[] = time(); @file_put_contents($limitPlik, implode(',', $czasy)); }
// powód błędu (bez hasła) do pliku w katalogu domowym, niewidocznego z internetu
if (!$wyslano) @file_put_contents(dirname(__DIR__, 2) . '/equix-blad.txt', date('c') . ' ' . (empty($cfg['haslo']) ? 'brak pliku equix-kontakt.php z haslem' : ($GLOBALS['blad'] ?? 'nieznany')) . "\n", FILE_APPEND);
koniec($wyslano, $wyslano ? 200 : 500);
