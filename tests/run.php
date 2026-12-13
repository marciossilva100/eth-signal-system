<?php
/**
 * Testes do núcleo da estratégia (estrategia.php) — PHP puro, sem dependências.
 * Usa só as funções puras e dados fictícios gerados aqui (nenhuma chamada de rede, nenhum arquivo).
 *
 * Rodar:  php tests/run.php
 * Saída:  uma linha OK/FALHOU por verificação; código de saída 1 se alguma falhar.
 */

declare(strict_types=1);
date_default_timezone_set('UTC');

require __DIR__ . '/../estrategia.php';

$falhas = 0;
$total = 0;

function confere(string $nome, bool $ok, string $detalhe = ''): void
{
    global $falhas, $total;
    $total++;
    if (!$ok) $falhas++;
    echo ($ok ? '  OK      ' : '  FALHOU  ') . $nome . ($ok || $detalhe === '' ? '' : "  →  $detalhe") . "\n";
}

function quase(?float $a, float $b, float $eps = 1e-9): bool
{
    return $a !== null && abs($a - $b) < $eps;
}

/** Parâmetros fictícios (os mesmos números do config.example.php), não os de produção. */
function params(array $extra = []): array
{
    return array_merge([
        'rsi_periodo' => 2, 'rsi_alto' => 70.0, 'rsi_baixo' => 30.0, 'horarios' => null, 'filtro24h' => 0.0,
        'pausa_abaixo' => 50.0, 'volta_acima' => 52.0, 'entrada_alta_se' => 55.0, 'entrada_alta' => 2.0, 'entrada_baixa' => 1.0,
        'cauteloso_rsi_alto' => 85.0, 'cauteloso_rsi_baixo' => 15.0, 'cauteloso_entrada' => 0.5,
    ], $extra);
}

/** Vela de 5 min no índice $k (tempo = $k × 5 min). */
function vela(int $k, float $o, float $c): array
{
    return ['t' => $k * EST_TF, 'o' => $o, 'h' => max($o, $c), 'l' => min($o, $c), 'c' => $c];
}

// ------------------------------------------------------------------------------------------------
echo "RSI de Wilder\n";
// Período 2, fechamentos 10, 11, 12, 11, 13 → variações +1, +1, −1, +2.
// Médias iniciais (2 primeiras variações): ganho 1, perda 0           → RSI[2] = 100
// i=3 (−1): ganho (1·1 + 0)/2 = 0,5 · perda (0·1 + 1)/2 = 0,5        → RS 1 → RSI[3] = 50
// i=4 (+2): ganho (0,5 + 2)/2 = 1,25 · perda (0,5 + 0)/2 = 0,25      → RS 5 → RSI[4] = 100 − 100/6 = 83,333…
$rsi = est_rsi([10, 11, 12, 11, 13], 2);
confere('sem valor antes de completar o período (índices 0 e 1 = null)', $rsi[0] === null && $rsi[1] === null);
confere('RSI[2] = 100 (só altas)', quase($rsi[2], 100.0), var_export($rsi[2], true));
confere('RSI[3] = 50', quase($rsi[3], 50.0), var_export($rsi[3], true));
confere('RSI[4] = 83,333… (100 − 100/6)', quase($rsi[4], 100 - 100 / 6), var_export($rsi[4], true));
confere('série curta demais → tudo null', est_rsi([10, 11], 2) === [null, null]);

// ------------------------------------------------------------------------------------------------
echo "\nacerto300 (o bug de ponto flutuante)\n";
/** 300 sinais 'ok' já vencidos, os $acertos primeiros como acerto. */
function sinaisVencidos(int $acertos, int $n = 300): array
{
    $s = [];
    for ($i = 0; $i < $n; $i++) {
        $s[] = ['t' => $i * EST_TF, 'status' => 'ok', 'acerto' => $i < $acertos];
    }
    return $s;
}
$agora = 1000 * EST_TF;  // todos já venceram (t + 3 velas ≤ agora)
$a171 = est_acerto300(sinaisVencidos(171), $agora);
$a174 = est_acerto300(sinaisVencidos(174), $agora);
confere('171 de 300 = 57.0 exato', $a171 === 57.0, var_export($a171, true));
confere('174 de 300 = 58.0 exato', $a174 === 58.0, var_export($a174, true));
confere('a conta ingênua (171/300*100) NÃO dá 57 — por isso a ordem importa', 171 / 300 * 100 !== 57.0);
confere('menos de 300 sinais vencidos → null', est_acerto300(sinaisVencidos(150, 299), $agora) === null);
confere('sinal que ainda não venceu não conta', est_acerto300(sinaisVencidos(171), 299 * EST_TF) === null);

