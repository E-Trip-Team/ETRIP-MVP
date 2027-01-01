<?php
/**
 * Testes obrigatórios do Plano B (10 grupos).
 * Uso: php backend/testes/testar_plano_b.php
 *
 * Os grupos 1–5 e 9–10 usam contexto controlado (sem rede). Os grupos 6–8 e a
 * validação de expiração/arredondamento usam um servidor HTTP local com banco
 * de teste e usuários temporários, removidos ao final (sem DROP, sem tocar em
 * dados reais).
 */

require dirname(__DIR__, 2) . '/bootstrap.php';
require ETRIP_RAIZ . '/backend/servicos/PlanoBConfig.php';
require ETRIP_RAIZ . '/backend/servicos/PlanoBServico.php';
require ETRIP_RAIZ . '/backend/servicos/ViagemAtivaServico.php';

ini_set('error_log', '/tmp/opencode/planob_testes_erros.log');
iniciarSessao(); // antes de qualquer saída, para etripViagemAtivaPorId() não avisar

$falhas = 0;
$totalAfirmacoes = 0;
function pbLinha(string $t = ''): void { echo $t . PHP_EOL; }
function pbOk(bool $ok, string $descricao): void {
    global $falhas, $totalAfirmacoes;
    $totalAfirmacoes++;
    pbLinha(($ok ? 'OK    ' : 'FALHA ') . $descricao);
    if (!$ok) {
        $falhas++;
    }
}
function pbTitulo(string $t): void { pbLinha(''); pbLinha('=== ' . $t . ' ==='); }

/** Geometria sintética em [lat, lon], ~104,6 km por grau de longitude. */
function pbGeometria(float $km, float $lat = -20.3155, float $lon = -40.3128): array
{
    $pontos = [];
    $passos = max(2, (int) ceil($km / 10));
    for ($i = 0; $i <= $passos; $i++) {
        $pontos[] = [$lat, $lon + ($km / $passos) * ($i / 104.6)];
    }
    return $pontos;
}

function pbPosto(int $id, float $lat, float $lon, float $kw = 150.0, int $pontosCarga = 1, string $status = 'operacional'): array
{
    return [
        'id' => $id,
        'nome' => 'Posto ' . $id,
        'endereco' => 'Rodovia, km ' . $id,
        'cidade' => 'Vitória',
        'uf' => 'ES',
        'lat' => $lat,
        'lon' => $lon,
        'potencia_max_kw' => $kw,
        'status' => $status,
        'atualizado_em' => null,
        'conectores' => [['tipo' => 'CCS (Type 2)', 'potencia_kw' => $kw]],
        'pontos_carga' => $pontosCarga,
    ];
}

/** Postos nos marcos quilométricos de uma geometria. */
function pbPostosNosKms(array $geometria, array $kms, int $pontosCargaEspecial = 4): array
{
    $postos = [];
    foreach ($kms as $i => $km) {
        $ponto = etripPontoNaRota($geometria, (float) $km);
        $postos[] = pbPosto($i + 1, $ponto[0], $ponto[1], 150.0, $i === 3 ? $pontosCargaEspecial : 1);
    }
    return $postos;
}

function pbCarro(): array
{
    return [
        'id' => 9001,
        'bateria_kwh' => 60.0,
        'consumo_kwh_km' => 0.20,
        'conector' => 'CCS2',
        'potencia_max_kw' => 150.0,
    ];
}

/** Gera um plano ORIGINAL auditado pelo motor, com postos reserva em cada parada. */
function pbPlanoOriginal(array $geometria, float $km, array $postos, array $carro): array
{
    $plano = etripParadasCalcular([
        'geometria' => $geometria,
        'distancia_km' => $km,
        'duracao_min' => (int) round($km / 0.6),
        'carro' => $carro,
        'bateria_inicial_percentual' => 90.0,
        'bateria_desejada_percentual' => 20.0,
        'origem_lat' => $geometria[0][0],
        'origem_lon' => $geometria[0][1],
        'destino_lat' => end($geometria)[0],
        'destino_lon' => end($geometria)[1],
        'fonte_rota' => 'api',
        'postos' => $postos,
    ]);
    $plano['destino'] = [
        'nome' => 'Destino original',
        'lat' => (float) end($geometria)[0],
        'lon' => (float) end($geometria)[1],
    ];
    $plano['percentual_saida'] = 90.0;
    $plano['percentual_chegada'] = 20.0;
    return $plano;
}

/** Contexto determinístico: rotas e postos injetados (sem chamadas de rede). */
function pbContexto(array $geometria, float $kmTotal, array $postos, array $carro, array $descartes = [], int $pedidosNivel2 = 0, string $fontePostos = 'api'): array
{
    $resto = function (float $kmAtual) use ($geometria): array {
        $novo = [[$geometria[0][0], $geometria[0][1] + $kmAtual / 104.6]];
        foreach ($geometria as $pt) {
            if ((float) etripGeometriaProjecao($geometria, $pt[0], $pt[1])['km'] > $kmAtual) {
                $novo[] = $pt;
            }
        }
        return $novo;
    };
    return [
        'carro' => $carro,
        'postos' => $postos,
        'descartes_ids' => $descartes,
        'pedidos_nivel_2' => $pedidosNivel2,
        'rota_calcular' => function (float $la, float $lo, float $lb, float $ln) use ($geometria): array {
            $k1 = (float) etripGeometriaProjecao($geometria, $la, $lo)['km'];
            $k2 = (float) etripGeometriaProjecao($geometria, $lb, $ln)['km'];
            $d = abs($k2 - $k1);
            return [
                'fonte' => 'cache',
                'distancia_km' => max(0.1, $d),
                'duracao_min' => max(1, (int) round($d)),
            ];
        },
        'rota_a_destino' => function (float $la, float $lo, float $lb, float $ln) use ($geometria, $resto, $kmTotal): array {
            $k1 = (float) etripGeometriaProjecao($geometria, $la, $lo)['km'];
            $d = max(0.1, $kmTotal - $k1);
            return [
                'fonte' => 'cache',
                'distancia_km' => $d,
                'duracao_min' => (int) round($d),
                'geometria' => $resto($k1),
            ];
        },
        'rota_com_paradas' => function (array $pontos) use ($geometria): array {
            $ultimo = end($geometria);
            $d = etripDistanciaKm($pontos[0][0], $pontos[0][1], (float) $ultimo[0], (float) $ultimo[1]);
            return ['fonte' => 'cache', 'distancia_km' => max(0.1, $d), 'geometria' => []];
        },
        'buscar_cidades' => function (float $la, float $lo): string { return 'Vitória'; },
        'fonte_postos' => $fontePostos,
    ];
}

