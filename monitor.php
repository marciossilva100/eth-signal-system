<?php
/**
 * Monitor ETH — servidor de sinais pelo Telegram e feed JSON.
 *
 * Estratégia principal: velas de 5 min (Binance ETHUSDT), RSI — núcleo em estrategia.php; parâmetros no config.php.
 *   ABAIXO: 3 velas verdes seguidas fechadas e RSI > rsi_high no fechamento da 3ª.
 *   ACIMA : 3 velas vermelhas seguidas fechadas e RSI < rsi_low no fechamento da 3ª.
 *   Todos os sinais da sequência são enviados (4ª, 5ª vela... = sinal repetido, operação nova).
 *   Vencimento 10 min; entrada até 1 min após o fechamento.
 *   Histórico de todos os sinais em data/historico_sinais.csv; regra pelo acerto300 com histerese
 *   (config.php → regra_pausa: modo cauteloso abaixo de um limite, volta ao normal acima de outro; tamanho da entrada).
 *   Modo cauteloso: só sinais extremos (config.php → modo_cauteloso) são enviados, como CAUTELOSO, com entrada reduzida;
 *   os demais ficam só no feed como PAUSADO (o cliente não opera).
 *   Refazer o histórico do zero (baixa historico_dias de velas):  php monitor.php --rebuild
 * Reservas opcionais: RSI cruzando níveis e RSI extremo + fechamento fora da Bollinger.
 *
 * Uso (cron a cada minuto):   php monitor.php
 * Testar Telegram e dados:    php monitor.php --test
 * Simulação sem enviar nada:  php monitor.php --dry [--klines=arquivo.json] [--now=TIMESTAMP]
 *
 * Requer PHP 7.4+ com a extensão curl.
 */

declare(strict_types=1);

const TF_MS = 300000; // vela de 5 minutos
const CANDLES_24H = 288; // 288 velas de 5 min = 24h
const KLINES_LIMIT = 500; // velas pedidas à Binance (precisa de 320+ fechadas para o filtro de 24h)
// Colunas do data/historico_sinais.csv (resultado de TODOS os sinais, para o acerto300).
const HIST_COLS = ['data_hora', 'direcao', 'preco_entrada', 'preco_saida', 'resultado', 'operado', 'repetido', 'estado', 'percentual', 'acerto300', 't'];

// ------------------------------------------------------------------ bootstrap

// Cron com php-cgi também conta como linha de comando (não há REQUEST_METHOD).
$isCli = PHP_SAPI === 'cli' || !isset($_SERVER['REQUEST_METHOD']);
$GLOBALS['IS_CLI'] = $isCli;
if (!defined('STDERR')) define('STDERR', fopen('php://output', 'w'));
$argv = $_SERVER['argv'] ?? [];
$configFile = __DIR__ . '/config.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "config.php não encontrado. Copie config.example.php para config.php e preencha.\n");
    exit(1);
}
$cfg = require $configFile;
date_default_timezone_set($cfg['timezone'] ?? 'America/Sao_Paulo');
require __DIR__ . '/estrategia.php';

$opt = ['test' => false, 'dry' => false, 'klines' => null, 'now' => null, 'rebuild' => false];
if ($isCli) {
    foreach (array_slice($argv, 1) as $a) {
        if ($a === '--test') $opt['test'] = true;
        elseif ($a === '--rebuild') $opt['rebuild'] = true;
        elseif ($a === '--dry') $opt['dry'] = true;
        elseif (strpos($a, '--klines=') === 0) $opt['klines'] = substr($a, 9);
        elseif (strpos($a, '--now=') === 0) $opt['now'] = (int) substr($a, 6);
    }
} else {
    // Chamada por URL: exige a senha definida em cron_secret.
    $secret = (string) ($cfg['cron_secret'] ?? '');
    if ($secret === '' || !hash_equals($secret, (string) ($_GET['key'] ?? ''))) {
        http_response_code(403);
        exit('Acesso negado');
    }
    header('Content-Type: text/plain; charset=utf-8');
}

$dataDir = rtrim($cfg['data_dir'] ?? (__DIR__ . '/data'), '/');
if (!is_dir($dataDir) && !mkdir($dataDir, 0750, true) && !is_dir($dataDir)) {
    fwrite(STDERR, "Não foi possível criar a pasta de dados: $dataDir\n");
    exit(1);
}
if (!is_file("$dataDir/.htaccess")) @file_put_contents("$dataDir/.htaccess", "Require all denied\nDeny from all\n");

$GLOBALS['CFG'] = $cfg;
$GLOBALS['OPT'] = $opt;
$GLOBALS['DATA_DIR'] = $dataDir;

// Impede duas execuções ao mesmo tempo.
$lock = fopen("$dataDir/monitor.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    logMsg('INFO', 'Outra execução em andamento; saindo.');
    exit(0);
}

// O cron dispara no segundo 0; espera ~2 s a Binance fechar a vela.
if ($opt['now'] === null && !$opt['test']) {
    $sec = (int) date('s');
    if ($sec < 2) sleep(2 - $sec);
}

$nowMs = $opt['now'] !== null ? $opt['now'] * 1000 : (int) round(microtime(true) * 1000);

