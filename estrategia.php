<?php
/**
 * Núcleo da estratégia ETH (funções puras, sem Telegram nem arquivos).
 * Usado pelo monitor.php (cron) e pela validação (php monitor.php --validar).
 *
 * Sinal (vela de 5 min ETHUSDT, RSI de Wilder; período e níveis vêm do config.php):
 *   ABAIXO = 3 velas verdes seguidas + RSI > rsi_high · ACIMA = 3 velas vermelhas seguidas + RSI < rsi_low.
 *   Todos os sinais contam, inclusive os repetidos (4ª, 5ª vela da sequência...).
 *   Descarta o sinal se faltar vela entre as 3 do sinal e a vela de saída (parada da Binance).
 * Filtro 24h: ignora se |fechamento / fechamento da vela 24h antes (pelo horário) − 1| ≥ limite.
 * Horário: pelo FECHAMENTO da vela do sinal.
 * Resultado: vencimento 10 min = fechamento 2 velas depois; ACERTO se a favor; empate = perda.
 * Histerese sobre acerto300 (últimos 300 sinais já vencidos), limites em config.php → regra_pausa:
 *   OPERANDO → PAUSADO se acerto300 < pausa_abaixo · PAUSADO → OPERANDO se acerto300 ≥ volta_acima.
 *   Entrada: entrada_alta se acerto300 ≥ entrada_alta_se, senão entrada_baixa.
 * Modo cauteloso (estado interno PAUSADO, config.php → modo_cauteloso): sinal extremo sai como CAUTELOSO
 *   com a entrada reduzida; os demais ficam PAUSADO (só no feed; o cliente não opera).
 */

declare(strict_types=1);

const EST_TF = 300000;      // 5 min em ms
const EST_DIA = 86400000;   // 24 h em ms

function est_rsi(array $closes, int $p): array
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

/** Faixas de horário (Brasília) pelo fechamento da vela. $faixas = [['09:00','18:00'], ...]; vazio = 24h. */
function est_no_horario(int $closeMs, ?array $faixas): bool
{
    if (!$faixas) return true;
    $faixas = is_array($faixas[0]) ? $faixas : [$faixas];
    $t = date('H:i', intdiv($closeMs, 1000));
    foreach ($faixas as $f) {
        if ($f[0] <= $f[1] ? ($t >= $f[0] && $t < $f[1]) : ($t >= $f[0] || $t < $f[1])) return true;
    }
    return false;
}

/** Condição crua do sinal na vela $i (sem horário nem filtro): 'ABAIXO' | 'ACIMA' | null. */
function est_condicao(array $velas, array $rsi, int $i, array $p): ?string
{
    if ($i < 2 || ($rsi[$i] ?? null) === null) return null;
    if ($velas[$i]['t'] - $velas[$i - 2]['t'] !== 2 * EST_TF) return null; // 3 velas seguidas de verdade
    $verde = $verm = true;
    for ($k = $i - 2; $k <= $i; $k++) {
        $c = $velas[$k];
        if (!($c['c'] > $c['o'])) $verde = false;
        if (!($c['c'] < $c['o'])) $verm = false;
    }
    if ($verde && $rsi[$i] > $p['rsi_alto']) return 'ABAIXO';
    if ($verm && $rsi[$i] < $p['rsi_baixo']) return 'ACIMA';
    return null;
}

/**
 * Todos os sinais nas velas dadas (ordenadas por t; podem ter buracos).
 * $p: rsi_periodo, rsi_alto, rsi_baixo, horarios, filtro24h, desde (ms, fechamento mínimo, opcional).
 * Retorna [t, fechamento, dir, entrada, saida|null, acerto|null, repetido, status ('ok'|'aberto'|'descartado'), rsi, var24h]
 * e, em $ignorados, os que caíram no filtro/horário/buraco (para log).
 */