function pbPonto(array $geometria, float $km): array
{
    return etripPontoNaRota($geometria, $km);
}

function pbResumo(array $r): string
{
    $alts = array_map(fn($a) => ($a['posto']['id'] ?? '?') . ':' . ($a['bateria_chegada'] ?? '?')
        . '%:' . ($a['classificacao'] ?? '?'), $r['alternativas'] ?? []);
    return sprintf(
        'nível=%s | modo=%s | classificação=%s | alternativas=[%s] | fonte=%s | avisos=%d',
        $r['nivel'] ?? '?', $r['modo'] ?? '?', $r['classificacao'] ?? '-',
        implode(', ', $alts), $r['fonte'] ?? '?', count($r['avisos'] ?? [])
    );
}

pbLinha('ETRIP — Testes obrigatórios do Plano B');
pbLinha('SQL executado nesta suíte (somente linhas de teste, limpas ao final):');
pbLinha('  INSERT INTO usuarios (nome, email, senha_hash, plano, plus_ate, carro_id) VALUES (...);');
pbLinha('  INSERT/UPDATE viagens_ativas, postos_descartados e planob_registros de TESTE;');
pbLinha('  DELETE das linhas de teste ao encerrar. Nenhum DROP, nenhuma alteração de esquema.');

// ---------------------------------------------------------------------------
// Fixture comum: 300 km, postos a cada ~30-60 km, plano auditado com reservas.
// ---------------------------------------------------------------------------
$G = pbGeometria(300.0);
$POSTOS = pbPostosNosKms($G, [60, 120, 150, 180, 240, 270, 300]);
$CARRO = pbCarro();
$PLANO = pbPlanoOriginal($G, 300.0, $POSTOS, $CARRO);
$AUDITORIA_FIXTURE = etripPlanobAuditarPlanoSalvo($PLANO, $CARRO);
$reservasFixture = array_filter($PLANO['paradas'], fn($p) => !empty($p['backup']));
pbLinha('');
pbLinha('Fixture: 300 km, ' . count($PLANO['paradas']) . ' paradas, '
    . count($reservasFixture) . ' com posto reserva, auditoria='
    . ($AUDITORIA_FIXTURE['ok'] ? 'OK' : 'FALHOU: ' . $AUDITORIA_FIXTURE['motivo']));

// --------------------------------------------------------------------------- 1
pbTitulo('1) Nível 1: posto falha na 1ª/meio/última parada; reserva alcançável e não alcançável');
$paradasDoPlano = $PLANO['paradas'];
$ultimaParada = end($paradasDoPlano);
$casosN1 = [];
foreach (['1ª parada', 'parada do meio', 'última parada'] as $indice => $rotulo) {
    $p = $paradasDoPlano[$indice];
    $casosN1[] = [
        $rotulo,
        (float) $p['km_acumulado'],
        (float) $p['bateria_chegada'],
        (int) $p['posto']['id'],
    ];
}
foreach ($casosN1 as [$rotulo, $km, $bat, $falhoId]) {
    $pt = pbPonto($G, $km);
    $ctx1 = pbContexto($G, 300.0, $POSTOS, $CARRO, [$falhoId]);
    $r = etripPlanobCalcular(['plano' => $PLANO, 'carro' => $CARRO], [
        'lat' => $pt[0], 'lon' => $pt[1], 'bateria' => $bat,
        'motivo' => 'carregador_fora_do_ar', 'posto_falho_id' => $falhoId, 'modo' => 'plus',
    ], $ctx1);
    pbLinha('  ' . $rotulo . ' (km ' . $km . ', ' . $bat . '%): ' . pbResumo($r));
    pbOk($r['nivel'] === 1 && count($r['alternativas']) === 1, $rotulo . ': Nível 1 instantâneo com 1 alternativa');
    pbOk($r['alternativas'][0]['bateria_chegada'] >= RESERVA_MINIMA_PERCENTUAL, $rotulo . ': chegada >= 10% auditada');
    pbOk($r['estatisticas']['consultas_ocm'] === 0, $rotulo . ': sem consulta à OCM (posto reserva já guardado)');
    pbOk(in_array($r['alternativas'][0]['classificacao'], ['segura', 'com_atencao'], true), $rotulo . ': classificação não é emergência');
    pbOk($r['alternativas'][0]['posto']['id'] !== $falhoId, $rotulo . ': não sugere o posto que falhou');
}
// Reserva não alcançável: piso < 10% na chegada -> cai para Nível 2.
$pt = pbPonto($G, 130.0);
$ctx1b = pbContexto($G, 300.0, $POSTOS, $CARRO, [2]);
$r1Falha = etripPlanobCalcular(['plano' => $PLANO, 'carro' => $CARRO], [
    'lat' => $pt[0], 'lon' => $pt[1], 'bateria' => 25.0,
    'motivo' => 'carregador_fora_do_ar', 'posto_falho_id' => 2, 'modo' => 'plus',
], $ctx1b);
pbLinha('  reserva não alcançável (km 130, 25%, posto 2 falhou): ' . pbResumo($r1Falha));
pbOk($r1Falha['nivel'] === 2, 'reserva não alcançável cai para Nível 2 (nunca sugere <10%)');
foreach ($r1Falha['alternativas'] as $alt) {
    pbOk($alt['bateria_chegada'] >= RESERVA_MINIMA_PERCENTUAL, 'alternativa do Nível 2 mantém >= 10%');
}

// --------------------------------------------------------------------------- 2
pbTitulo('2) Nível 2: descarte excluído, 2º pedido aumenta conforto 15% → 20%, expira em 12h');
$ctx2 = pbContexto($G, 300.0, $POSTOS, $CARRO, [2]);
$r2a = etripPlanobCalcular(['plano' => $PLANO, 'carro' => $CARRO], [
    'lat' => $pt[0], 'lon' => $pt[1], 'bateria' => 25.0,
    'motivo' => 'carregador_fora_do_ar', 'posto_falho_id' => 2, 'modo' => 'plus',
], $ctx2);
$ids2a = array_map(fn($a) => (int) $a['posto']['id'], $r2a['alternativas']);
pbLinha('  1º pedido: ' . pbResumo($r2a));
pbOk($r2a['nivel'] === 2 && $ids2a && !in_array(2, $ids2a, true), 'descarte vigente nunca é sugerido');
$ctx2Segundo = pbContexto($G, 300.0, $POSTOS, $CARRO, [2], 1);
$r2b = etripPlanobCalcular(['plano' => $PLANO, 'carro' => $CARRO], [
    'lat' => $pt[0], 'lon' => $pt[1], 'bateria' => 25.0,
    'motivo' => 'carregador_fora_do_ar', 'posto_falho_id' => 2, 'modo' => 'plus',
], $ctx2Segundo);
pbLinha('  2º pedido seguido: ' . pbResumo($r2b));
pbOk($r2b['conforto_chegada'] === PLANOB_CONFORTO_SEGUNDO_PEDIDO_PERCENTUAL,
    '2º pedido sobe conforto de 15% para 20%');