try {
    if ($opt['test']) {
        runTest($nowMs);
    } else {
        run($nowMs);
    }
} catch (Throwable $e) {
    logMsg('ERRO', $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    exit(1);
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}

// ------------------------------------------------------------------ ciclo principal

function run(int $nowMs): void
{
    $cfg = $GLOBALS['CFG'];
    $st = loadState();

    rolloverDay($st, $nowMs);
    handleTelegramCommands($st, $nowMs);

    $candles = fetchKlines();
    if ($candles === null) {
        $st['fail_count'] = ($st['fail_count'] ?? 0) + 1;
        if ($st['fail_count'] === (int) ($cfg['binance_alert_after_failures'] ?? 3)) {
            tg("⚠️ <b>Monitor ETH</b>: não consigo buscar dados da Binance há {$st['fail_count']} execuções seguidas. Sinais parados até voltar.");
        }
        saveState($st);
        return;
    }
    if (($st['fail_count'] ?? 0) >= (int) ($cfg['binance_alert_after_failures'] ?? 3)) {
        tg('✅ <b>Monitor ETH</b>: conexão com a Binance voltou.');
    }
    $st['fail_count'] = 0;

    // Só velas já fechadas.
    $closed = closedCandles($candles, $nowMs);
    if (count($closed) < 60) {
        logMsg('AVISO', 'Poucas velas fechadas (' . count($closed) . ').');
        saveState($st);
        return;
    }
    $closes = array_column($closed, 'c');
    $last = $closed[count($closed) - 1];
    $st['last_price'] = $candles[count($candles) - 1]['c'];
    $st['last_rsi7'] = rsiSeries($closes, 7)[count($closes) - 1];
    $st['last_run'] = $nowMs;

    // 0) Histórico de resultados de TODOS os sinais (para o acerto300). Na 1ª vez, monta com ~90 dias da Binance.
    if (!is_file(histFile()) || $GLOBALS['OPT']['rebuild']) {
        if (!histBootstrap($nowMs)) {
            saveState($st);
            return;  // tenta de novo no próximo minuto
        }
        if (($st['last_eval'] ?? null) === null) $st['last_eval'] = $last['t'] - TF_MS;
    }

    // 1) Resultados: histórico de todos os sinais e operações enviadas que venceram.
    histResolver($closed, $nowMs);
    resolveSignals($st, $closed, $nowMs);

    // 2) Novas velas fechadas desde a última avaliação.
    $lastEval = $st['last_eval'] ?? null;
    if ($lastEval === null) {
        $lastEval = $last['t'] - TF_MS; // primeira execução: avalia só a última vela
    }
    $index = [];
    foreach ($closed as $i => $c) $index[$c['t']] = $i;
    $p = est_params($cfg);
    $todos = est_sinais($closed, $p, $ignorados);  // todos os sinais (inclusive repetidos) nas velas buscadas
    $sinalPorT = [];
    foreach ($todos as $s) $sinalPorT[$s['t']] = $s;
    $ignPorFech = [];
    foreach ($ignorados as [$f, $d, $m]) $ignPorFech[$f] = "$d: $m";

    $pending = array_values(array_filter($closed, function ($c) use ($lastEval) {
        return $c['t'] > $lastEval;
    }));
    $missedCount = 0;
    $maxDelay = (int) ($cfg['max_delay_seconds'] ?? 60) * 1000;
    foreach ($pending as $c) {
        $i = $index[$c['t']];
        $closeTime = $c['t'] + TF_MS;
        $age = $nowMs - $closeTime;
        if (isset($ignPorFech[$closeTime]) && strpos($ignPorFech[$closeTime], 'horário') === false) {
            logMsg('INFO', 'Sinal da vela das ' . hm($closeTime) . ' ignorado — ' . $ignPorFech[$closeTime]);
        }
        $s = $sinalPorT[$c['t']] ?? null;
        if ($s && $s['status'] !== 'descartado') {
            if (!novoSinal($st, $s, $c, $closeTime, $nowMs, $age <= $maxDelay)) $missedCount++;
        } elseif ($c['t'] === $last['t'] && $age <= $maxDelay) {
            maybePreAlert($st, $closed, $i, $closeTime, $nowMs);
        }
        $st['last_eval'] = $c['t'];
    }
    if ($missedCount > 1) logMsg('INFO', "$missedCount sinais perdidos durante indisponibilidade.");

    // Estado da estratégia sempre atualizado no feed (o cliente usa para deixar pronta a próxima entrada).
    $feed = feedLoad();
    if (($feed['estrategia'] ?? null) != estadoLoad()) feedSave($feed);

    // 3) Aviso de fim de faixa e relatório do dia/faixa.
    maybeSessionEndWarning($st, $nowMs);
    maybeDailyReport($st, $nowMs);

    saveState($st);
}

/**
 * Sinal novo (já passou por horário e filtro 24h): grava no histórico, aplica a histerese (estado interno
 * OPERANDO/PAUSADO) e, se ainda estiver no prazo, envia (OPERANDO ou CAUTELOSO = extremo no modo cauteloso)
 * ou só põe no feed como PAUSADO (o robô só registra).
 * Retorna false se o sinal foi perdido por atraso.
 */
function novoSinal(array &$st, array $s, array $candle, int $closeTime, int $nowMs, bool $noPrazo): bool
{
    $cfg = $GLOBALS['CFG'];
    $p = est_params($cfg);
    $rows = histLoad();
    if (isset($rows[$s['t']])) {  // já está no histórico (montado agora há pouco): usa o estado gravado
        $r = $rows[$s['t']];
        $estado = $r['estado'];  // estado do sinal: OPERANDO | CAUTELOSO | PAUSADO
        $pctEntrada = (float) $r['percentual'];
        $a300 = $r['acerto300'] === '' ? null : (float) str_replace(',', '.', $r['acerto300']);
    } else {
        $info = estadoLoad();
        $a300 = est_acerto300(histParaSinais($rows), $closeTime);
        $antes = $info['estado'] ?? 'OPERANDO';
        $interno = est_novo_estado($antes, $a300, $p);  // OPERANDO | PAUSADO (modo cauteloso)
        [$estado, $pctEntrada] = est_estado_do_sinal($interno, $s, $a300, $p);
        $a300txt = $a300 === null ? '—' : fmt($a300, 1) . '%';
        if ($interno !== $antes) {
            $msg = $interno === 'PAUSADO'
                ? "🟡 <b>MODO CAUTELOSO (acerto300 = $a300txt)</b>: só sinais extremos (RSI > " . numTxt($p['cauteloso_rsi_alto'])
                  . ' / < ' . numTxt($p['cauteloso_rsi_baixo']) . '), entrada ' . numTxt($p['cauteloso_entrada']) . '%'
                : "▶️ <b>VOLTOU AO NORMAL (acerto300 = $a300txt)</b>";
            tg($msg, false, false);
            logMsg('INFO', strip_tags(str_replace("\n", ' | ', $msg)));
        }
        estadoSave(array_merge($info, ['estado' => $interno, 'acerto300' => $a300 === null ? null : round($a300, 2), 'percentual' => $pctEntrada,
                    'percentual_agora' => est_percentual_agora($interno, $a300, $p),
                    'desde' => $interno !== $antes ? date('c', intdiv($closeTime, 1000)) : ($info['desde'] ?? null)]));
        $rows[$s['t']] = histLinha($s, $estado, $pctEntrada, $a300, 'nao');
    }

    $extra = ['repetido' => (bool) $s['repetido'], 'estado' => $estado, 'percentual' => $pctEntrada, 'acerto300' => $a300];
    $g = ['dir' => $s['dir'], 'expiry_min' => (int) ($cfg['strategies']['principal']['expiry_min'] ?? 10), 'rsi' => (float) $s['rsi'],
          'strategies' => [$cfg['strategies']['principal']['label'] ?? 'Principal'],
          'reasons' => [($s['dir'] === 'ABAIXO' ? '3 verdes' : '3 vermelhas') . ($s['repetido'] ? ' (repetido)' : '')]];
    $enviado = false;
    if (!$noPrazo) {
        logMsg('INFO', 'Sinal perdido por atraso (' . round(($nowMs - $closeTime) / 1000) . ' s) na vela das ' . hm($closeTime));
        if (!empty($cfg['notify_missed']) && $estado !== 'PAUSADO' && $nowMs - $closeTime < 10 * 60000) {
            tg('⏱ Sinal ' . $s['dir'] . ' da vela das ' . hm($closeTime) . ' perdido: o servidor checou com '
                . round(($nowMs - $closeTime) / 1000) . ' s de atraso. <b>Não entre.</b>', false, false);
        }
    } elseif ($estado === 'PAUSADO') {
        feedAdd(feedSinal($s, $g, $candle, $closeTime, $nowMs, $extra));
        logMsg('INFO', "Sinal {$s['dir']} das " . hm($closeTime) . ' não enviado: modo cauteloso e RSI ' . fmt((float) $s['rsi'], 1)
            . ' não é extremo (acerto300 = ' . ($a300 === null ? '—' : fmt($a300, 1) . '%') . '); só no feed como PAUSADO.');
    } else {
        $enviado = emitSignal($st, $g, $candle, $closeTime, $nowMs, $extra);
    }
    if ($enviado) $rows[$s['t']]['operado'] = 'sim';
    histSave($rows);
    return $noPrazo;
}

// ------------------------------------------------------------------ histórico de todos os sinais (acerto300)

function histFile(): string { return $GLOBALS['DATA_DIR'] . '/historico_sinais.csv'; }

function histLinha(array $s, string $estado, float $pct, ?float $a300, string $operado): array
{
    return [
        'data_hora' => date('Y-m-d H:i', intdiv($s['fechamento'], 1000)), 'direcao' => $s['dir'],
        'preco_entrada' => number_format((float) $s['entrada'], 2, '.', ''),
        'preco_saida' => $s['saida'] === null ? '' : number_format((float) $s['saida'], 2, '.', ''),
        'resultado' => $s['status'] === 'ok' ? ($s['acerto'] ? 'ACERTO' : 'PERDA') : ($s['status'] === 'descartado' ? 'DESCARTADO' : ''),
        'operado' => $operado, 'repetido' => $s['repetido'] ? 'sim' : 'nao', 'estado' => $estado,
        'percentual' => (string) (0 + $pct), 'acerto300' => $a300 === null ? '' : number_format($a300, 2, '.', ''), 't' => (string) $s['t'],
    ];
}

/** Linhas do historico_sinais.csv, indexadas pelo início da vela (ms). */
function histLoad(): array
{
    $f = histFile();
    $rows = [];
    if (!is_file($f) || !($h = fopen($f, 'r'))) return $rows;
    $cab = fgetcsv($h, 0, ';', '"', '\\');
    while (($l = fgetcsv($h, 0, ';', '"', '\\')) !== false) {
        if (count($l) !== count(HIST_COLS)) continue;
        $r = array_combine(HIST_COLS, $l);
        $rows[(int) $r['t']] = $r;
    }
    fclose($h);
    ksort($rows);
    return $rows;
}

function histSave(array $rows): void
{
    if ($GLOBALS['OPT']['dry'] && $GLOBALS['OPT']['klines'] === null) return;
    ksort($rows);
    $f = histFile();
    $h = fopen("$f.tmp", 'w');
    if (!$h) return;
    fputcsv($h, HIST_COLS, ';', '"', '\\');
    foreach ($rows as $r) fputcsv($h, array_map(function ($c) use ($r) { return $r[$c] ?? ''; }, HIST_COLS), ';', '"', '\\');
    fclose($h);
    rename("$f.tmp", $f);
}

/** Converte as linhas do CSV para o formato das funções de estrategia.php. */
function histParaSinais(array $rows): array
{
    $out = [];
    foreach ($rows as $t => $r) {
        $st = $r['resultado'] === 'ACERTO' || $r['resultado'] === 'PERDA' ? 'ok' : ($r['resultado'] === 'DESCARTADO' ? 'descartado' : 'aberto');
        $out[] = ['t' => (int) $t, 'status' => $st, 'acerto' => $r['resultado'] === 'ACERTO'];
    }
    return $out;
}

/** Resolve no histórico os sinais cuja vela de saída já fechou (preços da Binance). */
function histResolver(array $closed, int $nowMs): void
{
    $rows = histLoad();
    if (!$rows) return;
    $porT = [];
    foreach ($closed as $c) $porT[$c['t']] = $c;
    $primeiro = $closed ? $closed[0]['t'] : PHP_INT_MAX;
    $ultimo = $closed ? $closed[count($closed) - 1]['t'] : 0;
    $mudou = false;
    foreach ($rows as $t => &$r) {
        if ($r['resultado'] !== '') continue;
        $t1 = $t + TF_MS;
        $t2 = $t + 2 * TF_MS;
        if (isset($porT[$t1], $porT[$t2])) {
            $entrada = (float) $r['preco_entrada'];
            $saida = $porT[$t2]['c'];
            $acerto = $r['direcao'] === 'ACIMA' ? $saida > $entrada : $saida < $entrada;
            $r['preco_saida'] = number_format($saida, 2, '.', '');
            $r['resultado'] = $acerto ? 'ACERTO' : 'PERDA';
            $mudou = true;
        } elseif (isset($porT[$t2]) || ($ultimo >= $t2 && $t1 >= $primeiro) || $nowMs > $t2 + TF_MS + 6 * 3600 * 1000) {
            $r['resultado'] = 'DESCARTADO';  // faltou vela até a saída (parada da Binance)
            logMsg('AVISO', 'Sinal ' . $r['direcao'] . ' de ' . $r['data_hora'] . ' descartado: faltou vela até a saída.');
            $mudou = true;
        }
    }
    unset($r);
    if ($mudou) {
        histSave($rows);
        $info = estadoLoad();
        $a = est_acerto300(histParaSinais($rows), $nowMs);
        $info['acerto300_agora'] = $a === null ? null : round($a, 2);
        $info['percentual_agora'] = est_percentual_agora($info['estado'] ?? 'OPERANDO', $a, est_params($GLOBALS['CFG']));  // entrada do próximo sinal (2% no modo cauteloso)
        estadoSave($info);
    }
}

/** Primeira execução (ou --rebuild): baixa ~90 dias de velas e recalcula todos os sinais, sinal a sinal. */
function histBootstrap(int $nowMs): bool
{
    $cfg = $GLOBALS['CFG'];
    $dias = (int) ($cfg['historico_dias'] ?? 90);
    $fim = intdiv($nowMs, TF_MS) * TF_MS;
    $http = function ($url) {
        $r = httpRequest($url, null, 15);
        if (!$r || $r['code'] !== 200) return null;
        $j = json_decode($r['body'], true);
        return is_array($j) ? $j : null;
    };
    logMsg('INFO', "Montando o histórico de sinais com $dias dias de velas da Binance...");
    $velas = est_baixar_velas($cfg['binance_hosts'], $cfg['symbol'], $fim - $dias * 86400000, $fim, $http);
    if (!$velas || count($velas) < 1000) {
        logMsg('ERRO', 'Não consegui baixar as velas para montar o histórico; tento de novo no próximo minuto.');
        return false;
    }
    $velas = array_values(array_filter($velas, function ($v) use ($nowMs) { return $v['t'] + TF_MS <= $nowMs; }));
    $p = est_params($cfg);
    $sinais = est_aplicar_estado(est_sinais($velas, $p), $p);
    $rows = [];
    $ultimo = null;
    foreach ($sinais as $s) {
        if ($s['status'] === 'descartado') {
            $rows[$s['t']] = histLinha($s, '', 0, null, 'nao');
            continue;
        }
        $rows[$s['t']] = histLinha($s, $s['estado'], $s['percentual'], $s['acerto300'], 'nao');
        $ultimo = $s;
    }
    histSave($rows);
    $a = est_acerto300($sinais, $nowMs);
    $interno = $ultimo['estado_interno'] ?? 'OPERANDO';
    estadoSave(['estado' => $interno, 'acerto300' => $ultimo['acerto300'] ?? null,
                'percentual' => $ultimo['percentual'] ?? $p['entrada_baixa'], 'acerto300_agora' => $a === null ? null : round($a, 2),
                'percentual_agora' => est_percentual_agora($interno, $a, $p),
                'desde' => null]);
    $ok = count(array_filter($sinais, function ($s) { return $s['status'] === 'ok'; }));
    $msg = "📚 Histórico de sinais montado: " . count($rows) . " sinais em $dias dias ($ok com resultado). "
        . 'Acerto300 agora: ' . ($a === null ? '—' : fmt($a, 1) . '%') . ' · estado: ' . ($interno === 'PAUSADO' ? 'MODO CAUTELOSO' : 'OPERANDO') . '.';
    logMsg('INFO', $msg);
    tg($msg);
    return true;
}

/** Estado da regra do acerto300 (data/estado_estrategia.json). 'estado' = interno: OPERANDO | PAUSADO (= modo cauteloso). */
function estadoLoad(): array
{
    $f = $GLOBALS['DATA_DIR'] . '/estado_estrategia.json';
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($j) ? $j : ['estado' => 'OPERANDO', 'acerto300' => null, 'percentual' => null];
}

function estadoSave(array $e): void
{
    if ($GLOBALS['OPT']['dry'] && $GLOBALS['OPT']['klines'] === null) return;
    $e['atualizado'] = date('c');
    $f = $GLOBALS['DATA_DIR'] . '/estado_estrategia.json';
    file_put_contents("$f.tmp", json_encode($e, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    rename("$f.tmp", $f);
}

/** Texto curto do estado atual para mensagens. */
function estadoTexto(): string
{
    $e = estadoLoad();
    $a = $e['acerto300_agora'] ?? $e['acerto300'] ?? null;
    $interno = $e['estado'] ?? 'OPERANDO';
    $pct = est_percentual_agora($interno, $a === null ? null : (float) $a, est_params($GLOBALS['CFG']));
    return 'Acerto300: <b>' . ($a === null ? '—' : fmt((float) $a, 1) . '%') . '</b> · '
        . ($interno === 'PAUSADO' ? '🟡 MODO CAUTELOSO · entrada ' . numTxt($pct) . '% só em sinal extremo' : '▶️ OPERANDO · entrada ' . numTxt($pct) . '%');
}

/** Variação absoluta (%) entre o fechamento da vela $i e o fechamento 288 velas (24h) antes. */
function change24h(array $closed, int $i): ?float
{
    $alvo = $closed[$i]['t'] - 86400000;  // pelo horário (24h antes), não por contagem de velas
    for ($j = $i - 1; $j >= 0; $j--) {
        if ($closed[$j]['t'] === $alvo) return empty($closed[$j]['c']) ? null : abs($closed[$i]['c'] / $closed[$j]['c'] - 1) * 100;
        if ($closed[$j]['t'] < $alvo) break;
    }
    return null;
}

// ------------------------------------------------------------------ estratégias

/**
 * Avalia todas as estratégias ligadas na vela $i.
 * Retorna grupos [dir, expiry_min, rsi, strategies[], reasons[]] (estratégias que concordam são agrupadas).
 */
function evaluateAll(array $closed, int $i, ?array &$repeated = null): array
{
    $cfg = $GLOBALS['CFG'];
    $closes = array_column($closed, 'c');
    $onlyFirst = !empty($cfg['only_first_signal']);
    $rsiCache = [];
    $hits = [];
    $repeated = [];
    foreach ($cfg['strategies'] as $key => $s) {
        if (empty($s['enabled'])) continue;
        $p = (int) $s['rsi_period'];
        if (!isset($rsiCache[$p])) $rsiCache[$p] = rsiSeries($closes, $p);
        $hit = evaluateStrategy($key, $s, $closed, $closes, $rsiCache[$p], $i);
        if (!$hit) continue;
        $hit += ['key' => $key, 'label' => $s['label'], 'expiry' => (int) $s['expiry_min']];
        // Regra do 1º sinal: se a vela anterior já dava sinal na MESMA direção por esta mesma regra,
        // este é repetido. Calculado pelas velas (não pelo histórico de mensagens).
        if ($onlyFirst && $i > 0) {
            $prev = evaluateStrategy($key, $s, $closed, $closes, $rsiCache[$p], $i - 1);
            if ($prev && $prev['dir'] === $hit['dir']) {
                $hit['repeated'] = true;
            }
        }
        $hits[] = $hit;
    }
    if (!$hits) return [];

    $dirs = array_unique(array_column($hits, 'dir'));
    if (count($dirs) > 1) {
        logMsg('AVISO', 'Estratégias em direções opostas na mesma vela; sinal ignorado.');
        return [];
    }
    $repeated = array_values(array_filter($hits, function ($h) { return !empty($h['repeated']); }));
    $hits = array_values(array_filter($hits, function ($h) { return empty($h['repeated']); }));
    $groups = [];
    foreach ($hits as $h) {
        $k = $h['dir'] . '|' . $h['expiry'];
        if (!isset($groups[$k])) {
            $groups[$k] = ['dir' => $h['dir'], 'expiry_min' => $h['expiry'], 'rsi' => $h['rsi'], 'strategies' => [], 'reasons' => []];
        }
        $groups[$k]['strategies'][] = $h['label'];
        $groups[$k]['reasons'][] = $h['reason'];
    }
    return array_values($groups);
}

function evaluateStrategy(string $key, array $s, array $closed, array $closes, array $rsi, int $i): ?array
{
    $r = $rsi[$i] ?? null;
    if ($r === null) return null;
    $hi = (float) $s['rsi_high'];
    $lo = (float) $s['rsi_low'];

    if ($key === 'principal') {
        if ($i < 2) return null;
        $three = [$closed[$i - 2], $closed[$i - 1], $closed[$i]];
        $green = $red = true;
        foreach ($three as $c) {
            if (!($c['c'] > $c['o'])) $green = false;
            if (!($c['c'] < $c['o'])) $red = false;
        }
        if ($green && $r > $hi) return ['dir' => 'ABAIXO', 'rsi' => $r, 'reason' => '3 verdes'];
        if ($red && $r < $lo) return ['dir' => 'ACIMA', 'rsi' => $r, 'reason' => '3 vermelhas'];
        return null;
    }

    if ($key === 'rsi_cruzamento') {
        $prev = $rsi[$i - 1] ?? null;
        if ($prev === null) return null;
        if ($prev <= $hi && $r > $hi) return ['dir' => 'ABAIXO', 'rsi' => $r, 'reason' => 'RSI cruzou ' . fmt($hi, 0)];
        if ($prev >= $lo && $r < $lo) return ['dir' => 'ACIMA', 'rsi' => $r, 'reason' => 'RSI cruzou ' . fmt($lo, 0)];
        return null;
    }

    if ($key === 'rsi_bollinger') {
        $bb = bollinger($closes, $i, (int) $s['bb_period'], (float) $s['bb_mult']);
        if ($bb === null) return null;
        $c = $closes[$i];
        if ($r > $hi && $c > $bb['up']) return ['dir' => 'ABAIXO', 'rsi' => $r, 'reason' => 'acima da Bollinger'];
        if ($r < $lo && $c < $bb['lo']) return ['dir' => 'ACIMA', 'rsi' => $r, 'reason' => 'abaixo da Bollinger'];
        return null;
    }

    return null;
}

/** RSI de Wilder (o mesmo das plataformas de gráfico). */
function rsiSeries(array $closes, int $p): array
{
    $n = count($closes);
    $out = array_fill(0, $n, null);
    if ($n < $p + 1) return $out;
    $g = $l = 0.0;
    for ($i = 1; $i <= $p; $i++) {
        $d = $closes[$i] - $closes[$i - 1];
        if ($d > 0) $g += $d; else $l -= $d;
    }
    $g /= $p;
    $l /= $p;
    $out[$p] = $l == 0.0 ? 100.0 : 100 - 100 / (1 + $g / $l);
    for ($i = $p + 1; $i < $n; $i++) {
        $d = $closes[$i] - $closes[$i - 1];
        $g = ($g * ($p - 1) + max($d, 0)) / $p;
        $l = ($l * ($p - 1) + max(-$d, 0)) / $p;
        $out[$i] = $l == 0.0 ? 100.0 : 100 - 100 / (1 + $g / $l);
    }
    return $out;
}

/** Médias de Wilder (ganho, perda) na vela $i — as mesmas que o rsiSeries usa. */
function wilderAvgs(array $closes, int $p, int $i): ?array
{
    if ($i < $p) return null;
    $g = $l = 0.0;
    for ($k = 1; $k <= $p; $k++) {
        $d = $closes[$k] - $closes[$k - 1];
        if ($d > 0) $g += $d; else $l -= $d;
    }
    $g /= $p;
    $l /= $p;
    for ($k = $p + 1; $k <= $i; $k++) {
        $d = $closes[$k] - $closes[$k - 1];
        $g = ($g * ($p - 1) + max($d, 0)) / $p;
        $l = ($l * ($p - 1) + max(-$d, 0)) / $p;
    }
    return [$g, $l];
}

/**
 * Pré-aviso no canal: as 2 últimas velas fechadas têm a mesma cor e o próximo fechamento precisa andar
 * no máximo pre_alert_body_factor × (corpo médio das últimas 20 velas) para o RSI passar do nível —
 * ou seja, a próxima vela pode virar sinal. Só dentro do horário e fora de pausas.
 */
function maybePreAlert(array &$st, array $closed, int $i, int $closeTime, int $nowMs): void
{
    $cfg = $GLOBALS['CFG'];
    $s = $cfg['strategies']['principal'] ?? null;
    if (!($cfg['pre_alert'] ?? true) || !$s || empty($s['enabled']) || $i < 21) return;
    $next = $closeTime + TF_MS;  // fechamento da próxima vela = hora do possível sinal
    if (!empty($st['manual_pause']) || !empty($st['day']['stopped']) || ($st['pause_until'] ?? 0) > $next) return;
    if (!inTradingHours($next)) return;
    if ((estadoLoad()['estado'] ?? 'OPERANDO') === 'PAUSADO') return;  // modo cauteloso: sem pré-aviso
    if (($st['pre_alert_last'] ?? null) === $closed[$i]['t']) return;
    $maxChg = (float) ($cfg['max_change_24h_percent'] ?? 0);
    if ($maxChg > 0) {
        $chg = change24h($closed, $i);
        if ($chg !== null && $chg >= $maxChg) return;  // filtro de 24h barraria o sinal
    }
    $a = $closed[$i - 1];
    $b = $closed[$i];
    $up = $a['c'] > $a['o'] && $b['c'] > $b['o'];
    $down = $a['c'] < $a['o'] && $b['c'] < $b['o'];
    if (!$up && !$down) return;

    $closes = array_column($closed, 'c');
    $p = (int) $s['rsi_period'];
    $rsi = rsiSeries($closes, $p);
    if (evaluateStrategy('principal', $s, $closed, $closes, $rsi, $i)) return;  // já é sinal nesta vela
    $avg = wilderAvgs($closes, $p, $i);
    if (!$avg) return;
    [$g, $l] = $avg;
    if ($up) {
        $R = (float) $s['rsi_high'] / (100 - (float) $s['rsi_high']);
        $need = max(0.0, $R * $l * ($p - 1) - $g * ($p - 1));
    } else {
        $R = (100 - (float) $s['rsi_low']) / (float) $s['rsi_low'];
        $need = max(0.0, $R * $g * ($p - 1) - $l * ($p - 1));
    }
    $body = 0.0;
    for ($k = $i - 19; $k <= $i; $k++) $body += abs($closed[$k]['c'] - $closed[$k]['o']);
    $body /= 20;
    if ($need > (float) ($cfg['pre_alert_body_factor'] ?? 1.0) * $body) return;

    $dir = $up ? 'ABAIXO' : 'ACIMA';
    $st['pre_alert_last'] = $closed[$i]['t'];
    $msg = "⚠️ <b>Fique atento — possível sinal $dir às " . hm($next) . "</b>\n"
        . 'O ETH vem ' . ($up ? 'subindo' : 'caindo') . ' forte. Se a próxima vela (fecha às ' . hm($next) . ') fechar '
        . ($up ? 'subindo' : 'caindo') . ", pode sair sinal.\n"
        . 'Deixe a corretora aberta no Ethereum. Se não sair sinal às ' . hm($next) . ', ignore este aviso.';
    tg($msg, false, false);
    logMsg('INFO', "Pré-aviso $dir para " . hm($next) . ' (falta ' . fmt($need, 2) . ' · vela média ' . fmt($body, 2) . ')');
}

/** Aviso no canal session_end_warn_min minutos antes de cada faixa de trading_hours terminar. */
function maybeSessionEndWarning(array &$st, int $nowMs): void
{
    $cfg = $GLOBALS['CFG'];
    $min = (int) ($cfg['session_end_warn_min'] ?? 10);
    $h = $cfg['trading_hours'] ?? null;
    if ($min <= 0 || !$h) return;
    if (!empty($st['manual_pause']) || !empty($st['day']['stopped'])) return;
    $faixas = is_array($h[0]) ? $h : [$h];
    $now = intdiv($nowMs, 1000);
    $hoje = date('Y-m-d', $now);
    foreach ($faixas as $i => [$a, $b]) {
        $fim = strtotime("$hoje $b");
        if ($fim <= $now) $fim = strtotime("$hoje $b +1 day");
        if ($fim - $now > $min * 60) continue;           // ainda não está nos últimos minutos
        if (($st['pause_until'] ?? 0) >= $fim * 1000) continue;  // em pausa até o fim da faixa
        $chave = date('Y-m-d H:i', $fim);
        if (($st['session_warned'][$i] ?? null) === $chave) continue;
        // próxima faixa a começar depois deste fim
        $volta = null;
        foreach ($faixas as [$a2, $b2]) {
            $ini = strtotime(date('Y-m-d', $fim) . " $a2");
            if ($ini <= $fim) $ini = strtotime(date('Y-m-d', $fim) . " $a2 +1 day");
            if ($volta === null || $ini < $volta) $volta = $ini;
        }
        $falta = max(1, (int) round(($fim - $now) / 60));
        tg("⏳ <b>Faltam $falta minutos para pausar os sinais (faixa {$a}–{$b})</b>\n"
            . 'Os sinais voltam às <b>' . date('H:i', $volta) . "</b>. Operações abertas seguem até o vencimento.", false, false);
        $st['session_warned'][$i] = $chave;
        logMsg('INFO', "Aviso de fim da faixa {$a}–{$b} enviado.");
    }
}

function bollinger(array $closes, int $i, int $p, float $mult): ?array
{
    if ($i < $p - 1) return null;
    $slice = array_slice($closes, $i - $p + 1, $p);
    $mid = array_sum($slice) / $p;
    $var = 0.0;
    foreach ($slice as $v) $var += ($v - $mid) ** 2;
    $sd = sqrt($var / $p);
    return ['mid' => $mid, 'up' => $mid + $mult * $sd, 'lo' => $mid - $mult * $sd];
}

// ------------------------------------------------------------------ sinais e resultados

/** Sinal no formato do feed (data/signals.json) lido pelo robô. */
function feedSinal(array $s, array $g, array $candle, int $closeTime, int $nowMs, array $extra): array
{
    $cfg = $GLOBALS['CFG'];
    $delay = (int) ($cfg['max_delay_seconds'] ?? 60);
    return [
        'id' => $candle['t'] . '-' . $g['dir'], 'symbol' => $cfg['symbol'], 'direction' => $g['dir'],
        'price' => $candle['c'], 'rsi' => round($g['rsi'], 2), 'reasons' => implode(' + ', array_unique($g['reasons'])),
        'candle_close' => date('c', intdiv($closeTime, 1000)),
        'enter_until' => date('c', intdiv($closeTime, 1000) + $delay), 'enter_until_ts' => intdiv($closeTime, 1000) + $delay,
        'expiry_min' => $g['expiry_min'], 'expiry' => date('c', intdiv($closeTime + $g['expiry_min'] * 60000, 1000)),
        'repetido' => $extra['repetido'], 'estado' => $extra['estado'], 'stake_percent' => $extra['percentual'],
        'acerto300' => $extra['acerto300'] === null ? null : round($extra['acerto300'], 2),
        'min_payout' => (float) $cfg['payout_percent'],
        'created_at' => date('c', intdiv($nowMs, 1000)), 'result' => null,
    ];
}

function emitSignal(array &$st, array $g, array $candle, int $closeTime, int $nowMs, array $extra): bool
{
    $cfg = $GLOBALS['CFG'];
    $day = &$st['day'];

    $block = null;
    if (!empty($st['manual_pause'])) $block = 'monitor pausado por você (/retomar para voltar)';
    elseif (!empty($day['stopped'])) $block = 'limite do dia atingido (' . $day['stop_reason'] . ')';
    elseif (($st['pause_until'] ?? 0) > $nowMs) $block = 'pausa após perdas seguidas até ' . hm($st['pause_until']);
    elseif (!inTradingHours($closeTime)) $block = 'fora do horário configurado'; // pelo fechamento da vela

    $rsiTxt = fmt($g['rsi'], 1);
    $reasons = implode(' + ', array_unique($g['reasons']));
    if ($block) {
        logMsg('INFO', "Sinal {$g['dir']} às " . hm($closeTime) . " não enviado: $block");
        return false;
    }

    $pctEntrada = (float) $extra['percentual'];
    $stake = max(1, (int) round($st['balance'] * $pctEntrada / 100));
    $sig = [
        'id'         => $candle['t'] . '-' . $g['dir'],
        'candle_t'   => $candle['t'],
        'close_time' => $closeTime,
        'dir'        => $g['dir'],
        'entry'      => $candle['c'],
        'rsi'        => round($g['rsi'], 2),
        'strategies' => $g['strategies'],
        'reasons'    => $reasons,
        'expiry'     => $closeTime + $g['expiry_min'] * 60000,
        'expiry_min' => $g['expiry_min'],
        'stake'      => $stake,
        'status'     => 'open',
    ];
    foreach ($st['open'] as $o) if ($o['id'] === $sig['id']) return false; // nunca duplica
    $st['open'][] = $sig;

    // 1ª mensagem: só o que fazer, em destaque.
    $arrow = $g['dir'] === 'ACIMA' ? '🟢⬆️' : '🔴⬇️';
    $a300 = $extra['acerto300'];
    $cauteloso = ($extra['estado'] ?? '') === 'CAUTELOSO';
    $msg = "$arrow <b>{$g['dir']} — ETH</b>" . ($extra['repetido'] ? ' · 🔁 <b>repetido</b>' : '') . ($cauteloso ? ' · 🟡 <b>cauteloso</b>' : '') . "\n\n"
        . '🕐 Agora: <b>' . hms($nowMs) . "</b>\n"
        . '⏰ <b>Entre até ' . hms($closeTime + (int) ($cfg['max_delay_seconds'] ?? 60) * 1000) . "</b>\n"
        . '📍 Preço: <b>' . fmt($candle['c'], 2) . "</b> (Binance)\n"
        . "⌛ Tempo: <b>{$g['expiry_min']} min</b>\n"
        . '💰 Valor: <b>' . numTxt($pctEntrada) . "% da banca</b>\n"
        . '📊 Acerto300: <b>' . ($a300 === null ? '—' : fmt((float) $a300, 1) . '%') . "</b>\n"
        . '⚠️ Só entre com payout de <b>' . fmt((float) $cfg['payout_percent'], 0) . '% ou mais</b>'
        . ($extra['repetido'] ? "\n🔁 Sinal repetido: a vela anterior também deu sinal nesta direção. É uma operação nova." : '')
        . ($cauteloso ? "\n🟡 Modo cauteloso: sinal extremo (RSI " . fmt((float) $g['rsi'], 1) . '), entrada reduzida.' : '');
    $info = '<i>Detalhes: vela das ' . hm($closeTime) . " · RSI(7) $rsiTxt · $reasons</i>";

    // Canal: não recebe texto do sinal (recebe só as imagens que o robô manda).
    // Conversa privada: versão completa, sem som.
    tg($msg . "\n\n" . $info, true, false);

    // Feed para o cliente Python (lido por endpoint/eth-sinais.php).
    feedAdd(feedSinal(['t' => $candle['t']], $g, $candle, $closeTime, $nowMs, $extra));
    logMsg('SINAL', strip_tags(str_replace("\n", ' | ', $msg . "\n" . $info)));
    return true;
}

function resolveSignals(array &$st, array $closed, int $nowMs): void
{
    $cfg = $GLOBALS['CFG'];
    $byClose = [];
    foreach ($closed as $c) $byClose[$c['t'] + TF_MS] = $c;

    $still = [];
    foreach ($st['open'] as $s) {
        if (isset($byClose[$s['expiry']]) && !isset($byClose[$s['expiry'] - TF_MS])) {
            logMsg('AVISO', "Sinal {$s['id']} descartado: faltou vela até a saída (parada da Binance); não conta no placar.");
            feedUpdate($s['id'], ['result' => 'DESCARTADO', 'resolved_at' => date('c', intdiv($nowMs, 1000))]);
            tg("⚠️ Sinal {$s['dir']} das " . hm($s['close_time']) . ' <b>descartado</b>: faltou vela da Binance até o vencimento. '
                . 'Não conta no placar nem no acerto300.', true, false);
            continue;
        }
        if (!isset($byClose[$s['expiry']])) {
            if ($nowMs > $s['expiry'] + 6 * 3600 * 1000) {
                logMsg('AVISO', "Sinal {$s['id']} sem dados no vencimento; descartado sem contar no placar.");
                continue;
            }
            $still[] = $s;
            continue;
        }
        $exit = $byClose[$s['expiry']]['c'];
        $win = $s['dir'] === 'ACIMA' ? $exit > $s['entry'] : $exit < $s['entry']; // empate = perda
        $payout = (float) $cfg['payout_percent'] / 100;
        $pnl = $win ? $s['stake'] * $payout : -$s['stake'];
        $st['balance'] = round($st['balance'] + $pnl, 2);

        $day = &$st['day'];
        $day['ops']++;
        $st['total']['ops']++;
        if ($win) {
            $day['wins']++;
            $st['total']['wins']++;
            $st['consec_losses'] = 0;
        } else {
            $st['consec_losses'] = ($st['consec_losses'] ?? 0) + 1;
        }
        foreach ($s['strategies'] as $lbl) {
            $st['total']['by_strategy'][$lbl]['ops'] = ($st['total']['by_strategy'][$lbl]['ops'] ?? 0) + 1;
            $st['total']['by_strategy'][$lbl]['wins'] = ($st['total']['by_strategy'][$lbl]['wins'] ?? 0) + ($win ? 1 : 0);
        }
        unset($day);
        feedUpdate($s['id'], ['result' => $win ? 'GANHO' : 'PERDA', 'exit_price' => $exit, 'resolved_at' => date('c', intdiv($nowMs, 1000))]);
        $st['day']['trades'][] = [
            't' => $s['close_time'], 'dir' => $s['dir'], 'entry' => $s['entry'],
            'exit' => $exit, 'win' => $win, 'pnl' => round($pnl, 2),
        ];
        $st['recent_trades'] = $st['recent_trades'] ?? $st['day']['trades'];
        if (end($st['recent_trades']) !== end($st['day']['trades'])) $st['recent_trades'][] = end($st['day']['trades']);
        $st['recent_trades'] = array_values(array_filter($st['recent_trades'], fn($t) => $t['t'] > $nowMs - 48 * 3600 * 1000));

        $s['exit'] = $exit;
        $s['result'] = $win ? 'GANHO' : 'PERDA';
        $s['pnl'] = round($pnl, 2);
        appendHistory($s, $st['balance']);

        $msg = ($win ? '✅' : '❌') . " <b>{$s['result']}</b> — ETH {$s['dir']} das " . hm($s['close_time']) . "\n"
            . 'Entrada: ' . fmt($s['entry'], 2) . ' · Fechamento: ' . fmt($exit, 2)
            . ' (' . ($exit >= $s['entry'] ? '+' : '−') . fmt(abs($exit - $s['entry']), 2) . ")\n"
            . 'Hoje: ' . $st['day']['wins'] . '/' . $st['day']['ops'] . ' (' . pct($st['day']['wins'], $st['day']['ops']) . ")\n"
            . estadoTexto();
        // Canal: não recebe texto do resultado (recebe só as imagens que o robô manda).
        tg($msg, true, false);  // conversa privada: completo, sem som
        logMsg('RESULT', strip_tags(str_replace("\n", ' | ', $msg)));

        $every = (int) ($cfg['score_every'] ?? 10);
        if ($every > 0 && $st['total']['ops'] % $every === 0) tg(scoreText($st), true, false);

        checkLimits($st, $nowMs);
    }
    $st['open'] = $still;
}

function checkLimits(array &$st, int $nowMs): void
{
    $cfg = $GLOBALS['CFG'];
    $day = &$st['day'];
    $max = (int) $cfg['max_consecutive_losses'];
    if ($max > 0 && $st['consec_losses'] >= $max && ($st['pause_until'] ?? 0) <= $nowMs) {
        $st['pause_until'] = $nowMs + (int) $cfg['pause_minutes'] * 60000;
        $st['consec_losses'] = 0;
        tg("⏸ <b>$max perdas seguidas.</b> Pausa até " . hm($st['pause_until']) . '. Sinais nesse período não serão enviados.', false, false);
    }
    if (!empty($day['stopped'])) return;
    $chg = ($st['balance'] - $day['start_balance']) / max($day['start_balance'], 1) * 100;
    $sl = (float) ($cfg['day_stop_loss_percent'] ?? 0);    // 0 = desligado
    $tp = (float) ($cfg['day_take_profit_percent'] ?? 0);  // 0 = desligado
    if ($sl > 0 && $chg <= -$sl) {
        $day['stopped'] = true;
        $day['stop_reason'] = 'perda de ' . fmt(abs($chg), 1) . '%';
    } elseif ($tp > 0 && $chg >= $tp) {
        $day['stopped'] = true;
        $day['stop_reason'] = 'ganho de ' . fmt($chg, 1) . '%';
    }
    if (!empty($day['stopped'])) {
        tg('🛑 <b>Fim do dia: ' . $day['stop_reason'] . "</b> sobre o saldo inicial do dia. Sem novos sinais até amanhã.\n\n" . dayReportText($st), false, false);
        sendDayTrades($st, false);
        $day['report_sent'] = true;
    }
}

// ------------------------------------------------------------------ dia, placar, relatórios

function rolloverDay(array &$st, int $nowMs): void
{
    $today = date('Y-m-d', intdiv($nowMs, 1000));
    if (($st['day']['date'] ?? null) === $today) return;
    if (empty($GLOBALS['CFG']['trading_hours']) && !empty($st['day']['date']) && empty($st['day']['report_sent']) && ($st['day']['ops'] ?? 0) > 0) {
        tg("📊 <b>Relatório de {$st['day']['date']}</b>\n" . dayReportText($st), false, false);
        sendDayTrades($st, false);
    }
    $st['day'] = [
        'date' => $today, 'start_balance' => $st['balance'], 'ops' => 0, 'wins' => 0,
        'stopped' => false, 'stop_reason' => '', 'report_sent' => false, 'trades' => [],
    ];
    $st['consec_losses'] = 0;
    $st['pause_until'] = 0;
}

function maybeDailyReport(array &$st, int $nowMs): void
{
    $cfg = $GLOBALS['CFG'];
    if (!empty($cfg['trading_hours'])) {
        maybeSessionReports($st, $nowMs);
        return;
    }
    $t = $cfg['daily_report_time'] ?? null;
    if (!$t || !empty($st['day']['report_sent'])) return;
    if (date('H:i', intdiv($nowMs, 1000)) < $t) return;
    tg("🔔 <b>Relatório diário</b> — " . date('d/m', intdiv($nowMs, 1000)) . "\n" . dayReportText($st), false, false);
    sendDayTrades($st, false);
    $d = $st['day'];  // canal: só os números do dia, sem as regras da estratégia
    tg("🔔 <b>Relatório diário</b> — " . date('d/m', intdiv($nowMs, 1000)) . "\n"
        . 'Operações: ' . $d['ops'] . ' · Acertos: ' . $d['wins'] . ' · Erros: ' . ($d['ops'] - $d['wins']) . "\n"
        . 'Acerto do dia: ' . pct($d['wins'], $d['ops']), false, true);
    $st['day']['report_sent'] = true;
}

/**
 * Relatório de cada faixa de trading_hours (ex.: 07:00–14:00 e 22:00–04:00), enviado quando a faixa termina
 * e as operações abertas nela já venceram. A faixa que passa da meia-noite sai num relatório só.
 */
function maybeSessionReports(array &$st, int $nowMs): void
{
    $cfg = $GLOBALS['CFG'];
    $h = $cfg['trading_hours'];
    $faixas = is_array($h[0]) ? $h : [$h];
    $maxExp = 0;
    foreach ($cfg['strategies'] ?? [] as $e) $maxExp = max($maxExp, (int) ($e['expiry_min'] ?? 0));
    $folga = ($maxExp + 3) * 60;  // espera os sinais do fim da faixa vencerem
    $now = intdiv($nowMs, 1000);
    foreach ($faixas as $i => [$a, $b]) {
        // fim mais recente da faixa que já passou (com a folga)
        foreach ([0, 1] as $diasAtras) {
            $dia = date('Y-m-d', $now - $diasAtras * 86400);
            $fim = strtotime("$dia $b");
            $ini = strtotime(($a < $b ? $dia : date('Y-m-d', $fim - 86400)) . " $a");
            if ($fim + $folga <= $now) break;
        }
        if ($fim + $folga > $now || $now - $fim > 6 * 3600) continue;  // ainda não acabou / antiga demais
        $chave = date('Y-m-d H:i', $ini);
        if (($st['session_reported'][$i] ?? null) === $chave) continue;
        foreach ($st['open'] as $o) {
            if ($o['close_time'] >= $ini * 1000 && $o['close_time'] < $fim * 1000) continue 2;  // ainda tem sinal aberto
        }
        $trades = array_values(array_filter($st['recent_trades'] ?? [],
            fn($t) => $t['t'] >= $ini * 1000 && $t['t'] < $fim * 1000));
        $ops = count($trades);
        $wins = count(array_filter($trades, fn($t) => $t['win']));
        $titulo = date('d/m', $ini) . ' ' . $a . '–' . $b . ($a < $b ? '' : ' (até ' . date('d/m', $fim) . ')');
        tg("🔔 <b>Relatório da faixa {$titulo}</b>
"
            . ($ops ? 'Operações: ' . $ops . ' · Acertos: ' . $wins . ' · Erros: ' . ($ops - $wins) . "
"
                . 'Acerto da faixa: ' . pct($wins, $ops) : 'Nenhuma operação nesta faixa.')
            . "

" . scoreText($st, false), false, false);
        // Canal: o mesmo relatório em texto, sem as regras da estratégia.
        tg("🔔 <b>Relatório da faixa {$titulo}</b>\n"
            . ($ops ? 'Operações: ' . $ops . ' · Acertos: ' . $wins . ' · Erros: ' . ($ops - $wins) . "\n"
                . 'Acerto da faixa: ' . pct($wins, $ops) : 'Nenhuma operação nesta faixa.'), false, true);
        if ($trades) {
            $tmp = $st;
            $tmp['day']['trades'] = $trades;
            sendDayTrades($tmp, false);  // lista só no privado (grupo: só o relatório)
        }
        $st['session_reported'][$i] = $chave;
        logMsg('INFO', "Relatório da faixa $titulo enviado ($wins/$ops).");
    }
}

function dayReportText(array $st): string
{
    $cfg = $GLOBALS['CFG'];
    $d = $st['day'];
    return 'Operações: ' . $d['ops'] . ' · Acertos: ' . $d['wins'] . ' · Erros: ' . ($d['ops'] - $d['wins']) . "\n"
        . 'Acerto do dia: ' . pct($d['wins'], $d['ops']) . "\n\n"
        . scoreText($st, false);
}

/** Lista das operações do dia (dividida em mais mensagens se passar do limite do Telegram). */
function sendDayTrades(array $st, bool $broadcast = false): void
{
    $trades = $st['day']['trades'] ?? [];
    if (!$trades) return;
    $msg = '📋 <b>Operações do dia</b>';
    foreach ($trades as $t) {
        $line = ($t['win'] ? '✅' : '❌') . ' ' . hm($t['t']) . ' ' . ($t['dir'] === 'ACIMA' ? '⬆️' : '⬇️') . ' ' . $t['dir'];
        if (strlen($msg) + strlen($line) > 3800) {
            tg($msg, false, $broadcast);
            $msg = '📋 <b>(continuação)</b>';
        }
        $msg .= "\n" . $line;
    }
    tg($msg, false, $broadcast);
}

function scoreText(array $st, bool $title = true): string
{
    $cfg = $GLOBALS['CFG'];
    $t = $st['total'];
    $rate = $t['ops'] ? $t['wins'] * 100 / $t['ops'] : 0;
    $be = 100 / (1 + (float) $cfg['payout_percent'] / 100);
    $p = est_params($cfg);
    $txt = ($title ? "📈 <b>Placar</b>\n" : '<b>Acumulado</b>: ')
        . $t['wins'] . '/' . $t['ops'] . ' = ' . pct($t['wins'], $t['ops'])
        . ' · equilíbrio ' . fmt($be, 1) . "%\n" . estadoTexto()
        . "\n<i>Regra: modo cauteloso se acerto300 < " . numTxt($p['pausa_abaixo']) . '% (só sinais com RSI > '
        . numTxt($p['cauteloso_rsi_alto']) . ' / < ' . numTxt($p['cauteloso_rsi_baixo']) . ', entrada ' . numTxt($p['cauteloso_entrada'])
        . '%), volta ao normal com ≥ ' . numTxt($p['volta_acima'])
        . '%; entrada ' . numTxt($p['entrada_alta']) . '% com acerto300 ≥ ' . numTxt($p['entrada_alta_se']) . '%, senão '
        . numTxt($p['entrada_baixa']) . '%.</i>';
    if (count($t['by_strategy'] ?? []) > 1) {
        foreach ($t['by_strategy'] as $lbl => $v) $txt .= "\n• $lbl: {$v['wins']}/{$v['ops']} = " . pct($v['wins'], $v['ops']);
    }
    return $txt;
}

function statusText(array $st, int $nowMs): string
{
    $lines = ['🔎 <b>Status do monitor</b>'];
    $lines[] = 'Última checagem: ' . (isset($st['last_run']) ? hms($st['last_run']) : '—');
    $lines[] = 'ETH: ' . (isset($st['last_price']) ? fmt($st['last_price'], 2) : '—')
        . ' · RSI(7) última vela: ' . (isset($st['last_rsi7']) ? fmt($st['last_rsi7'], 1) : '—');
    $lines[] = strip_tags(estadoTexto());
    $lines[] = 'Operações abertas: ' . count($st['open']);
    foreach ($st['open'] as $o) $lines[] = '• ' . $o['dir'] . ' das ' . hm($o['close_time']) . ' (entrada ' . fmt($o['entry'], 2) . ', vence ' . hm($o['expiry']) . ')';
    $chg = $st['balance'] - $st['day']['start_balance'];
    $lines[] = 'Hoje: ' . $st['day']['wins'] . '/' . $st['day']['ops'] . ' · ' . ($chg >= 0 ? '+' : '−') . 'Đ ' . fmt(abs($chg), 2);
    if (!empty($st['manual_pause'])) $lines[] = '⏸ Pausado por você.';
    if (!empty($st['day']['stopped'])) $lines[] = '🛑 Parado no dia: ' . $st['day']['stop_reason'];
    if (($st['pause_until'] ?? 0) > $nowMs) $lines[] = '⏸ Pausa até ' . hm($st['pause_until']);
    return implode("\n", $lines);
}

function inTradingHours(int $nowMs): bool
{
    $h = $GLOBALS['CFG']['trading_hours'] ?? null;
    if (!$h) return true;
    // Aceita um intervalo ['08:00','22:00'] ou vários [['07:00','14:00'], ['22:00','02:00']].
    $faixas = is_array($h[0]) ? $h : [$h];
    $t = date('H:i', intdiv($nowMs, 1000));
    foreach ($faixas as $f) {
        if ($f[0] <= $f[1] ? ($t >= $f[0] && $t < $f[1]) : ($t >= $f[0] || $t < $f[1])) return true;
    }
    return false;
}

// ------------------------------------------------------------------ Telegram

/**
 * Sem $broadcast: só no seu chat (respostas de comandos e alertas técnicos).
 * Com $broadcast (sinais, resultados e relatórios): só nos canais/grupos de telegram_broadcast_ids.
 * Seu chat particular fica livre para outros avisos; para voltar a receber cópia aqui,
 * ponha 'private_copy_of_broadcast' => true no config.php.
 */
function tg(string $text, bool $silent = false, bool $broadcast = false): bool
{
    $cfg = $GLOBALS['CFG'];
    $privado = (string) $cfg['telegram_chat_id'];
    $canais = array_values(array_filter(array_map('strval', (array) ($cfg['telegram_broadcast_ids'] ?? [])),
        function ($id) use ($privado) { return $id !== '' && $id !== $privado; }));
    if (!$broadcast || !$canais || !empty($cfg['private_copy_of_broadcast'])) {
        $ok = tgSend($privado, $text, $silent);
        if (!$broadcast) return $ok;
    }
    foreach ($canais as $id) {
        $ok = tgSend($id, $text, $silent) || !empty($ok);
    }
    return !empty($ok);
}

/** Telegram (parse_mode HTML) recusa "<" e "&" soltos (ex.: "x < y"); escapa tudo que não é tag/entidade. */
function tgEscapar(string $t): string
{
    $t = preg_replace('/&(?!(?:amp|lt|gt|quot|#\d+);)/', '&amp;', $t);
    return preg_replace('#<(?!/?(?:b|i|u|s|code|pre|a)(?:\s[^<>]*)?>)#', '&lt;', $t);
}

function tgSend(string $chatId, string $text, bool $silent): bool
{
    $cfg = $GLOBALS['CFG'];
    if ($GLOBALS['OPT']['dry']) {
        echo "---- TELEGRAM [$chatId] ----\n" . strip_tags($text) . "\n";
        return true;
    }
    $text = tgEscapar($text);
    $url = 'https://api.telegram.org/bot' . $cfg['telegram_token'] . '/sendMessage';
    $post = [
        'chat_id' => $chatId, 'text' => $text,
        'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true',
        'disable_notification' => $silent ? 'true' : 'false',
    ];
    for ($try = 1; $try <= 3; $try++) {
        $r = httpRequest($url, $post, 10);
        if ($r && $r['code'] === 200) return true;
        logMsg('AVISO', "Telegram [$chatId] falhou (tentativa $try): " . ($r ? $r['code'] . ' ' . substr($r['body'], 0, 200) : 'sem resposta'));
        if ($r && $r['code'] >= 400 && $r['code'] < 500 && $r['code'] !== 429) break;
        sleep($try);
    }
    return false;
}

function handleTelegramCommands(array &$st, int $nowMs): void
{
    $cfg = $GLOBALS['CFG'];
    if ($GLOBALS['OPT']['dry']) return;
    $url = 'https://api.telegram.org/bot' . $cfg['telegram_token'] . '/getUpdates?timeout=0&allowed_updates=%5B%22message%22%5D&offset='
        . (int) (($st['tg_offset'] ?? 0));
    $r = httpRequest($url, null, 8);
    if (!$r || $r['code'] !== 200) return;
    $j = json_decode($r['body'], true);
    if (empty($j['ok'])) return;
    foreach ($j['result'] as $u) {
        $st['tg_offset'] = $u['update_id'] + 1;
        $m = $u['message'] ?? null;
        if (!$m || (string) ($m['chat']['id'] ?? '') !== (string) $cfg['telegram_chat_id']) continue;
        // Post encaminhado de um canal/grupo: responde com o ID dele (para telegram_broadcast_ids).
        $fwd = $m['forward_origin']['chat'] ?? $m['forward_from_chat'] ?? null;
        if ($fwd) {
            tg('🆔 ID de "' . htmlspecialchars((string) ($fwd['title'] ?? '?')) . '": <code>' . $fwd['id'] . '</code>');
            continue;
        }
        $cmd = strtolower(trim(explode(' ', explode('@', (string) ($m['text'] ?? ''))[0])[0]));
        switch ($cmd) {
            case '/placar':  tg(scoreText($st)); break;
            case '/status':  tg(statusText($st, $nowMs)); break;
            case '/relatorio': tg("📊 <b>Hoje</b>\n" . dayReportText($st)); sendDayTrades($st); break;
            case '/pausar':  $st['manual_pause'] = true; tg('⏸ Monitor pausado. Use /retomar para voltar.'); break;
            case '/retomar':
                $st['manual_pause'] = false;
                $st['pause_until'] = 0;
                tg('▶️ Monitor retomado.' . (!empty($st['day']['stopped']) ? ' (O limite do dia continua valendo até amanhã.)' : ''));
                break;
            case '/start':
            case '/ajuda':
                tg("Comandos:\n/status — situação agora\n/placar — acerto acumulado\n/relatorio — resumo de hoje\n/pausar — parar de enviar sinais\n/retomar — voltar a enviar");
                break;
        }
    }
}

// ------------------------------------------------------------------ Binance

function fetchKlines(): ?array
{
    $cfg = $GLOBALS['CFG'];
    $opt = $GLOBALS['OPT'];
    if ($opt['klines']) {
        $raw = json_decode((string) file_get_contents($opt['klines']), true);
        return is_array($raw) ? normalizeKlines($raw) : null;
    }
    $path = '/api/v3/klines?symbol=' . urlencode($cfg['symbol']) . '&interval=5m&limit=' . KLINES_LIMIT;
    foreach ($cfg['binance_hosts'] as $host) {
        $r = httpRequest($host . $path, null, 8);
        if ($r && $r['code'] === 200) {
            $raw = json_decode($r['body'], true);
            if (is_array($raw) && count($raw) > 0) {
                $k = normalizeKlines($raw);
                if ($k) return $k;
            }
        }
        logMsg('AVISO', "Binance $host falhou: " . ($r ? $r['code'] . ' ' . substr($r['body'], 0, 150) : 'sem resposta'));
    }
    return null;
}

/**
 * Velas fechadas: pelo relógio e, com dados ao vivo, nunca a última da resposta
 * (a Binance sempre devolve a vela em formação no fim; protege contra relógio adiantado).
 */
function closedCandles(array $candles, int $nowMs): array
{
    $live = $GLOBALS['OPT']['klines'] === null;
    $lastT = $candles ? $candles[count($candles) - 1]['t'] : null;
    return array_values(array_filter($candles, function ($c) use ($nowMs, $live, $lastT) {
        return $c['t'] + TF_MS <= $nowMs && !($live && $c['t'] === $lastT);
    }));
}

function normalizeKlines(array $raw): ?array
{
    $out = [];
    foreach ($raw as $k) {
        if (!is_array($k) || count($k) < 5) return null;
        $out[] = ['t' => (int) $k[0], 'o' => (float) $k[1], 'h' => (float) $k[2], 'l' => (float) $k[3], 'c' => (float) $k[4]];
    }
    usort($out, function ($a, $b) { return $a['t'] <=> $b['t']; });
    // Buraco na sequência (parada da Binance): mantém todas as velas, como no histórico (estrategia.php);
    // os sinais que dependem da vela que falta são descartados lá (3 velas do sinal + até a saída).
    for ($i = 1; $i < count($out); $i++) {
        if ($out[$i]['t'] - $out[$i - 1]['t'] !== TF_MS) {
            logMsg('AVISO', 'Sequência de velas com buraco antes de ' . hm($out[$i]['t']));
        }
    }
    return $out;
}

function httpRequest(string $url, ?array $post, int $timeout): ?array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => 'eth-monitor/1.0', CURLOPT_FOLLOWLOCATION => false,
        ]);
        // Só no Windows (testes locais): usa os certificados do sistema. No servidor Linux não muda nada.
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        if ($post !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        if (PHP_VERSION_ID < 80000) curl_close($ch); // sem efeito no PHP 8+ e obsoleto no 8.5
        if ($body === false) { logMsg('AVISO', "HTTP erro: $err"); return null; }
        return ['code' => $code, 'body' => (string) $body];
    }
    $ctx = stream_context_create(['http' => [
        'method' => $post ? 'POST' : 'GET', 'timeout' => $timeout, 'ignore_errors' => true,
        'header' => $post ? "Content-Type: application/x-www-form-urlencoded\r\n" : '',
        'content' => $post ? http_build_query($post) : '',
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) return null;
    preg_match('/\s(\d{3})\s/', $http_response_header[0] ?? '', $m);
    return ['code' => (int) ($m[1] ?? 0), 'body' => $body];
}

// ------------------------------------------------------------------ estado, histórico, log

function defaultState(): array
{
    return [
        'version' => 1, 'balance' => (float) $GLOBALS['CFG']['initial_balance'],
        'last_eval' => null, 'open' => [], 'consec_losses' => 0, 'pause_until' => 0,
        'manual_pause' => false, 'fail_count' => 0, 'tg_offset' => 0,
        'total' => ['ops' => 0, 'wins' => 0, 'by_strategy' => []],
        'day' => ['date' => null, 'start_balance' => (float) $GLOBALS['CFG']['initial_balance'], 'ops' => 0, 'wins' => 0,
                  'stopped' => false, 'stop_reason' => '', 'report_sent' => false, 'trades' => []],
    ];
}

function loadState(): array
{
    $f = $GLOBALS['DATA_DIR'] . '/state.json';
    if (!is_file($f)) return defaultState();
    $s = json_decode((string) file_get_contents($f), true);
    if (!is_array($s)) {
        @copy($f, $f . '.corrompido-' . date('Ymd-His'));
        logMsg('ERRO', 'state.json corrompido; recomeçando (cópia guardada).');
        return defaultState();
    }
    return array_replace_recursive(defaultState(), $s);
}

function saveState(array $st): void
{
    if ($GLOBALS['OPT']['dry'] && $GLOBALS['OPT']['klines'] === null) return; // --dry ao vivo não grava
    $f = $GLOBALS['DATA_DIR'] . '/state.json';
    $tmp = $f . '.tmp';
    file_put_contents($tmp, json_encode($st, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    rename($tmp, $f);
}

/** Feed de sinais (data/signals.json): últimos 100, gravação atômica. */
function feedLoad(): array
{
    $f = $GLOBALS['DATA_DIR'] . '/signals.json';
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    return is_array($j) && isset($j['signals']) ? $j : ['signals' => []];
}

function feedSave(array $feed): void
{
    if ($GLOBALS['OPT']['dry'] && $GLOBALS['OPT']['klines'] === null) return; // --dry ao vivo não grava
    $feed['signals'] = array_slice($feed['signals'], -100);
    $feed['updated_at'] = date('c');
    $feed['estrategia'] = estadoLoad();  // estado atual (OPERANDO/PAUSADO, acerto300, percentual) para o robô
    $f = $GLOBALS['DATA_DIR'] . '/signals.json';
    file_put_contents("$f.tmp", json_encode($feed, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
    rename("$f.tmp", $f);
}

function feedAdd(array $sig): void
{
    $feed = feedLoad();
    foreach ($feed['signals'] as $s) if ($s['id'] === $sig['id']) return;
    $feed['signals'][] = $sig;
    feedSave($feed);
}

function feedUpdate(string $id, array $fields): void
{
    $feed = feedLoad();
    foreach ($feed['signals'] as &$s) {
        if ($s['id'] === $id) { $s = array_merge($s, $fields); feedSave($feed); return; }
    }
}

function appendHistory(array $s, float $balance): void
{
    $f = $GLOBALS['DATA_DIR'] . '/historico.csv';
    $new = !is_file($f);
    $h = fopen($f, 'a');
    if (!$h) return;
    if ($new) fputcsv($h, ['data', 'hora_sinal', 'direcao', 'estrategias', 'rsi', 'entrada', 'vencimento_hora', 'preco_vencimento', 'resultado', 'valor', 'pnl', 'banca'], ';', '"', '\\');
    fputcsv($h, [
        date('Y-m-d', intdiv($s['close_time'], 1000)), hm($s['close_time']), $s['dir'], implode(' + ', $s['strategies']),
        number_format($s['rsi'], 2, ',', ''), number_format($s['entry'], 2, ',', ''), hm($s['expiry']),
        number_format($s['exit'], 2, ',', ''), $s['result'], $s['stake'], number_format($s['pnl'], 2, ',', ''), number_format($balance, 2, ',', ''),
    ], ';', '"', '\\');
    fclose($h);
}

function logMsg(string $level, string $msg): void
{
    $f = $GLOBALS['DATA_DIR'] . '/monitor.log';
    if (is_file($f) && filesize($f) > 2 * 1024 * 1024) @rename($f, $f . '.1');
    $line = date('Y-m-d H:i:s') . " [$level] $msg\n";
    @file_put_contents($f, $line, FILE_APPEND | LOCK_EX);
    if (!empty($GLOBALS['IS_CLI']) && ($GLOBALS['OPT']['dry'] || $GLOBALS['OPT']['test'])) echo $line;
}

// ------------------------------------------------------------------ teste manual

function runTest(int $nowMs): void
{
    echo "== Teste do Monitor ETH ==\n";
    echo 'PHP ' . PHP_VERSION . ' · curl: ' . (function_exists('curl_init') ? 'sim' : 'NÃO') . "\n";
    $k = fetchKlines();
    if (!$k) {
        echo "❌ Não consegui buscar velas da Binance (veja data/monitor.log).\n";
    } else {
        $closed = closedCandles($k, $nowMs);
        $closes = array_column($closed, 'c');
        $rsi = rsiSeries($closes, 7);
        echo "✅ Binance OK: " . count($closed) . " velas fechadas.\nÚltimas 5 velas (fechamento, cor, RSI7):\n";
        for ($i = max(0, count($closed) - 5); $i < count($closed); $i++) {
            $c = $closed[$i];
            echo '  ' . hm($c['t'] + TF_MS) . '  ' . fmt($c['c'], 2) . '  ' . ($c['c'] > $c['o'] ? 'verde   ' : ($c['c'] < $c['o'] ? 'vermelha' : 'neutra  ')) . '  RSI ' . fmt((float) $rsi[$i], 1) . "\n";
        }
        $g = evaluateAll($closed, count($closed) - 1);
        echo 'Sinal na última vela: ' . ($g ? $g[0]['dir'] : 'nenhum') . "\n";
    }
    $ok = tg('🧪 Teste do Monitor ETH: se você recebeu esta mensagem, o Telegram está configurado. Envie /ajuda para ver os comandos.');
    echo $ok ? "✅ Mensagem de teste enviada ao Telegram.\n" : "❌ Falha ao enviar ao Telegram (confira token e chat_id).\n";
}

// ------------------------------------------------------------------ formatação

function fmt(float $v, int $dec): string { return number_format($v, $dec, ',', '.'); }
function pct(int $a, int $b): string { return $b ? fmt($a * 100 / $b, 1) . '%' : '—'; }
function numTxt(float $v): string { return fmt($v, floor($v) == $v ? 0 : 1); }
function hm(int $ms): string { return date('H:i', intdiv($ms, 1000)); }
function hms(int $ms): string { return date('H:i:s', intdiv($ms, 1000)); }
