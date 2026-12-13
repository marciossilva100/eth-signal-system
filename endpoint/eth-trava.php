<?php
/**
 * Trava de operação: impede que dois robôs (dois PCs) operem o mesmo sinal.
 * Vai na mesma pasta pública do eth-sinais.php.
 *
 * Uso: POST sinal=<id do sinal>&robo=<nome do PC>  com o cabeçalho  X-Api-Key: <api_key>
 * Resposta: {"ok":true,"dono":"PC"}  → pode operar (primeiro a pedir, ou o mesmo PC pedindo de novo)
 *           {"ok":false,"dono":"OUTRO"} → outro robô já pegou este sinal; não operar.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$base = '/path/to/eth-monitor';
$cfg = require $base . '/config.php';

$key = (string) ($cfg['api_key'] ?? '');
$given = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
if ($key === '' || !hash_equals($key, $given)) {
    http_response_code(403);
    exit('{"error":"forbidden"}');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('{"error":"use POST"}');
}

$sinal = substr(trim((string) ($_POST['sinal'] ?? '')), 0, 100);
$robo = substr(trim((string) ($_POST['robo'] ?? '')), 0, 60);
if ($sinal === '' || $robo === '') {
    http_response_code(400);
    exit('{"error":"faltou sinal ou robo"}');
}

$dataDir = rtrim($cfg['data_dir'] ?? ($base . '/data'), '/');
$f = "$dataDir/travas.json";
$h = fopen($f, 'c+');
if (!$h || !flock($h, LOCK_EX)) {
    http_response_code(500);
    exit('{"error":"trava indisponivel"}');
}
$travas = json_decode((string) stream_get_contents($h), true);
if (!is_array($travas)) $travas = [];

$agora = time();
$travas = array_filter($travas, fn($t) => is_array($t) && ($t['t'] ?? 0) > $agora - 3 * 86400);  // guarda 3 dias

if (isset($travas[$sinal])) {
    $dono = (string) $travas[$sinal]['robo'];
} else {
    $dono = $robo;
    $travas[$sinal] = ['robo' => $robo, 't' => $agora];
    ftruncate($h, 0);
    rewind($h);
    fwrite($h, json_encode($travas, JSON_UNESCAPED_UNICODE));
    fflush($h);
}
flock($h, LOCK_UN);
fclose($h);

echo json_encode(['ok' => $dono === $robo, 'dono' => $dono], JSON_UNESCAPED_UNICODE);
