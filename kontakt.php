<?php
// Formularz kontaktowy equix.pl – wysyła zgłoszenie e-mailem.
// Opcjonalnie inny odbiorca: plik equix-kontakt.php w katalogu domowym na serwerze WebH (poza katalogiem strony):
//   <?php return ['do' => 'inny@adres.pl'];
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function koniec($ok, $kod = 200) { http_response_code($kod); echo json_encode(['ok' => $ok]); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') koniec(false, 405);

// Domyślnie zgłoszenia idą na skrzynkę firmową (adres złożony z części, żeby nie łapały go proste roboty).
// Plik equix-kontakt.php w katalogu domowym serwera, jeśli istnieje, nadpisuje te ustawienia.
$domyslny = 'info' . '@' . 'equix' . '.pl';
$cfg = ['do' => $domyslny, 'od' => $domyslny];
$cfgPlik = dirname(__DIR__, 2) . '/equix-kontakt.php';
if (is_file($cfgPlik)) { $c = require $cfgPlik; if (is_array($c)) $cfg = array_merge($cfg, $c); }
if (empty($cfg['do']) || !filter_var($cfg['do'], FILTER_VALIDATE_EMAIL)) koniec(false, 500);
$od = filter_var($cfg['od'] ?? '', FILTER_VALIDATE_EMAIL) ? $cfg['od'] : $domyslny;

// bot wypełnił ukryte pole – udajemy sukces, nic nie wysyłamy
if (!empty($_POST['pole-bot'])) koniec(true);

// prosty limit: najwyżej 5 wiadomości z jednego adresu IP na godzinę
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$limitPlik = sys_get_temp_dir() . '/equix-kontakt-' . md5($ip);
$czasy = array_filter(explode(',', @file_get_contents($limitPlik) ?: ''), fn($t) => $t && $t > time() - 3600);
if (count($czasy) >= 5) koniec(false, 429);
$czasy[] = time();
@file_put_contents($limitPlik, implode(',', $czasy));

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

$pytania = ['poziom' => 'Poziom', 'cel' => 'Cel', 'miejsce' => 'Miejsce', 'czego' => 'Czego dotyczy', 'osoby' => 'Ile osób', 'zakres' => 'Zakres', 'skala' => 'Skala'];
$tresc = "Temat: $temat\nImię i nazwisko: $imie\nE-mail lub telefon: $kontakt\n";
foreach ($pytania as $k => $etykieta) { $v = pole($k, 80); if ($v !== '') $tresc .= "$etykieta: $v\n"; }
$tresc .= "\nWiadomość:\n" . ($wiad !== '' ? $wiad : '(brak)') . "\n\n--\nWysłano z formularza na equix.pl\n";

$naglowki = [
  'From: EQUIX formularz <' . $od . '>',
  'Content-Type: text/plain; charset=UTF-8',
  'Content-Transfer-Encoding: 8bit',
];
if (filter_var($kontakt, FILTER_VALIDATE_EMAIL)) $naglowki[] = 'Reply-To: ' . $kontakt;

$tytul = '=?UTF-8?B?' . base64_encode('Zapytanie z equix.pl – ' . $temat . ' – ' . $imie) . '?=';
$wyslano = mail($cfg['do'], $tytul, $tresc, implode("\r\n", $naglowki), '-f' . $od);
koniec($wyslano, $wyslano ? 200 : 500);