pbOk($r2b['segundo_pedido'] === true, '2º pedido sinalizado na resposta');
pbOk(count($r2a['alternativas']) <= PLANOB_MAX_ALTERNATIVAS_PLUS
    && count($r2b['alternativas']) <= PLANOB_MAX_ALTERNATIVAS_PLUS, 'no máximo 3 alternativas');
// Preferência por mais pontos de carga no 2º pedido (mesma distância).
$postosPontos = [
    pbPosto(1, $G[0][0], $G[0][1], 150.0, 1),
    pbPosto(2, pbPonto($G, 60)[0], pbPonto($G, 60)[1], 150.0, 6),
];
$custo1 = etripMotorCustoPosto($postosPontos[0], 30, 20.0, false);
$custo2 = etripMotorCustoPosto($postosPontos[1], 30, 20.0, true);
pbOk($custo2 < $custo1, '2º pedido prefere posto com mais pontos de carga no custo do motor');
// Expiração de 12h: buraco no descarte expirado (validado com banco na parte HTTP).

// --------------------------------------------------------------------------- 3
pbTitulo('3) Nível 3: nenhum posto com 10%, bateria <= 10%, sem posto no raio');
$ctx3 = pbContexto($G, 300.0, $POSTOS, $CARRO);
$r3baixa = etripPlanobCalcular(['plano' => $PLANO, 'carro' => $CARRO], [
    'lat' => $pt[0], 'lon' => $pt[1], 'bateria' => 8.0,
    'motivo' => null, 'posto_falho_id' => null, 'modo' => 'plus',
], $ctx3);
pbLinha('  bateria <= 10%: ' . pbResumo($r3baixa));
pbOk($r3baixa['nivel'] === 3, 'bateria <= 10% vai direto ao Nível 3');
pbOk(count($r3baixa['orientacoes_emergencia']) === 4, 'orientações fixas presentes');
$r3sem = etripPlanobCalcular(['plano' => $PLANO, 'carro' => $CARRO], [
    'lat' => $pt[0], 'lon' => $pt[1], 'bateria' => 8.0,
    'motivo' => null, 'posto_falho_id' => null, 'modo' => 'plus',
], ['carro' => $CARRO, 'postos' => [], 'rota_calcular' => $ctx3['rota_calcular']]);
pbLinha('  sem posto no raio: ' . pbResumo($r3sem));
pbOk($r3sem['nivel'] === 3 && count($r3sem['alternativas']) === 0, 'sem posto alcançável: só orientações');
// Nenhum posto com 10% mesmo com bateria > 10% (postos todos muito distantes).
$planoSemReservas = ['destino' => $PLANO['destino']];
$postosLonge = [pbPosto(99, pbPonto($G, 290)[0], pbPonto($G, 290)[1])];
$r3sem10 = etripPlanobCalcular(['plano' => $planoSemReservas, 'carro' => $CARRO], [
    'lat' => $pt[0], 'lon' => $pt[1], 'bateria' => 15.0,
    'motivo' => null, 'posto_falho_id' => null, 'modo' => 'plus',
], ['carro' => $CARRO, 'postos' => $postosLonge, 'rota_calcular' => $ctx3['rota_calcular']]);
pbLinha('  nenhum posto com 10%: ' . pbResumo($r3sem10));
pbOk($r3sem10['nivel'] === 3, 'sem alternativa com >= 10% vai ao Nível 3');
pbOk(strpos(implode(' ', $r3sem10['avisos']), (string) PLANOB_RAIO_EMERGENCIA_KM . ' km') !== false,
    'aviso informa o raio de emergência');
// Posto dentro do raio alcançável com >= 10%: 1 opção de emergência (sem plano completo até o destino).
$postosPerto = [pbPosto(98, pbPonto($G, 135)[0], pbPonto($G, 135)[1])];
$r3comPosto = etripPlanobCalcular(['plano' => $planoSemReservas, 'carro' => $CARRO], [
    'lat' => $pt[0], 'lon' => $pt[1], 'bateria' => 8.0,
    'motivo' => null, 'posto_falho_id' => null, 'modo' => 'plus',
], ['carro' => $CARRO, 'postos' => $postosPerto, 'rota_calcular' => $ctx3['rota_calcular']]);
pbLinha('  emergência com posto próximo: ' . pbResumo($r3comPosto));
pbOk($r3comPosto['nivel'] === 3 && count($r3comPosto['alternativas']) === 1
    && $r3comPosto['alternativas'][0]['classificacao'] === 'emergencia'
    && $r3comPosto['alternativas'][0]['bateria_chegada'] >= 1
    && $r3comPosto['alternativas'][0]['bateria_chegada'] < RESERVA_MINIMA_PERCENTUAL,
    'emergência devolve 1 posto compatível mais próximo com bateria estimada ao chegar (abaixo de 10%, sem prometer segurança)');

// --------------------------------------------------------------------------- 4
pbTitulo('4) Bateria real 20 pontos abaixo do previsto usa consumo observado + margem extra');
$consumo = etripPlanobConsumoEfetivo($CARRO, 'bateria_abaixo_do_previsto', 60.0, 40.0, 100.0);
pbLinha('  prevista=60% real=40% em 100 km: consumo=' . $consumo['consumo']
    . ' kWh/km (nominal=' . $CARRO['consumo_kwh_km'] . '), fator=' . $consumo['fator']
    . ' (base=' . FATOR_SEGURANCA_CONSUMO . ' x ' . PLANOB_MARGEM_EXTRA_CONSUMO . ')');
pbOk($consumo['usou_observado'] === true, 'consumo observado foi adotado');
pbOk($consumo['consumo'] > $CARRO['consumo_kwh_km'], 'consumo observado maior que o nominal');
pbOk(abs($consumo['fator'] - FATOR_SEGURANCA_CONSUMO * PLANOB_MARGEM_EXTRA_CONSUMO) < 0.0001,
    'margem extra 1.10 somada ao FATOR_SEGURANCA_CONSUMO existente');