// ------------------------------------------------------------------------------------------------
echo "\nHisterese (pausa_abaixo = 50, volta_acima = 52)\n";
$p = params();
confere('OPERANDO com 49,9 → PAUSADO', est_novo_estado('OPERANDO', 49.9, $p) === 'PAUSADO');
confere('OPERANDO com 50 (no limite) → continua OPERANDO', est_novo_estado('OPERANDO', 50.0, $p) === 'OPERANDO');
confere('OPERANDO com 51 (entre os limites) → continua OPERANDO', est_novo_estado('OPERANDO', 51.0, $p) === 'OPERANDO');
confere('PAUSADO com 51 (entre os limites) → continua PAUSADO', est_novo_estado('PAUSADO', 51.0, $p) === 'PAUSADO');
confere('PAUSADO com 51,99 → continua PAUSADO', est_novo_estado('PAUSADO', 51.99, $p) === 'PAUSADO');
confere('PAUSADO com 52 (no limite) → OPERANDO', est_novo_estado('PAUSADO', 52.0, $p) === 'OPERANDO');
confere('PAUSADO com 60 (acima) → OPERANDO', est_novo_estado('PAUSADO', 60.0, $p) === 'OPERANDO');
confere('sem acerto300 (null) → estado não muda', est_novo_estado('PAUSADO', null, $p) === 'PAUSADO'
    && est_novo_estado('OPERANDO', null, $p) === 'OPERANDO');

// ------------------------------------------------------------------------------------------------
echo "\nLimites de RSI (exatamente no limite vs. logo acima)\n";
$verdes = [vela(0, 10, 11), vela(1, 11, 12), vela(2, 12, 13)];
$vermelhas = [vela(0, 13, 12), vela(1, 12, 11), vela(2, 11, 10)];
confere('3 verdes com RSI = 70 (no limite) → sem sinal', est_condicao($verdes, [null, null, 70.0], 2, $p) === null);
confere('3 verdes com RSI = 70,01 → ABAIXO', est_condicao($verdes, [null, null, 70.01], 2, $p) === 'ABAIXO');
confere('3 vermelhas com RSI = 30 (no limite) → sem sinal', est_condicao($vermelhas, [null, null, 30.0], 2, $p) === null);
confere('3 vermelhas com RSI = 29,99 → ACIMA', est_condicao($vermelhas, [null, null, 29.99], 2, $p) === 'ACIMA');
$misturadas = [vela(0, 10, 11), vela(1, 12, 11), vela(2, 11, 12)];
confere('velas misturadas com RSI alto → sem sinal', est_condicao($misturadas, [null, null, 99.0], 2, $p) === null);
$doji = [vela(0, 10, 11), vela(1, 11, 12), vela(2, 12, 12)];
confere('vela sem corpo (abertura = fechamento) não conta como verde', est_condicao($doji, [null, null, 99.0], 2, $p) === null);
confere('modo cauteloso: RSI = 85 (no limite) não é extremo', !est_extremo(['dir' => 'ABAIXO', 'rsi_bruto' => 85.0], $p));
confere('modo cauteloso: RSI = 85,01 é extremo', est_extremo(['dir' => 'ABAIXO', 'rsi_bruto' => 85.01], $p));
confere('modo cauteloso: RSI = 15 (no limite) não é extremo', !est_extremo(['dir' => 'ACIMA', 'rsi_bruto' => 15.0], $p));
confere('modo cauteloso: RSI = 14,99 é extremo', est_extremo(['dir' => 'ACIMA', 'rsi_bruto' => 14.99], $p));

// ------------------------------------------------------------------------------------------------
echo "\nVela faltando\n";
// Velas 0..9 sempre verdes e subindo (RSI = 100 com período 2) → condição de ABAIXO em toda vela com 3 seguidas.
// A vela 6 some (parada da Binance).
$velas = [];
for ($k = 0; $k <= 9; $k++) if ($k !== 6) $velas[] = vela($k, 100 + $k, 101 + $k);
$sinais = est_sinais($velas, $p, $ignorados);
$porVela = [];
foreach ($sinais as $s) $porVela[intdiv($s['t'], EST_TF)] = $s;
confere('vela 3: saída (vela 5) existe → status ok', ($porVela[3]['status'] ?? null) === 'ok');
confere('vela 4: a vela 6 falta até a saída → descartado', ($porVela[4]['status'] ?? null) === 'descartado');
confere('vela 5: a vela 6 falta até a saída → descartado', ($porVela[5]['status'] ?? null) === 'descartado');
confere('velas 7 e 8: a vela 6 falta entre as 3 do sinal → nenhum sinal', !isset($porVela[7]) && !isset($porVela[8]));
confere('descartados aparecem em $ignorados com o motivo',
    count(array_filter($ignorados, function ($x) { return $x[2] === 'faltou vela até a saída'; })) === 2);
confere('descartado não entra no acerto300 (só status ok conta)',
    count(array_filter($sinais, function ($s) { return $s['status'] === 'ok'; })) === 2);

// ------------------------------------------------------------------------------------------------
echo "\nResultado\n";
// ABAIXO na vela 2 (fecha 13); saída = fechamento 2 velas depois. Empate conta como perda.
$base = [vela(0, 10, 11), vela(1, 11, 12), vela(2, 12, 13)];
$res = function (float $saida) use ($base, $p) {
    $v = array_merge($base, [vela(3, 13, 13.5), vela(4, 13.5, $saida)]);
    foreach (est_sinais($v, $p) as $s) if ($s['t'] === 2 * EST_TF) return $s['acerto'];
    return 'sem sinal';
};
confere('ABAIXO e o preço caiu → acerto', $res(12.5) === true);
confere('ABAIXO e o preço subiu → erro', $res(13.5) === false);
confere('empate (saída = entrada) → erro', $res(13.0) === false);

// ------------------------------------------------------------------------------------------------
echo "\n" . ($falhas ? "FALHOU: $falhas de $total verificações." : "Tudo certo: $total verificações.") . "\n";
exit($falhas ? 1 : 0);
