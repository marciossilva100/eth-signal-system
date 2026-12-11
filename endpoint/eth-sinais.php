<?php
/**
 * Feed de sinais do Monitor ETH em JSON, para o cliente Python.
 * Vai na pasta pública do (sub)domínio da API (ex.: api.example.com).
 * Lê o config.php e o data/signals.json da pasta do monitor (caminho em $base).
 *
 * Uso: GET /eth-sinais.php  com o cabeçalho  X-Api-Key: <api_key>
 * Teste: POST teste=ACIMA (ou ABAIXO) com a mesma chave cria um sinal só no feed.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Caminho absoluto da pasta do monitor (funciona de qualquer pasta pública do servidor).
$base = '/path/to/eth-monitor';
$cfg = require $base . '/config.php';

$key = (string) ($cfg['api_key'] ?? '');
$given = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
if ($key === '' || !hash_equals($key, $given)) {
    http_response_code(403);
    exit('{"error":"forbidden"}');
}

$dataDir = rtrim($cfg['data_dir'] ?? ($base . '/data'), '/');
$f = "$dataDir/signals.json";
$feed = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
if (!is_array($feed) || !isset($feed['signals'])) $feed = ['signals' => []];

// POST teste=ACIMA|ABAIXO: cria um sinal de teste só no feed (não vai para o Telegram).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $dir = strtoupper((string) ($_POST['teste'] ?? ''));
    if (!in_array($dir, ['ACIMA', 'ABAIXO'], true)) {
        http_response_code(400);
        exit('{"error":"use teste=ACIMA ou teste=ABAIXO"}');
    }
    date_default_timezone_set($cfg['timezone'] ?? 'America/Sao_Paulo');
    $now = time();
    $limite = $now + (int) ($cfg['max_delay_seconds'] ?? 60);
    $feed['signals'][] = [
        'id' => "teste-$now-$dir", 'test' => true, 'symbol' => $cfg['symbol'] ?? 'ETHUSDT', 'direction' => $dir,
        'price' => 0, 'rsi' => 0, 'reasons' => 'sinal de teste',
        'candle_close' => date('c', $now), 'enter_until' => date('c', $limite), 'enter_until_ts' => $limite,
        'expiry_min' => 10, 'expiry' => date('c', $now + 600),
        'stake_percent' => (float) ($cfg['stake_percent'] ?? 0), 'min_payout' => (float) ($cfg['payout_percent'] ?? 80),
        'created_at' => date('c', $now), 'result' => null,
    ];
    $feed['signals'] = array_slice($feed['signals'], -100);
    $feed['updated_at'] = date('c');
    file_put_contents("$f.tmp", json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    rename("$f.tmp", $f);
}
$feed['server_time'] = time();

echo json_encode($feed, JSON_UNESCAPED_UNICODE);