$consumoSemMotivo = etripPlanobConsumoEfetivo($CARRO, 'carregador_com_fila', 60.0, 40.0, 100.0);
pbOk($consumoSemMotivo['usou_observado'] === false
    && $consumoSemMotivo['fator'] === FATOR_SEGURANCA_CONSUMO,
    'sem o motivo de bateria abaixo do previsto, mantém consumo nominal');
// Uma alternativa calculada com o consumo observado nunca fica abaixo de 10%.
$r4 = etripPlanobCalcular(['plano' => $PLANO, 'carro' => $CARRO], [
    'lat' => pbPonto($G, 60)[0], 'lon' => pbPonto($G, 60)[1], 'bateria' => 60.0,
    'motivo' => 'bateria_abaixo_do_previsto', 'posto_falho_id' => 1, 'modo' => 'plus',
], $ctx1);
pbLinha('  pedido com consumo observado: ' . pbResumo($r4));
pbOk(in_array($r4['nivel'], [1, 2, 3], true), 'pedido com consumo observado produce plano válido');
foreach ($r4['alternativas'] as $alt) {
    pbOk($alt['bateria_chegada'] >= RESERVA_MINIMA_PERCENTUAL, 'chegada com consumo observado >= 10%');
}

// --------------------------------------------------------------------------- 5
pbTitulo('5) Auditor do motor rejeita plano do Plano B com 8%');
$ctxAud = [
    'bateria_inicial' => (float) $PLANO['trechos'][0]['bateria_saida'],
    'capacidade' => $CARRO['bateria_kwh'],
    'consumo' => $CARRO['consumo_kwh_km'],
    'reserva_final' => (float) ($PLANO['reserva_percentual_plano'] ?? RESERVA_MINIMA_PERCENTUAL),
    'aceitos' => etripConectoresAceitos($CARRO['conector']),
];
// Injeta 8% no 1º nó de um plano do Plano B (mesmo formato auditado do motor).
$planoInseguro = $PLANO;
$planoInseguro['paradas'][0]['bateria_chegada'] = 8;
$planoInseguro['trechos'][0]['bateria_chegada'] = 8;
$planoInseguro['nos'] = [['tipo' => 'origem', 'km' => 0.0, 'desvio' => 0.0]];
$planoInseguro['_saidas'] = [0 => (float) $PLANO['trechos'][0]['bateria_saida']];
$planoInseguro['_chegadas'] = [0 => (float) $PLANO['trechos'][0]['bateria_saida']];
foreach ($PLANO['paradas'] as $pos => $parada) {
    $planoInseguro['nos'][] = [
        'tipo' => 'posto',
        'km' => (float) $parada['km_acumulado'],
        'desvio' => (float) $parada['desvio_km'],
        'posto' => $parada['posto'],
    ];
    $planoInseguro['_chegadas'][$pos + 1] = $pos === 0 ? 8.0 : (float) $parada['bateria_chegada'];
    $planoInseguro['_saidas'][$pos + 1] = (float) $parada['bateria_saida'];
}
$planoInseguro['nos'][] = [
    'tipo' => 'destino', 'km' => (float) $PLANO['distancia_km'], 'desvio' => 0.0,
];
$planoInseguro['_chegadas'][count($planoInseguro['nos']) - 1] = (float) $PLANO['bateria_final_percentual'];
$aud8 = etripMotorAuditar($planoInseguro, $ctxAud);
pbLinha('  etripMotorAuditar(plano com 8%): ' . json_encode($aud8, JSON_UNESCAPED_UNICODE));
pbOk($aud8['ok'] === false && strpos((string) ($aud8['motivo'] ?? ''), 'piso') !== false,
    'auditor rejeita 8% (piso absoluto RESERVA_MINIMA_PERCENTUAL)');
$reaudit = etripPlanobAuditarPlanoSalvo($planoInseguro, $CARRO);
pbOk($reaudit['ok'] === false, 'reauditoria de gravação também rejeita 8%');
pbOk(etripPlanobAuditarPlanoSalvo($PLANO, $CARRO)['ok'] === true, 'plano original auditado passa na reauditoria');

// --------------------------------------------------------------------------- 9
pbTitulo('9) 200 cenários aleatórios: piso, descartes e corredor');
mt_srand(20261231);
$violacoesPiso = 0;
$violacoesDescarte = 0;
$violacoesCorredor = 0;
$tipos = [1, 2, 3];
for ($i = 0; $i < 200; $i++) {
    $km = mt_rand(20, 290);
    $ponto = pbPonto($G, (float) $km);
    $bateria = mt_rand(5, 95);
    $descartes = [];
    foreach ([1, 2, 3, 4, 5, 6, 7] as $id) {
        if (mt_rand(0, 3) === 0) {
            $descartes[] = $id;
        }
    }
    $falho = $descartes ? $descartes[array_rand($descartes)] : null;
    $ctx = pbContexto($G, 300.0, $POSTOS, $CARRO, $descartes, mt_rand(0, 1));
    $r = etripPlanobCalcular(['plano' => $PLANO, 'carro' => $CARRO], [
        'lat' => $ponto[0], 'lon' => $ponto[1], 'bateria' => (float) $bateria,
        'motivo' => PLANOB_MOTIVOS[array_rand(PLANOB_MOTIVOS)],
        'posto_falho_id' => ($falho !== null && in_array($falho, [1, 2, 3, 7], true)) ? $falho : null,
        'modo' => 'plus',
    ], $ctx);
    if (!in_array($r['nivel'], $tipos, true)) {
        $violacoesPiso++;
    }
    foreach ($r['alternativas'] as $alt) {
        $classificacao = (string) ($alt['classificacao'] ?? '');
        if (in_array($classificacao, ['segura', 'com_atencao'], true)
            && (int) $alt['bateria_chegada'] < RESERVA_MINIMA_PERCENTUAL) {
            $violacoesPiso++;
        }
        if (in_array((int) ($alt['posto']['id'] ?? -1), $descartes, true)) {
            $violacoesDescarte++;
        }
        $proj = etripGeometriaProjecao($G, (float) $alt['posto']['lat'], (float) $alt['posto']['lon']);
        if ((float) $proj['distancia_km'] > CORREDOR_MAXIMO_KM) {
            $violacoesCorredor++;
        }
    }
}
pbLinha('  200 cenários: violações de piso=' . $violacoesPiso
    . ', descartes sugeridos=' . $violacoesDescarte
    . ', fora do corredor=' . $violacoesCorredor);