function est_sinais(array $velas, array $p, ?array &$ignorados = null): array
{
    $ignorados = [];
    $n = count($velas);
    $rsi = est_rsi(array_column($velas, 'c'), (int) $p['rsi_periodo']);
    $porT = [];
    foreach ($velas as $i => $v) $porT[$v['t']] = $i;
    $ultimoT = $n ? $velas[$n - 1]['t'] : 0;
    $out = [];
    for ($i = 2; $i < $n; $i++) {
        $dir = est_condicao($velas, $rsi, $i, $p);
        if ($dir === null) continue;
        $v = $velas[$i];
        $fech = $v['t'] + EST_TF;
        if (!empty($p['desde']) && $fech < $p['desde']) continue;
        if (!est_no_horario($fech, $p['horarios'] ?? null)) {
            $ignorados[] = [$fech, $dir, 'fora do horário'];
            continue;
        }
        $var = null;
        $j = $porT[$v['t'] - EST_DIA] ?? null;
        if ($j !== null && $velas[$j]['c'] > 0) $var = abs($v['c'] / $velas[$j]['c'] - 1) * 100;
        if ($var !== null && (float) $p['filtro24h'] > 0 && $var >= (float) $p['filtro24h']) {
            $ignorados[] = [$fech, $dir, 'filtro 24h ' . round($var, 2) . '%'];
            continue;
        }
        $rep = est_condicao($velas, $rsi, $i - 1, $p) === $dir;
        $s = ['t' => $v['t'], 'fechamento' => $fech, 'dir' => $dir, 'entrada' => $v['c'], 'saida' => null,
              'acerto' => null, 'repetido' => $rep, 'status' => 'aberto', 'rsi' => round($rsi[$i], 2), 'rsi_bruto' => $rsi[$i],
              'var24h' => $var === null ? null : round($var, 2), 'sem_filtro24h' => $var === null];
        $k1 = $porT[$v['t'] + EST_TF] ?? null;
        $k2 = $porT[$v['t'] + 2 * EST_TF] ?? null;
        if ($k1 !== null && $k2 !== null) {
            $s['saida'] = $velas[$k2]['c'];
            $s['acerto'] = $dir === 'ACIMA' ? $s['saida'] > $s['entrada'] : $s['saida'] < $s['entrada'];
            $s['status'] = 'ok';
        } elseif ($ultimoT >= $v['t'] + 2 * EST_TF) {
            $s['status'] = 'descartado'; // faltou vela até a saída
            $ignorados[] = [$fech, $dir, 'faltou vela até a saída'];
        }
        $out[] = $s;
    }
    return $out;
}

/** acerto300 (%) no instante $agoraMs: últimos 300 sinais 'ok' cuja saída já fechou. null se ainda não há 300. */
function est_acerto300(array $sinais, int $agoraMs, int $janela = 300): ?float
{
    $vencidos = [];
    foreach ($sinais as $s) {
        if ($s['status'] === 'ok' && $s['t'] + 3 * EST_TF <= $agoraMs) $vencidos[] = $s['acerto'] ? 1 : 0;
    }
    if (count($vencidos) < $janela) return null;
    $ult = array_slice($vencidos, -$janela);
    return array_sum($ult) * 100 / $janela;  // nessa ordem: 171*100/300 = 57 exato (171/300*100 dá 56,999...)
}

/** Próximo estado pela histerese. */
function est_novo_estado(string $estado, ?float $a300, array $p): string
{
    if ($a300 === null) return $estado;
    if ($estado === 'OPERANDO' && $a300 < (float) $p['pausa_abaixo']) return 'PAUSADO';
    if ($estado === 'PAUSADO' && $a300 >= (float) $p['volta_acima']) return 'OPERANDO';
    return $estado;
}

function est_percentual(?float $a300, array $p): float
{
    return ($a300 !== null && $a300 >= (float) $p['entrada_alta_se']) ? (float) $p['entrada_alta'] : (float) $p['entrada_baixa'];
}

/** Sinal extremo para o modo cauteloso: RSI completo (sem arredondar) > rsi_alto (ABAIXO) ou < rsi_baixo (ACIMA). */
function est_extremo(array $s, array $p): bool
{
    $r = (float) ($s['rsi_bruto'] ?? $s['rsi']);
    return $s['dir'] === 'ABAIXO' ? $r > (float) $p['cauteloso_rsi_alto'] : $r < (float) $p['cauteloso_rsi_baixo'];
}

/**
 * Estado e entrada do SINAL a partir do estado interno (histerese):
 *   OPERANDO → ['OPERANDO', 6 ou 3] · PAUSADO + extremo → ['CAUTELOSO', 2] · PAUSADO → ['PAUSADO', 6 ou 3] (não operado).
 */
function est_estado_do_sinal(string $estadoInterno, array $s, ?float $a300, array $p): array
{
    if ($estadoInterno === 'PAUSADO') {
        return est_extremo($s, $p) ? ['CAUTELOSO', (float) $p['cauteloso_entrada']] : ['PAUSADO', est_percentual($a300, $p)];
    }
    return ['OPERANDO', est_percentual($a300, $p)];
}