pbOk($violacoesPiso === 0, 'nenhuma alternativa segura/com atenção com bateria < 10%');
pbOk($violacoesDescarte === 0, 'nenhuma alternativa sugere posto descartado');
pbOk($violacoesCorredor === 0, 'nenhuma alternativa fora do corredor');

// --------------------------------------------------------------------------- 10
pbTitulo('10) Fallback local: aviso, classificação rebaixada, lat/lon em terra, chamadas OCM/ORS');
$postosFallback = etripPostosFallback(-20.3155, -40.3128, 60.0);
pbLinha('  postos do fallback local: ' . count($postosFallback));
$foraDaTerra = 0;
foreach ($postosFallback as $p) {
    // Região das 7 cidades-base do ES (sem troca lat/lon, nada no oceano).
    if ((float) $p['lat'] < -21.0 || (float) $p['lat'] > -17.5
        || (float) $p['lon'] < -41.5 || (float) $p['lon'] > -39.0) {
        $foraDaTerra++;
    }
}
pbOk(count($postosFallback) > 0 && $foraDaTerra === 0, 'fallback local: coordenadas em terra, sem lat/lon trocados');
$ctxLocal = pbContexto($G, 300.0, $POSTOS, $CARRO, [], 0, 'local');
$ctxLocal['buscar_postos'] = function (float $la, float $lo, float $raio) use ($POSTOS): array {
    $proximos = array_values(array_filter($POSTOS, fn($p) =>
        etripDistanciaKm($la, $lo, (float) $p['lat'], (float) $p['lon']) <= $raio
    ));
    return ['fonte' => 'local', 'aviso' => 'Serviço de carregadores indisponível; lista local aproximada.', 'postos' => $proximos];
};
$rLocal = etripPlanobCalcular(['plano' => $PLANO, 'carro' => $CARRO], [
    'lat' => pbPonto($G, 130)[0], 'lon' => pbPonto($G, 130)[1], 'bateria' => 25.0,
    'motivo' => 'carregador_fora_do_ar', 'posto_falho_id' => 2, 'modo' => 'plus',
], $ctxLocal);
pbLinha('  Plano B com fallback local: ' . pbResumo($rLocal));
pbLinha('    avisos: ' . implode(' | ', $rLocal['avisos']));
pbOk($rLocal['fonte'] === 'local', 'fonte sinalizada como local');
pbOk(strpos(implode(' ', $rLocal['avisos']), 'desatualiz') !== false, 'aviso de dados desatualizados presente');
foreach ($rLocal['alternativas'] as $alt) {
    pbOk($alt['classificacao'] === 'com_atencao', 'fallback local rebaixa classificação no máximo para com atenção');
}
pbLinha('  chamadas por Plano B (contexto controlado):'
    . ' Nível 1 = OCM ' . (int) $r1Falha['estatisticas']['consultas_ocm']
    . ' / ORS ' . (int) $r1Falha['estatisticas']['consultas_ors']
    . '; Nível 2 = OCM ' . (int) $r2a['estatisticas']['consultas_ocm']
    . ' / ORS ' . (int) $r2a['estatisticas']['consultas_ors']
    . '; Nível 3 = OCM ' . (int) $r3comPosto['estatisticas']['consultas_ocm']
    . ' / ORS ' . (int) $r3comPosto['estatisticas']['consultas_ors']);
pbOk($r2a['estatisticas']['consultas_ocm'] <= 3 && $r2a['estatisticas']['consultas_ors'] <= 3,
    'Nível 2 mantém chamadas OCM/ORS dentro da cota');

// ===========================================================================
// Parte HTTP / banco: Free x Plus, visitante, autorização, entradas inválidas,
// expiração e arredondamento de coordenadas.
// ===========================================================================
pbTitulo('6–8) Endpoint HTTP: Free/Plus/visitante, autorização, entradas inválidas, expiração e privacidade');

$porta = 18099;
$base = 'http://127.0.0.1:' . $porta;
$dirTmp = '/tmp/opencode/planob_http';
if (!is_dir($dirTmp)) {
    mkdir($dirTmp, 0777, true);
}
$logServidor = $dirTmp . '/servidor.log';
$pidArquivo = $dirTmp . '/servidor.pid';
// O servidor de teste roda com ETRIP_SEM_CHAVES=1: sem chamadas externas à
// ORS/OCM (evita LIMIT 429 e torna os grupos 6–8 determinísticos), usando
// cache/local exatamente como o fallback previsto no motor.
$comando = 'ETRIP_SEM_CHAVES=1 php -S 127.0.0.1:' . $porta . ' -t ' . escapeshellarg(ETRIP_RAIZ . '/public')
    . ' ' . escapeshellarg(ETRIP_RAIZ . '/router.php') . ' >' . escapeshellarg($logServidor)
    . ' 2>&1 & echo $! > ' . escapeshellarg($pidArquivo);
exec($comando);
register_shutdown_function(function () use ($pidArquivo) {
    $pid = (int) @file_get_contents($pidArquivo);
    if ($pid > 0) {
        exec('kill ' . $pid . ' 2>/dev/null');
    }
});
$pronto = false;
for ($t = 0; $t < 40; $t++) {
    $soquete = @fsockopen('127.0.0.1', $porta, $errno, $errstr, 0.2);
    if ($soquete) {
        fclose($soquete);
        $pronto = true;
        break;
    }
    usleep(100000);
}
if (!$pronto) {
    pbOk(false, 'servidor HTTP de teste iniciou');
    pbLinha('Log: ' . file_get_contents($logServidor));
    exit(1);
}
pbOk(true, 'servidor HTTP de teste iniciou na porta ' . $porta);

/** Conexão de teste resiliente a conexões ociosas encerradas pelo MySQL. */
function pbPdo(): PDO
{
    static $pdo = null;
    try {
        if ($pdo instanceof PDO && (int) $pdo->query('SELECT 1')->fetchColumn() === 1) {
            return $pdo;
        }
    } catch (Throwable $e) {
        $pdo = null;
    }
    $pdo = conectarBanco();
    return $pdo;
}

$pdo = pbPdo();
$senhaTeste = password_hash('TestePlanoB2026!', PASSWORD_DEFAULT);
$emails = [
    'plus' => 'planob_teste_plus@etrip.invalid',
    'free' => 'planob_teste_free@etrip.invalid',
    'expirado' => 'planob_teste_expirado@etrip.invalid',
    'outro' => 'planob_teste_outro@etrip.invalid',
];
$idsUsuarios = [];
foreach ($emails as $chave => $email) {
    $pdoInsercao = pbPdo();
    $stmt = $pdoInsercao->prepare('DELETE FROM usuarios WHERE email = ?');
    $stmt->execute([$email]);
    $stmt = $pdoInsercao->prepare(
        'INSERT INTO usuarios (nome, email, senha_hash, plano, plus_ate, carro_id) VALUES (?, ?, ?, ?, ?, 1)'
    );
    $stmt->execute([
        'Teste Plano B ' . $chave, $email, $senhaTeste,
        in_array($chave, ['plus', 'expirado'], true) ? 'plus' : 'free',
        $chave === 'expirado' ? '2020-01-01' : '2030-12-31',
    ]);
    $idsUsuarios[$chave] = (int) $pdoInsercao->lastInsertId();
}

function pbCurl(string $url, array $opcoes = []): array
{
    $ch = curl_init($url);
    // União de chaves (+), não array_merge: as constantes CURLOPT_* são inteiros
    // e array_merge reindexaria 0,1,2..., gerando opções inválidas.
    $padrao = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ];
    curl_setopt_array($ch, $opcoes + $padrao);
    $corpo = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return ['status' => $status, 'json' => json_decode($corpo, true), 'bruto' => $corpo];
}

function pbLogin(string $base, string $email, string $cookie, bool $visitante = false): void
{
    if ($visitante) {
        pbCurl($base . '/login.php', [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['visitante' => '1']),
            CURLOPT_COOKIEJAR => $cookie,
            CURLOPT_COOKIEFILE => $cookie,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        return;
    }
    pbCurl($base . '/login.php', [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['email' => $email, 'senha' => 'TestePlanoB2026!']),
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_FOLLOWLOCATION => true,
    ]);
}

function pbCsrf(string $base, string $cookie): string
{
    $r = pbCurl($base . '/index.php', [CURLOPT_COOKIEFILE => $cookie, CURLOPT_COOKIEJAR => $cookie]);
    if (preg_match('/"csrf_token"\s*:\s*"([a-f0-9]+)"/', $r['bruto'], $m)) {
        return $m[1];
    }
    return '';
}

function pbIniciarViagem(string $base, string $cookie, string $csrf): ?int
{
    // Rota real curta (Vitória -> Vila Velha), reauditada e gravada no servidor.
    $r = pbCurl($base . '/api/calcular.php', [
        CURLOPT_POST => true,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_POSTFIELDS => json_encode([
            'origem' => 'Vitória', 'destino' => 'Vila Velha',
            'origem_lat' => -20.3155, 'origem_lon' => -40.3128,
            'destino_lat' => -20.3297, 'destino_lon' => -40.2925,
            'percentual_saida' => 93, 'percentual_chegada' => 20,
        ]),
    ]);
    return isset($r['json']['viagem_ativa_id']) ? (int) $r['json']['viagem_ativa_id'] : null;
}

function pbPedir(string $base, string $cookie, string $csrf, array $campos = []): array
{
    $corpo = array_merge([
        'csrf_token' => $csrf,
        'lat' => -20.3200,
        'lon' => -40.3020,
        'bateria' => 75,
        'motivo' => 'carregador_fora_do_ar',
    ], $campos);
    return pbCurl($base . '/api/planob.php', [
        CURLOPT_POST => true,
        CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_COOKIEJAR => $cookie,
        CURLOPT_POSTFIELDS => json_encode($corpo),
    ]);
}

$cookies = [];
foreach ($emails as $chave => $email) {
    $cookies[$chave] = $dirTmp . '/' . $chave . '.cookie';
    @unlink($cookies[$chave]);
    pbLogin($base, $email, $cookies[$chave]);
}
$cookies['visitante'] = $dirTmp . '/visitante.cookie';
@unlink($cookies['visitante']);
pbLogin($base, '', $cookies['visitante'], true);
// Visitante também precisa selecionar um carro para calcular (sessão anônima).
pbCurl($base . '/modelos.php?marca=1', [
    CURLOPT_POST => true,
    CURLOPT_COOKIEFILE => $cookies['visitante'],
    CURLOPT_COOKIEJAR => $cookies['visitante'],
    CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    CURLOPT_POSTFIELDS => http_build_query(['carro_id' => 1]),
    CURLOPT_FOLLOWLOCATION => true,
]);

$csrf = [];
foreach ($cookies as $chave => $arquivo) {
    $csrf[$chave] = pbCsrf($base, $arquivo);
    pbOk($csrf[$chave] !== '', 'CSRF obtido para ' . $chave);
}

// Cache da rota curta usada para iniciar a viagem via /api/calcular.php com
// ETRIP_SEM_CHAVES=1 (sem chamadas ORS reais). A linha anterior, se existir,
// é restaurada no fim para não alterar dados reais.
$paramsRotaTeste = [
    'origem_lat' => -20.3155, 'origem_lon' => -40.3128,
    'destino_lat' => -20.3297, 'destino_lon' => -40.2925,
];
$hashRotaTeste = etripCacheChave('rota', $paramsRotaTeste);
$stmt = pbPdo()->prepare('SELECT resposta, criado_em, expira_em FROM cache_api WHERE chave_hash = ?');
$stmt->execute([$hashRotaTeste]);
$rotaAnterior = $stmt->fetch(PDO::FETCH_ASSOC);
etripCacheGuardar('rota', $paramsRotaTeste, [
    'distancia_km' => 2.3,
    'duracao_min' => 5,
    'geometria' => [[-20.3155, -40.3128], [-20.3297, -40.2925]],
], 3600);

$viagens = [];
foreach ($cookies as $chave => $arquivo) {
    $viagens[$chave] = pbIniciarViagem($base, $arquivo, $csrf[$chave]);
    pbOk($viagens[$chave] !== null, 'viagem ativa criada e auditada no servidor para ' . $chave);
}

// 6) Free não consegue Plano B completo via URL direta.
$rFree = pbPedir($base, $cookies['free'], $csrf['free'], ['plano_b_completo' => true]);
pbLinha('  Free (URL direta com plano_b_completo=true): ' . pbResumo($rFree['json'] ?? []));
pbOk(($rFree['json']['modo'] ?? '') === 'simples', 'Free forçado ao modo simples mesmo chamando URL direta');
pbOk((int) ($rFree['json']['nivel'] ?? 0) === 3, 'Free recebe somente emergência simples (Nível 3)');
pbOk(count($rFree['json']['alternativas'] ?? []) <= 1, 'Free recebe no máximo UMA opção');
pbOk(count($rFree['json']['orientacoes_emergencia'] ?? []) === 4, 'Free recebe orientações de emergência');