/** Entrada para o cliente deixar pronta: no modo cauteloso (PAUSADO) é a entrada cautelosa. */
function est_percentual_agora(string $estadoInterno, ?float $a300, array $p): float
{
    return $estadoInterno === 'PAUSADO' ? (float) $p['cauteloso_entrada'] : est_percentual($a300, $p);
}

/**
 * Aplica o estado sinal a sinal, em ordem, desde o início (histerese).
 * Cada sinal recebe acerto300, estado e percentual NO MOMENTO em que saiu (fechamento da vela).
 * Sinais 'descartado' não recebem estado nem contam.
 */
function est_aplicar_estado(array $sinais, array $p, string $estado = 'OPERANDO'): array
{
    // Lista incremental dos já vencidos, para não recalcular tudo a cada sinal.
    $ok = array_values(array_filter($sinais, function ($s) { return $s['status'] === 'ok'; }));
    usort($ok, function ($a, $b) { return $a['t'] <=> $b['t']; });
    $prox = 0;
    $res = [];
    foreach ($sinais as $k => $s) {
        if ($s['status'] === 'descartado') continue;
        while ($prox < count($ok) && $ok[$prox]['t'] + 3 * EST_TF <= $s['fechamento']) {
            $res[] = $ok[$prox]['acerto'] ? 1 : 0;
            $prox++;
        }
        $a300 = count($res) >= 300 ? array_sum(array_slice($res, -300)) * 100 / 300 : null;
        $estado = est_novo_estado($estado, $a300, $p);
        [$estSinal, $pct] = est_estado_do_sinal($estado, $s, $a300, $p);
        $sinais[$k]['acerto300'] = $a300 === null ? null : round($a300, 2);
        $sinais[$k]['estado_interno'] = $estado;   // OPERANDO | PAUSADO (histerese)
        $sinais[$k]['estado'] = $estSinal;          // OPERANDO | CAUTELOSO | PAUSADO (o que vai no sinal)
        $sinais[$k]['percentual'] = $pct;
    }
    return $sinais;
}

/** Parâmetros a partir do config.php. */
function est_params(array $cfg): array
{
    $s = $cfg['strategies']['principal'] ?? [];
    $r = $cfg['regra_pausa'] ?? [];
    $c = $cfg['modo_cauteloso'] ?? [];
    return [
        'rsi_periodo' => (int) ($s['rsi_period'] ?? 7),
        'rsi_alto' => (float) ($s['rsi_high'] ?? 75),
        'rsi_baixo' => (float) ($s['rsi_low'] ?? 25),
        'horarios' => $cfg['trading_hours'] ?? null,
        'filtro24h' => (float) ($cfg['max_change_24h_percent'] ?? 6),
        'pausa_abaixo' => (float) ($r['pausa_abaixo'] ?? 55),
        'volta_acima' => (float) ($r['volta_acima'] ?? 57),
        'entrada_alta_se' => (float) ($r['entrada_alta_se'] ?? 58),
        'entrada_alta' => (float) ($r['entrada_alta'] ?? 6),
        'entrada_baixa' => (float) ($r['entrada_baixa'] ?? 3),
        'cauteloso_rsi_alto' => (float) ($c['rsi_alto'] ?? 90),
        'cauteloso_rsi_baixo' => (float) ($c['rsi_baixo'] ?? 10),
        'cauteloso_entrada' => (float) ($c['entrada'] ?? 2),
    ];
}

/** Velas de 5 min da Binance entre $iniMs e $fimMs (paginado de 1000 em 1000). */
function est_baixar_velas(array $hosts, string $simbolo, int $iniMs, int $fimMs, callable $http): ?array
{
    $velas = [];
    $de = $iniMs;
    while ($de < $fimMs) {
        $lote = null;
        foreach ($hosts as $h) {
            $url = rtrim($h, '/') . '/api/v3/klines?symbol=' . urlencode($simbolo) . "&interval=5m&limit=1000&startTime=$de&endTime=$fimMs";
            $r = $http($url);
            if (is_array($r)) { $lote = $r; break; }
        }
        if ($lote === null) return null;
        if (!$lote) break;
        foreach ($lote as $k) {
            $velas[(int) $k[0]] = ['t' => (int) $k[0], 'o' => (float) $k[1], 'h' => (float) $k[2], 'l' => (float) $k[3], 'c' => (float) $k[4]];
        }
        $ult = (int) end($lote)[0];
        if ($ult + EST_TF <= $de) break;
        $de = $ult + EST_TF;
        if (count($lote) < 1000) break;
    }
    ksort($velas);
    return array_values($velas);
}