// Plus recebe Plano B completo.
$rPlus = pbPedir($base, $cookies['plus'], $csrf['plus'], ['plano_b_completo' => true]);
pbLinha('  Plus: ' . pbResumo($rPlus['json'] ?? []));
pbOk(($rPlus['json']['modo'] ?? '') === 'plus', 'ETRIP+ recebe modo completo');

// Via HTTP, com a fixture de 300 km e posto reserva na viagem ativa,
// Plus chega ao Nível 1; Free, na MESMA viagem e mesma posição, fica restrito à emergência simples.
$ptHttp = pbPonto($G, 60.0);
$camposHttp = [
    'lat' => $ptHttp[0], 'lon' => $ptHttp[1], 'bateria' => 67.0,
    'motivo' => 'carregador_fora_do_ar', 'posto_falho_id' => (int) $PLANO['paradas'][0]['posto']['id'],
    'plano_b_completo' => true,
];
$stmt = pbPdo()->prepare('UPDATE viagens_ativas SET plano_json = ? WHERE id IN (?, ?)');
$stmt->execute([
    json_encode($PLANO, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    $viagens['plus'], $viagens['free'],
]);
$rPlusN1 = pbPedir($base, $cookies['plus'], $csrf['plus'], $camposHttp);
$rFreeMesma = pbPedir($base, $cookies['free'], $csrf['free'], $camposHttp);
pbLinha('  Plus (mesma viagem, posto reserva): ' . pbResumo($rPlusN1['json'] ?? []));
pbLinha('  Free (mesma viagem, posto reserva): ' . pbResumo($rFreeMesma['json'] ?? []));
pbOk(($rPlusN1['json']['modo'] ?? '') === 'plus' && (int) ($rPlusN1['json']['nivel'] ?? 0) === 1,
    'Plus via HTTP usa Nível 1 com o posto reserva da viagem ativa');
pbOk(($rFreeMesma['json']['modo'] ?? '') === 'simples' && (int) ($rFreeMesma['json']['nivel'] ?? 0) === 3,
    'Free na mesma viagem não recebe Nível 1 (só emergência simples)');

// Plano expirado (plus_ate no passado) cai para Free.
pbLogin($base, $emails['expirado'], $cookies['expirado']);
$csrf['expirado'] = pbCsrf($base, $cookies['expirado']);
$viagens['expirado'] = pbIniciarViagem($base, $cookies['expirado'], $csrf['expirado']);
$rExp = pbPedir($base, $cookies['expirado'], $csrf['expirado'], ['plano_b_completo' => true]);
pbLinha('  Plus com assinatura expirada: ' . pbResumo($rExp['json'] ?? []));
pbOk(($rExp['json']['modo'] ?? '') === 'simples', 'assinatura ETRIP+ expirada cai para Free');

// Viagem ativa expirada (24 h) não serve de plano.
$stmt = pbPdo()->prepare('UPDATE viagens_ativas SET expira_em = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = ?');
$stmt->execute([$viagens['expirado']]);
$rViagemExp = pbPedir($base, $cookies['expirado'], $csrf['expirado'], ['plano_b_completo' => true]);
pbOk($rViagemExp['status'] === 400, 'viagem ativa expirada é recusada (400)');

// Visitante só emergência simples.
$rVisit = pbPedir($base, $cookies['visitante'], $csrf['visitante'], ['plano_b_completo' => true]);
pbLinha('  Visitante: ' . pbResumo($rVisit['json'] ?? []));
pbOk(($rVisit['json']['modo'] ?? '') === 'simples'
    && (int) ($rVisit['json']['nivel'] ?? 0) === 3
    && count($rVisit['json']['alternativas'] ?? []) <= 1,
    'visitante conta só para emergência simples');

// 7) Autorização de viagem ativa de outro usuário/sessão.
$vinculo = etripViagemAtivaPorId((int) $viagens['plus'], $idsUsuarios['outro'], 'sessao-alheia');
pbOk($vinculo === null, 'etripViagemAtivaPorId recusa viagem de outro usuário/sessão');
$semViagem = pbCurl($base . '/api/viagem_encerrar.php', [
    CURLOPT_POST => true,
    CURLOPT_COOKIEFILE => $cookies['outro'],
    CURLOPT_COOKIEJAR => $cookies['outro'],
    CURLOPT_POSTFIELDS => json_encode(['csrf_token' => $csrf['outro']]),
]);
pbOk($semViagem['status'] === 200, 'outro usuário só encerra a própria viagem ativa');
$rOutro = pbPedir($base, $cookies['outro'], $csrf['outro'], ['plano_b_completo' => true]);
pbOk($rOutro['status'] === 400, 'usuário sem viagem ativa não acessa plano de outro');
$rPostoAlheio = pbPedir($base, $cookies['plus'], $csrf['plus'], ['posto_falho_id' => 999999]);
pbOk($rPostoAlheio['status'] === 400, 'posto_falho_id fora do plano da viagem ativa é recusado');

// 8) Entradas inválidas.
$invalidos = [
    ['lat inválida (91)', ['lat' => 91]],
    ['lon inválida (-181)', ['lon' => -181]],
    ['bateria negativa', ['bateria' => -1]],
    ['bateria > 100', ['bateria' => 101]],
    ['motivo inválido', ['motivo' => 'motivo_inexistente']],
    ['posto_falho_id inválido', ['posto_falho_id' => -5]],
];
foreach ($invalidos as [$rotulo, $campos]) {
    $r = pbPedir($base, $cookies['plus'], $csrf['plus'], $campos);
    pbOk($r['status'] === 400, 'entrada inválida recusada: ' . $rotulo);
}
$rSemCsrf = pbCurl($base . '/api/planob.php', [
    CURLOPT_POST => true,
    CURLOPT_COOKIEFILE => $cookies['plus'],
    CURLOPT_POSTFIELDS => json_encode(['lat' => -20.32, 'lon' => -40.30, 'bateria' => 75]),
]);
pbOk($rSemCsrf['status'] === 403, 'CSRF ausente recusado (403)');
$rCorpoGrande = pbCurl($base . '/api/planob.php', [
    CURLOPT_POST => true,
    CURLOPT_COOKIEFILE => $cookies['plus'],
    CURLOPT_POSTFIELDS => json_encode([
        'csrf_token' => $csrf['plus'], 'lat' => -20.32, 'lon' => -40.30,
        'bateria' => 75, 'motivo' => 'carregador_fora_do_ar',
        'extras' => str_repeat('x', PLANOB_CORPO_MAX_BYTES + 100),
    ]),
]);
pbOk($rCorpoGrande['status'] === 400, 'corpo acima do tamanho máximo recusado (400)');

// Registro sem coordenadas exatas + descarte com expiração de 12h.
$stmt = pbPdo()->prepare('SELECT lat_aprox, lon_aprox FROM planob_registros WHERE viagem_ativa_id = ? ORDER BY id DESC LIMIT 1');
$stmt->execute([$viagens['plus']]);
$reg = $stmt->fetch(PDO::FETCH_ASSOC);
pbOk($reg !== false && substr_count((string) $reg['lat_aprox'], '.') === 1
    && strlen(substr((string) $reg['lat_aprox'], strpos((string) $reg['lat_aprox'], '.') + 1)) <= 2
    && strlen(substr((string) $reg['lon_aprox'], strpos((string) $reg['lon_aprox'], '.') + 1)) <= 2,
    'planob_registros guarda só coordenadas arredondadas a 2 casas: '
    . ($reg ? $reg['lat_aprox'] . ',' . $reg['lon_aprox'] : 'sem registro'));

// Usa a fixture com paradas/postos reserva para testar o descarte no endpoint HTTP.
$postoParaDescartar = (int) $PLANO['paradas'][0]['posto']['id'];
$stmt = pbPdo()->prepare('UPDATE viagens_ativas SET plano_json = ? WHERE id = ?');
$stmt->execute([json_encode($PLANO, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $viagens['plus']]);
$rDesc = pbCurl($base . '/api/viagem_descartar.php', [
    CURLOPT_POST => true,
    CURLOPT_COOKIEFILE => $cookies['plus'],
    CURLOPT_COOKIEJAR => $cookies['plus'],
    CURLOPT_POSTFIELDS => json_encode([
        'csrf_token' => $csrf['plus'], 'posto_id' => $postoParaDescartar,
        'motivo' => 'carregador_fora_do_ar',
    ]),
]);
pbLinha('  viagem_descartar(posto ' . $postoParaDescartar . '): HTTP ' . $rDesc['status'] . ' ' . $rDesc['bruto']);
pbOk(($rDesc['json']['ok'] ?? false) === true && in_array($postoParaDescartar, etripDescartesIdsVigentes((int) $viagens['plus']), true),
    'viagem_descartar marca "fora de uso nesta viagem" e bloqueia o posto');

// Comparação feita no próprio MySQL (NOW() e expira_em usam o mesmo fuso).
$stmt = pbPdo()->prepare('SELECT TIMESTAMPDIFF(SECOND, NOW(), expira_em) / 3600
    FROM postos_descartados WHERE viagem_ativa_id = ? ORDER BY id DESC LIMIT 1');
$stmt->execute([$viagens['plus']]);
$horasDescarte = (float) $stmt->fetchColumn();
pbOk($horasDescarte > PLANOB_DESCARTE_HORAS - 0.2 && $horasDescarte <= PLANOB_DESCARTE_HORAS + 0.1,
    'descarte expira em PLANOB_DESCARTE_HORAS (' . PLANOB_DESCARTE_HORAS . 'h), calculado=' . round($horasDescarte, 2) . 'h');
// Expira o descarte e confirma que deixa de valer.
$stmt = pbPdo()->prepare('UPDATE postos_descartados SET expira_em = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE viagem_ativa_id = ?');
$stmt->execute([$viagens['plus']]);
pbOk(!in_array($postoParaDescartar, etripDescartesIdsVigentes((int) $viagens['plus']), true),
    'descarte expirado deixa de bloquear o posto');
pbOk(PLANOB_DESCARTE_HORAS === 12, 'constante PLANOB_DESCARTE_HORAS = 12');

// Encerrar viagem apaga viagem ativa, descartes e registros (cascata).
$rFim = pbCurl($base . '/api/viagem_encerrar.php', [
    CURLOPT_POST => true,
    CURLOPT_COOKIEFILE => $cookies['plus'],
    CURLOPT_COOKIEJAR => $cookies['plus'],
    CURLOPT_POSTFIELDS => json_encode(['csrf_token' => $csrf['plus']]),
]);
pbOk(($rFim['json']['ok'] ?? false) === true, 'viagem_encerrar apaga a viagem ativa');
pbOk(etripViagemAtivaPorId((int) $viagens['plus'], $idsUsuarios['plus'], 'sessao') === null,
    'viagem ativa não existe mais após encerrar');

// Limpeza: encerra a viagem do visitante de teste e remove os usuários de teste
// (o ON DELETE CASCADE limpa viagens ativas, descartes e registros destes).
pbCurl($base . '/api/viagem_encerrar.php', [
    CURLOPT_POST => true,
    CURLOPT_COOKIEFILE => $cookies['visitante'],
    CURLOPT_COOKIEJAR => $cookies['visitante'],
    CURLOPT_POSTFIELDS => json_encode(['csrf_token' => $csrf['visitante']]),
]);
foreach ($idsUsuarios as $id) {
    $stmt = pbPdo()->prepare('DELETE FROM usuarios WHERE id = ?');
    $stmt->execute([$id]);
}
$restoTeste = (int) pbPdo()->query(
    "SELECT COUNT(*) FROM usuarios WHERE email LIKE 'planob_teste_%@etrip.invalid'"
)->fetchColumn();
pbOk($restoTeste === 0, 'dados de teste removidos do banco ao encerrar (nenhum DROP)');
if ($rotaAnterior !== false) {
    $stmt = pbPdo()->prepare(
        'UPDATE cache_api SET resposta = ?, criado_em = ?, expira_em = ? WHERE chave_hash = ?'
    );
    $stmt->execute([
        $rotaAnterior['resposta'], $rotaAnterior['criado_em'], $rotaAnterior['expira_em'], $hashRotaTeste,
    ]);
} else {
    $stmt = pbPdo()->prepare('DELETE FROM cache_api WHERE chave_hash = ?');
    $stmt->execute([$hashRotaTeste]);
}
$pid = (int) @file_get_contents($pidArquivo);
if ($pid > 0) {
    exec('kill ' . $pid . ' 2>/dev/null');
}

pbLinha('');
pbLinha('RESULTADO: ' . ($falhas === 0 ? 'TODOS OS TESTES DO PLANO B PASSARAM'
    : $falhas . ' FALHA(S) em ' . $totalAfirmacoes . ' afirmações'));
pbLinha('Textos fixos: "' . PLANOB_TEXTO_ESTIMATIVA . '"');
pbLinha('                "' . PLANOB_TEXTO_POSTO_NOVO . '"');
exit($falhas === 0 ? 0 : 1);
