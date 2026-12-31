<?php
/**
 * PlanoBServico — motor do Plano B (Níveis 1, 2 e 3), funções puras e testáveis.
 *
 * Não lê POST, não escreve banco, não imprime nada. A viagem ativa auditada vem
 * SEMPRE do servidor (nunca do cliente). Toda conversão km -> bateria usa
 * CalculoServico::calcular() através de etripMotorChegada(), todo plano passa
 * por etripMotorAuditar(), e o piso de 10% é RESERVA_MINIMA_PERCENTUAL.
 *
 * Nenhuma fórmula própria de consumo: quando o consumo real passou do previsto
 * (motivo "bateria_abaixo_do_previsto"), usa-se o maior entre o consumo nominal
 * e o consumo observado, com PLANOB_MARGEM_EXTRA_CONSUMO somada ao
 * FATOR_SEGURANCA_CONSUMO já existente no motor.
 */

require_once __DIR__ . '/PlanoBConfig.php';
require_once __DIR__ . '/ParadasConfig.php';
require_once __DIR__ . '/ParadasServico.php';
require_once __DIR__ . '/GoogleMapsLinks.php';

/** Valida uma coordenada geográfica. */
function etripPlanobPontoValido($lat, $lon): bool
{
    if (!is_numeric($lat) || !is_numeric($lon)) {
        return false;
    }
    $lat = (float) $lat;
    $lon = (float) $lon;
    return is_finite($lat) && is_finite($lon)
        && $lat >= -90 && $lat <= 90 && $lon >= -180 && $lon <= 180;
}

/** Distância em linha reta (pré-filtro; nunca usada como confirmação isolada). */
function etripPlanobRetaKm(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    return etripDistanciaKm($lat1, $lon1, $lat2, $lon2);
}

/**
 * Posição do motorista projectada sobre a geometria do plano original (km percorridos).
 * Devolve null se a posição estiver longe da rota planejada.
 */
function etripPlanobKmNaGeometria(array $plano, float $lat, float $lon): ?float
{
    $geometria = (array) ($plano['geometria'] ?? []);
    if (count($geometria) < 2) {
        return null;
    }
    $projecao = etripGeometriaProjecao($geometria, $lat, $lon);
    if ((float) $projecao['distancia_km'] > CORREDOR_MAXIMO_KM * 2) {
        return null;
    }
    return max(0.0, (float) $projecao['km']);
}

/** Distância ao longo da geometria salva entre dois km, com desvios dos postos. */
function etripPlanobDistanciaNaGeometria(array $plano, float $kmDe, float $kmAte, float $desvioDe = 0.0, float $desvioAte = 0.0): ?float
{
    $distancia = ($kmAte - $kmDe) + $desvioDe + $desvioAte;
    $total = (float) ($plano['distancia_km'] ?? 0);
    if ($distancia <= TOLERANCIA_KM || $total <= 0) {
        return null;
    }
    return round($distancia, 2);
}

/**
 * Bateria prevista no km atual segundo o plano original (interpolação linear
 * dentro do trecho correspondente). Usada para comparar com a bateria informada.
 */
function etripPlanobBateriaPrevista(array $plano, float $kmAtual): ?float
{
    $trechos = (array) ($plano['trechos'] ?? []);
    if (!$trechos) {
        return isset($plano['percentual_saida']) ? (float) $plano['percentual_saida'] : null;
    }
    $primeiro = (array) $trechos[0];
    $bateria = (float) ($primeiro['bateria_saida'] ?? $plano['percentual_saida'] ?? 0);
    if ($kmAtual <= TOLERANCIA_KM) {
        return $bateria;
    }
    foreach ($trechos as $trecho) {
        $trecho = (array) $trecho;
        $fim = (float) ($trecho['km_acumulado'] ?? 0);
        if ($fim >= $kmAtual) {
            $inicio = max(0.0, $fim - (float) ($trecho['distancia_km'] ?? 0));
            $fracao = $fim > $inicio ? ($kmAtual - $inicio) / ($fim - $inicio) : 1.0;
            $fracao = max(0.0, min(1.0, $fracao));
            return $bateria + ((float) $trecho['bateria_chegada'] - $bateria) * $fracao;
        }
        $bateria = (float) $trecho['bateria_chegada'];
    }
    return $bateria;
}

/**
 * Consumo efetivo e fator de segurança quando a bateria real ficou abaixo da prevista.
 * Nunca altera CalculoServico: apenas escolhe o maior consumo e soma a margem extra
 * ao FATOR_SEGURANCA_CONSUMO já aplicado por etripMotorChegada().
 */
function etripPlanobConsumoEfetivo(
    array $carro,
    ?string $motivo,
    ?float $bateriaPrevista,
    float $bateriaInformada,
    float $kmDesdeUltimaPartida
): array {
    $nominal = (float) ($carro['consumo_kwh_km'] ?? 0);
    $capacidade = (float) ($carro['bateria_kwh'] ?? 0);
    $fator = FATOR_SEGURANCA_CONSUMO;
    $observado = null;
    $usouObservado = false;

    if ($motivo === 'bateria_abaixo_do_previsto'
        && $bateriaPrevista !== null && $bateriaPrevista > $bateriaInformada + 0.5
        && $kmDesdeUltimaPartida > 1.0 && $capacidade > 0
    ) {
        $perdaKwh = ($bateriaPrevista - $bateriaInformada) / 100 * $capacidade;
        $observado = max(0.0, ($nominal * $kmDesdeUltimaPartida + $perdaKwh) / $kmDesdeUltimaPartida);
        if ($observado > $nominal) {
            $usouObservado = true;
            $fator = FATOR_SEGURANCA_CONSUMO * PLANOB_MARGEM_EXTRA_CONSUMO;
        }
    }

    return [
        'consumo' => max($nominal, $observado ?? 0.0),
        'fator' => $fator,
        'consumo_observado' => $observado,
        'usou_observado' => $usouObservado,
        'bateria_prevista' => $bateriaPrevista,
    ];
}

/** Completa os campos de um posto (reserva, consultado ou de emergência) sem inventar dados. */
function etripPlanobNormalizarPosto(array $posto, array $postosConhecidos = []): array
{
    $id = (int) ($posto['id'] ?? 0);
    $lat = (float) ($posto['lat'] ?? 0);
    $lon = (float) ($posto['lon'] ?? 0);
    $base = $posto;
    foreach ($postosConhecidos as $conhecido) {
        $conhecido = (array) $conhecido;
        if ((int) ($conhecido['id'] ?? -1) === $id
            && abs((float) ($conhecido['lat'] ?? 999) - $lat) < 0.00001
            && abs((float) ($conhecido['lon'] ?? 999) - $lon) < 0.00001
        ) {
            $base = array_merge($conhecido, $posto);
            break;
        }
    }
    $conectores = array_values((array) ($base['conectores'] ?? []));
    $potencias = array_column($conectores, 'potencia_kw');
    return [
        'id' => $id,
        'nome' => (string) ($base['nome'] ?? ('Carregador ' . $id)),
        'endereco' => (string) ($base['endereco'] ?? ''),
        'cidade' => (string) ($base['cidade'] ?? ''),
        'uf' => (string) ($base['uf'] ?? ''),
        'lat' => $lat,
        'lon' => $lon,
        'status' => (string) ($base['status'] ?? 'desconhecido'),
        'atualizado_em' => $base['atualizado_em'] ?? null,
        'conectores' => $conectores,
        'potencia_max_kw' => (float) ($base['potencia_max_kw'] ?? ($potencias ? max($potencias) : 0)),
        'potencia_efetiva_kw' => (float) ($base['potencia_efetiva_kw'] ?? 0),
        'distancia_rota_km' => (float) ($base['distancia_rota_km'] ?? 0),
        'desvio_km' => (float) ($base['desvio_km'] ?? 0),
        'idade_dias' => $base['idade_dias'] ?? null,
        'pontos_carga' => max(1, (int) ($base['pontos_carga'] ?? (count($conectores) ?: 1))),
        'fonte' => (string) ($base['fonte'] ?? 'cache'),
    ];
}

/**
 * Confirma um trecho com o AUDITOR do motor: reconstrói o mini-plano no mesmo
 * formato de etripMotorMontarPlano() e chama etripMotorAuditar().
 * O nó de destino é 'destino' para não aplicar o teto de carga da origem
 * (se o motorista estiver com 90%, ele não está "carregando" Acima do teto).
 */
function etripPlanobAuditarTrecho(
    array $postoNorm,
    float $distanciaKm,
    float $bateria,
    array $carro,
    float $consumo,
    float $fator,
    ?float $distanciaRotaKm = null
): ?array {
    if ($distanciaKm <= TOLERANCIA_KM) {
        return null;
    }
    if (($postoNorm['status'] ?? '') === 'fora_de_servico') {
        return null;
    }
    if (!etripPostoCompativel($postoNorm, etripConectoresAceitos($carro['conector'] ?? ''))) {
        return null;
    }
    if ($distanciaRotaKm !== null && $distanciaRotaKm > CORREDOR_MAXIMO_KM) {
        return null;
    }
    $info = etripMotorChegada(
        (float) ($carro['bateria_kwh'] ?? 0), $consumo, $bateria,
        $distanciaKm, RESERVA_MINIMA_PERCENTUAL, $fator
    );
    if ($info === null || $info['chegada'] < RESERVA_MINIMA_PERCENTUAL) {
        return null;
    }
    $minutos = max(1, (int) round($distanciaKm / VELOCIDADE_MEDIA_KMH * 60));
    $mini = [
        'distancia_km' => $distanciaKm,
        'duracao_min' => $minutos,
        'nos' => [
            ['tipo' => 'origem', 'km' => 0.0, 'desvio' => 0.0],
            ['tipo' => 'destino', 'km' => $distanciaKm, 'desvio' => 0.0],
        ],
        'trechos' => [[
            'de' => 'origem', 'para' => 'destino',
            'distancia_km' => $distanciaKm, 'minutos' => $minutos,
            'bateria_saida' => $bateria, 'bateria_chegada' => $info['chegada'],
        ]],
        '_saidas' => [0 => $bateria],
        '_chegadas' => [0 => $bateria, 1 => $info['chegada']],
    ];
    $ctx = [
        'bateria_inicial' => $bateria,
        'capacidade' => (float) ($carro['bateria_kwh'] ?? 0),
        'consumo' => $consumo,
        'reserva_final' => RESERVA_MINIMA_PERCENTUAL,
        'aceitos' => etripConectoresAceitos($carro['conector'] ?? ''),
    ];
    $auditoria = etripMotorAuditar($mini, $ctx);
    if (!$auditoria['ok']) {
        return null;
    }
    return ['chegada' => $info['chegada'], 'minutos' => $minutos];
}

/**
 * Distância real de rota entre a posição atual e um posto:
 * 1) ORS/cache quando disponível (confirmação real);
 * 2) geometria salva do plano original quando cobre os dois pontos;
 * 3) só linha reta -> NUNCA confirma (fonte local, confirmada=false).
 */
function etripPlanobDistanciaRota(array $contexto, float $lat1, float $lon1, float $lat2, float $lon2, ?array &$estat = null): array
{
    $rota = $contexto['rota_calcular'] ?? null;
    if (is_callable($rota)) {
        if ($estat !== null) {
            $estat['consultas_ors']++;
        }
        $resposta = (array) $rota($lat1, $lon1, $lat2, $lon2);
        if (isset($resposta['distancia_km']) && (float) $resposta['distancia_km'] > 0) {
            return [
                'distancia_km' => round((float) $resposta['distancia_km'], 2),
                'duracao_min' => max(1, (int) ($resposta['duracao_min'] ?? round((float) $resposta['distancia_km'] / VELOCIDADE_MEDIA_KMH * 60))),
                'fonte' => (string) ($resposta['fonte'] ?? 'cache'),
                'confirmada' => (string) ($resposta['fonte'] ?? 'cache') !== 'local',
            ];
        }
    }
    return [
        'distancia_km' => round(etripPlanobRetaKm($lat1, $lon1, $lat2, $lon2), 2),
        'duracao_min' => max(1, (int) round(etripPlanobRetaKm($lat1, $lon1, $lat2, $lon2) / VELOCIDADE_MEDIA_KMH * 60)),
        'fonte' => 'local',
        'confirmada' => false,
    ];
}

/** Links oficiais de navegação para um posto. */
function etripPlanobLinksPosto(array $posto): array
{
    return [
        'navegar' => etripGoogleMapsLinkNavegar($posto['lat'] ?? null, $posto['lon'] ?? null),
        'ver_no_maps' => etripGoogleMapsLinkBusca($posto['lat'] ?? null, $posto['lon'] ?? null),
    ];
}

/** Avisos sem repetição. */
function etripPlanobAvisar(array &$avisos, string $texto): void
{
    etripMotorAvisar($avisos, $texto);
}

/** Resultado vazio/padrão do Plano B. */
function etripPlanobRespostaBase(string $nivel): array
{
    return [
        'nivel' => (int) preg_replace('/[^0-9]/', '', $nivel),
        'alternativas' => [],
        'avisos' => [],
        'fonte' => 'api',
        'orientacoes_emergencia' => [],
        'texto_estimativa' => PLANOB_TEXTO_ESTIMATIVA,
        'texto_posto_novo' => PLANOB_TEXTO_POSTO_NOVO,
        'posto_a_descartar' => null,
        'estatisticas' => ['consultas_ocm' => 0, 'consultas_ors' => 0],
        'consumo_efetivo' => null,
    ];
}

/** Lista de postos do contexto (injetada ou via callback de busca por região). */
function etripPlanobPostosDaRegiao(array $contexto, float $lat, float $lon, float $raio, array &$estat): array
{
    if (isset($contexto['postos']) && !isset($contexto['buscar_postos'])) {
        $encontrados = [];
        foreach ((array) $contexto['postos'] as $posto) {
            if (is_numeric($posto['lat'] ?? null) && is_numeric($posto['lon'] ?? null)
                && etripPlanobRetaKm($lat, $lon, (float) $posto['lat'], (float) $posto['lon']) <= $raio) {
                $encontrados[] = $posto;
            }
        }
        return ['fonte' => 'api', 'aviso' => null, 'postos' => $encontrados];
    }
    $buscar = $contexto['buscar_postos'] ?? null;
    if (is_callable($buscar)) {
        return (array) $buscar($lat, $lon, $raio);
    }
    return ['fonte' => 'local', 'aviso' => null, 'postos' => []];
}

/**
 * NÍVEL 1 — posto reserva guardado na parada correspondente do plano ativo.
 * Instantâneo: sem chamada à API quando a geometria salva cobre o trecho.
 * Se o posto reserva não alcançar 10% (auditoria), devolve null para Nível 2.
 */
function etripPlanobNivel1(
    array $plano,
    array $entrada,
    array $consumoEfetivo,
    array $contexto,
    array &$estat
): ?array {
    $carro = (array) ($contexto['carro'] ?? []);
    $paradas = (array) ($plano['paradas'] ?? []);
    $postosConhecidos = (array) ($plano['postos_consultados'] ?? []);
    $postoFalhoId = $entrada['posto_falho_id'] ?? null;
    $lat = (float) $entrada['lat'];
    $lon = (float) $entrada['lon'];
    $bateria = (float) $entrada['bateria'];
    $descartes = array_map('intval', (array) ($contexto['descartes_ids'] ?? []));

    $parada = null;
    if ($postoFalhoId !== null) {
        foreach ($paradas as $candidata) {
            if ((int) (($candidata['posto'] ?? [])['id'] ?? -1) === (int) $postoFalhoId) {
                $parada = $candidata;
                break;
            }
        }
    } else {
        $kmAtual = etripPlanobKmNaGeometria($plano, $lat, $lon);
        if ($kmAtual !== null) {
            foreach ($paradas as $candidata) {
                if ((float) ($candidata['km_acumulado'] ?? 0) >= $kmAtual - TOLERANCIA_KM) {
                    $parada = $candidata;
                    break;
                }
            }
            if ($parada === null && $paradas) {
                $parada = $paradas[count($paradas) - 1];
            }
        }
    }
    if ($parada === null || empty($parada['backup']) || !is_array($parada['backup'])) {
        return null;
    }

    $backup = $parada['backup'];
    $backupId = (int) ($backup['id'] ?? 0);
    if ($backupId <= 0 || in_array($backupId, $descartes, true)
        || ($postoFalhoId !== null && $backupId === (int) $postoFalhoId)
        || !etripPlanobPontoValido($backup['lat'] ?? null, $backup['lon'] ?? null)
    ) {
        return null;
    }

    $postoNorm = etripPlanobNormalizarPosto($backup, $postosConhecidos);
    // Pré-filtro em linha reta: se nem em linha reta chega a 10%, nem vale ORS.
    $reta = etripPlanobRetaKm($lat, $lon, $postoNorm['lat'], $postoNorm['lon']);
    $pre = etripPlanobAuditarTrecho(
        $postoNorm, $reta, $bateria, $carro,
        $consumoEfetivo['consumo'], $consumoEfetivo['fator']
    );
    if ($pre === null) {
        return null;
    }

    // Confirmação com geometria real da rota (salva no plano ou ORS com cache).
    $distancia = null;
    $fonte = 'cache';
    $distanciaRotaKm = null;
    $kmAtual = etripPlanobKmNaGeometria($plano, $lat, $lon);
    $geometriaPlano = (array) ($plano['geometria'] ?? []);
    $projBackup = count($geometriaPlano) >= 2
        ? etripGeometriaProjecao($geometriaPlano, $postoNorm['lat'], $postoNorm['lon'])
        : null;
    $kmBackup = $projBackup !== null ? (float) $projBackup['km'] : null;
    if ($projBackup !== null) {
        $distanciaRotaKm = round((float) $projBackup['distancia_km'], 2);
    }
    if ($kmAtual !== null && $kmBackup !== null && $kmBackup > $kmAtual - TOLERANCIA_KM
        && $distanciaRotaKm !== null && $distanciaRotaKm <= CORREDOR_MAXIMO_KM) {
        $desvio = round(FATOR_DESVIO_IDA_E_VOLTA * $distanciaRotaKm, 2);
        $distancia = etripPlanobDistanciaNaGeometria($plano, $kmAtual, $kmBackup, 0.0, $desvio);
        $fonte = 'cache';
    } else {
        $rota = etripPlanobDistanciaRota($contexto, $lat, $lon, $postoNorm['lat'], $postoNorm['lon'], $estat);
        $fonte = $rota['fonte'];
        if (!$rota['confirmada']) {
            return null; // sem geometria real, não confirmamos o Nível 1
        }
        $distancia = $rota['distancia_km'];
    }
    if ($distancia === null || $distancia <= TOLERANCIA_KM) {
        return null;
    }
    $confirmado = etripPlanobAuditarTrecho(
        $postoNorm, $distancia, $bateria, $carro,
        $consumoEfetivo['consumo'], $consumoEfetivo['fator'], $distanciaRotaKm
    );
    if ($confirmado === null) {
        return null;
    }

    $conforto = ($fonte === 'api' || $fonte === 'cache')
        && $confirmado['chegada'] >= CONFORTO_CHEGADA_POSTO_PERCENTUAL
        && $postoNorm['status'] === 'operacional';
    $resposta = etripPlanobRespostaBase('1');
    $resposta['alternativas'] = [[
        'posto' => $postoNorm,
        'distancia_km' => round($distancia, 1),
        'bateria_chegada' => (int) round($confirmado['chegada']),
        'tempo_min' => $confirmado['minutos'],
        'posto_reserva_seguinte' => null,
        'classificacao' => $conforto ? 'segura' : 'com_atencao',
        'motivo_curto' => 'Posto reserva da parada, confirmado com a bateria atual.',
        'links' => etripPlanobLinksPosto($postoNorm),
        'fonte' => $fonte,
        'plano_atualizado' => null,
    ]];
    $resposta['fonte'] = $fonte;
    $resposta['posto_a_descartar'] = $postoFalhoId !== null ? (int) $postoFalhoId : null;
    etripPlanobAvisar($resposta['avisos'], 'Posto reserva da sua parada: confirme o carregador antes de seguir.');
    etripPlanobAvisar($resposta['avisos'], PLANOB_TEXTO_POSTO_NOVO);
    if ($fonte === 'local') {
        etripPlanobAvisar($resposta['avisos'], PLANOB_TEXTO_DADOS_DESATUALIZADOS);
    }
    return $resposta;
}

/**
 * NÍVEL 2 — replaneja a partir da posição e bateria atuais usando o motor
 * etripParadasCalcular(), excluindo TODOS os descartes vigentes e mantendo
 * corredor, auditoria e piso de 10%. Até 3 alternativas distintas (ETRIP+).
 */
function etripPlanobNivel2(
    array $plano,
    array $entrada,
    array $consumoEfetivo,
    array $contexto,
    array &$estat
): ?array {
    $carro = (array) ($contexto['carro'] ?? []);
    $lat = (float) $entrada['lat'];
    $lon = (float) $entrada['lon'];
    $bateria = (float) $entrada['bateria'];
    $descartes = array_map('intval', (array) ($contexto['descartes_ids'] ?? []));
    $postoFalhoId = $entrada['posto_falho_id'] ?? null;
    if ($postoFalhoId !== null && !in_array((int) $postoFalhoId, $descartes, true)) {
        $descartes[] = (int) $postoFalhoId;
    }

    $destino = (array) ($plano['destino'] ?? []);
    if (!etripPlanobPontoValido($destino['lat'] ?? null, $destino['lon'] ?? null)) {
        return null;
    }
    $destinoLat = (float) $destino['lat'];
    $destinoLon = (float) $destino['lon'];

    // Rota real da posição atual até o destino original (cache -> ORS -> geometria salva).
    $rota = etripPlanobDistanciaRota($contexto, $lat, $lon, $destinoLat, $destinoLon, $estat);
    $rotaSaida = $contexto['rota_a_destino'] ?? null;
    $respostaRotaSaida = is_callable($rotaSaida)
        ? (array) $rotaSaida($lat, $lon, $destinoLat, $destinoLon)
        : [];
    $geometriaRestante = (array) ($respostaRotaSaida['geometria'] ?? $respostaRotaSaida);
    $fonteRota = $rota['fonte'];
    if (count($geometriaRestante) < 2) {
        $kmAtual = etripPlanobKmNaGeometria($plano, $lat, $lon);
        $total = (float) ($plano['distancia_km'] ?? 0);
        if ($kmAtual === null || $total <= $kmAtual) {
            $geometriaRestante = [[$lat, $lon], [$destinoLat, $destinoLon]];
            $distanciaRestante = $rota['distancia_km'];
            $duracaoRestante = $rota['duracao_min'];
            $fonteRota = 'local';
        } else {
            $geometriaSalva = (array) ($plano['geometria'] ?? []);
            $geometriaRestante = [[$lat, $lon]];
            foreach ($geometriaSalva as $ponto) {
                $proj = etripGeometriaProjecao($geometriaSalva, (float) $ponto[0], (float) $ponto[1]);
                if ((float) $proj['km'] > $kmAtual + TOLERANCIA_KM) {
                    $geometriaRestante[] = [(float) $ponto[0], (float) $ponto[1]];
                }
            }
            $geometriaRestante[] = [$destinoLat, $destinoLon];
            $distanciaRestante = round($total - $kmAtual + (float) ($plano['desvio_restante_km'] ?? 0), 2);
            $duracaoRestante = max(1, (int) round(
                (float) ($plano['duracao_min'] ?? 0) * ($distanciaRestante / max(1.0, $total))
            ));
            $fonteRota = 'local';
        }
    } else {
        $distanciaRestante = (float) ($respostaRotaSaida['distancia_km'] ?? $rota['distancia_km']);
        $duracaoRestante = (int) ($respostaRotaSaida['duracao_min'] ?? $rota['duracao_min']);
        if (isset($respostaRotaSaida['fonte'])) {
            $fonteRota = (string) $respostaRotaSaida['fonte'];
        }
    }
    if ($distanciaRestante <= 0) {
        return null;
    }

    $segundoPedido = (int) ($contexto['pedidos_nivel_2'] ?? 0) >= 1;
    $conforto = $segundoPedido ? PLANOB_CONFORTO_SEGUNDO_PEDIDO_PERCENTUAL : CONFORTO_CHEGADA_POSTO_PERCENTUAL;
    $excluidosLocalmente = [];
    $resposta = etripPlanobRespostaBase('2');
    $resposta['posto_a_descartar'] = $postoFalhoId !== null ? (int) $postoFalhoId : null;
    $resposta['conforto_chegada'] = $conforto;
    $resposta['segundo_pedido'] = $segundoPedido;

    for ($tentativa = 0; $tentativa < PLANOB_MAX_ALTERNATIVAS_PLUS; $tentativa++) {
        $bloqueados = array_values(array_unique(array_merge($descartes, $excluidosLocalmente)));
        $entradaMotor = [
            'geometria' => $geometriaRestante,
            'distancia_km' => $distanciaRestante,
            'duracao_min' => $duracaoRestante,
            'carro' => $carro,
            'bateria_inicial_percentual' => $bateria,
            'bateria_desejada_percentual' => (float) ($plano['percentual_chegada'] ?? 20),
            'origem_lat' => $lat,
            'origem_lon' => $lon,
            'destino_lat' => $destinoLat,
            'destino_lon' => $destinoLon,
            'fonte_rota' => $fonteRota,
            'conforto_chegada_percentual' => $conforto,
            'preferir_mais_pontos_carga' => $segundoPedido,
            'buscar_cidades' => $contexto['buscar_cidades'] ?? null,
            'rota_com_paradas' => $contexto['rota_com_paradas'] ?? null,
        ];
        // Filtro eliminatório: nenhum descartado entra no motor, nem como candidato.
        $entradaMotor['buscar_postos'] = function (float $pLat, float $pLon, float $raio) use ($contexto, $bloqueados, &$estat): array {
            $res = etripPlanobPostosDaRegiao($contexto, $pLat, $pLon, $raio, $estat);
            $filtrados = array_values(array_filter(
                (array) ($res['postos'] ?? []),
                fn($p) => !in_array((int) ($p['id'] ?? -1), $bloqueados, true)
            ));
            return ['fonte' => $res['fonte'] ?? 'local', 'aviso' => $res['aviso'] ?? null, 'postos' => $filtrados];
        };
        if (isset($contexto['buscar_postos'])) {
            $estat['consultas_ocm']++;
        }
        $planoNovo = etripParadasCalcular($entradaMotor);
        $estat['consultas_ors'] += (int) ($planoNovo['consultas_ors'] ?? 0);
        if (!empty($planoNovo['erro']) || empty($planoNovo['paradas'])) {
            break;
        }
        $primeira = (array) $planoNovo['paradas'][0];
        $posto = etripPlanobNormalizarPosto((array) ($primeira['posto'] ?? []), (array) ($planoNovo['postos_consultados'] ?? []));
        $primeiroTrecho = (array) ($planoNovo['trechos'][0] ?? []);
        if (!in_array((int) $posto['id'], $excluidosLocalmente, true)) {
            $excluidosLocalmente[] = (int) $posto['id'];
        }
        $classificacao = (string) ($planoNovo['classificacao_seguranca'] ?? 'com_atencao');
        $classificacao = $classificacao === 'seguro' && ($planoNovo['fonte'] ?? 'local') !== 'local'
            ? 'segura' : 'com_atencao';

        $planoAtualizado = $planoNovo;
        $planoAtualizado['origem'] = ['nome' => 'Sua posição atual', 'lat' => $lat, 'lon' => $lon];
        $planoAtualizado['destino'] = $destino;
        $planoAtualizado['percentual_saida'] = $bateria;
        $planoAtualizado['links_google_maps'] = etripGoogleMapsLinksViagem(
            $planoAtualizado['origem'], $planoAtualizado['paradas'], $destino
        )['links'];
        foreach ($planoAtualizado['paradas'] as &$p) {
            $p['link_navegar'] = etripGoogleMapsLinkNavegar($p['posto']['lat'] ?? null, $p['posto']['lon'] ?? null);
        }
        unset($p);

        $resposta['alternativas'][] = [
            'posto' => $posto,
            'distancia_km' => round((float) ($primeiroTrecho['distancia_km'] ?? $posto['distancia_km'] ?? 0), 1),
            'bateria_chegada' => (int) round((float) ($primeira['bateria_chegada'] ?? 0)),
            'tempo_min' => (int) ($primeiroTrecho['minutos'] ?? 0),
            'posto_reserva_seguinte' => $primeira['backup'] ?? null,
            'classificacao' => $classificacao,
            'motivo_curto' => (string) ($primeira['motivo'] ?? 'Replanejamento com posição e bateria atuais.'),
            'links' => etripPlanobLinksPosto($posto),
            'fonte' => (string) ($planoNovo['fonte'] ?? 'local'),
            'plano_atualizado' => $planoAtualizado,
        ];
        etripPlanobAvisar($resposta['avisos'], (string) ($planoNovo['avisos'][0] ?? ''));
        if (count($resposta['alternativas']) >= PLANOB_MAX_ALTERNATIVAS_PLUS) {
            break;
        }
    }

    if (!$resposta['alternativas']) {
        return null;
    }
    $usouFallback = ($resposta['fonte'] ?? '') === 'local';
    foreach ($resposta['alternativas'] as $alt) {
        if (($alt['fonte'] ?? '') === 'local') {
            $usouFallback = true;
        }
    }
    foreach ($resposta['avisos'] as $aviso) {
        if (strpos($aviso, 'desatualiz') !== false || stripos($aviso, 'fallback') !== false
            || stripos($aviso, 'indisponível') !== false) {
            $usouFallback = true;
        }
    }
    if ($usouFallback) {
        etripPlanobAvisar($resposta['avisos'], PLANOB_TEXTO_DADOS_DESATUALIZADOS);
    }
    etripPlanobAvisar($resposta['avisos'], PLANOB_TEXTO_POSTO_NOVO);
    if ($segundoPedido) {
        etripPlanobAvisar(
            $resposta['avisos'],
            'Segundo pedido nesta viagem: aumentamos o conforto de chegada para 20% e priorizamos postos com mais pontos de carga.'
        );
    }
    $fontes = array_column($resposta['alternativas'], 'fonte');
    $resposta['fonte'] = in_array('local', $fontes, true) ? 'local'
        : (in_array('api', $fontes, true) ? 'api' : 'cache');
    return $resposta;
}

/**
 * NÍVEL 3 — emergência: posto compatível e operacional mais próximo alcançável
 * dentro de PLANOB_RAIO_EMERGENCIA_KM com chegada >= 10%, ou só orientações.
 * Usado também pela ajuda simples do Free (sem memória de descartes).
 */
function etripPlanobEmergencia(array $entrada, array $consumoEfetivo, array $contexto, array &$estat): array
{
    $resposta = etripPlanobRespostaBase('3');
    $resposta['classificacao'] = 'emergencia';
    $resposta['orientacoes_emergencia'] = PLANOB_ORIENTACOES_EMERGENCIA;
    $resposta['fonte'] = 'local';
    etripPlanobAvisar($resposta['avisos'], PLANOB_TEXTO_POSTO_NOVO);

    $carro = (array) ($contexto['carro'] ?? []);
    $lat = (float) $entrada['lat'];
    $lon = (float) $entrada['lon'];
    $bateria = (float) $entrada['bateria'];
    $descartes = array_map('intval', (array) ($contexto['descartes_ids'] ?? []));
    $postoFalhoId = $entrada['posto_falho_id'] ?? null;

    $busca = etripPlanobPostosDaRegiao($contexto, $lat, $lon, PLANOB_RAIO_EMERGENCIA_KM, $estat);
    $fonteBusca = (string) ($busca['fonte'] ?? 'local');
    if (!empty($busca['aviso'])) {
        etripPlanobAvisar($resposta['avisos'], (string) $busca['aviso']);
    }
    $melhor = null;
    $melhorDistancia = INF;

    foreach ((array) ($busca['postos'] ?? []) as $postoBruto) {
        $posto = etripPlanobNormalizarPosto((array) $postoBruto);
        if (!etripPlanobPontoValido($posto['lat'], $posto['lon'])) {
            continue;
        }
        if (in_array($posto['id'], $descartes, true)
            || ($postoFalhoId !== null && $posto['id'] === (int) $postoFalhoId)) {
            continue;
        }
        if ($posto['status'] !== 'operacional'
            || !etripPostoCompativel($posto, etripConectoresAceitos($carro['conector'] ?? ''))) {
            continue;
        }
        $reta = etripPlanobRetaKm($lat, $lon, $posto['lat'], $posto['lon']);
        if ($reta > PLANOB_RAIO_EMERGENCIA_KM) {
            continue;
        }
        $rota = etripPlanobDistanciaRota($contexto, $lat, $lon, $posto['lat'], $posto['lon']);
        if ($rota['distancia_km'] > PLANOB_RAIO_EMERGENCIA_KM) {
            continue;
        }
        if ($rota['distancia_km'] >= $melhorDistancia) {
            continue;
        }
        // Emergência NÃO exige o piso de 10% (quando a bateria já está baixa,
        // nenhum posto poderia cumpri-lo): apenas estima a chegada com o mesmo
        // CalculoServico::calcular() via etripMotorChegada(), sem fórmula própria.
        $chegadaInfo = etripMotorChegada(
            (float) ($carro['bateria_kwh'] ?? 0),
            $consumoEfetivo['consumo'],
            $bateria,
            $rota['distancia_km'],
            0.0,
            $consumoEfetivo['fator']
        );
        if ($chegadaInfo === null || $chegadaInfo['chegada'] < 1) {
            continue;
        }
        $minutos = max(1, (int) ($rota['duracao_min'] ?? round($rota['distancia_km'] / VELOCIDADE_MEDIA_KMH * 60)));
        $melhorDistancia = $rota['distancia_km'];
        $motivoCurto = 'Posto compatível e operacional mais próximo dentro do raio de emergência.';
        if ($chegadaInfo['chegada'] < RESERVA_MINIMA_PERCENTUAL) {
            $motivoCurto .= ' Bateria estimada abaixo de ' . RESERVA_MINIMA_PERCENTUAL
                . '% na chegada: não é uma alternativa segura.';
        }
        $melhor = [
            'posto' => $posto,
            'distancia_km' => round($rota['distancia_km'], 1),
            'bateria_chegada' => (int) round($chegadaInfo['chegada']),
            'tempo_min' => $minutos,
            'posto_reserva_seguinte' => null,
            'classificacao' => 'emergencia',
            'motivo_curto' => $motivoCurto,
            'links' => etripPlanobLinksPosto($posto),
            'fonte' => $rota['fonte'] === 'local' ? 'local' : $fonteBusca,
            'plano_atualizado' => null,
        ];
    }

    if ($melhor !== null) {
        $resposta['alternativas'][] = $melhor;
        $resposta['fonte'] = $melhor['fonte'];
        if ($melhor['bateria_chegada'] < RESERVA_MINIMA_PERCENTUAL) {
            etripPlanobAvisar(
                $resposta['avisos'],
                'A chegada estimada fica abaixo do mínimo de ' . RESERVA_MINIMA_PERCENTUAL
                . '%. Reduza o consumo e confirme o carregador antes de seguir.'
            );
        }
    } else {
        etripPlanobAvisar(
            $resposta['avisos'],
            'Não encontramos um posto compatível e operacional alcançável com o mínimo de 10% dentro de '
            . PLANOB_RAIO_EMERGENCIA_KM . ' km. Siga as orientações abaixo.'
        );
    }
    if ($resposta['fonte'] === 'local') {
        etripPlanobAvisar($resposta['avisos'], PLANOB_TEXTO_DADOS_DESATUALIZADOS);
    }
    etripPlanobAvisar(
        $resposta['avisos'],
        'Emergência: não prometemos que este posto esteja disponível ou que a chegada seja garantida.'
    );
    return $resposta;
}

/**
 * Ponto de entrada do Plano B.
 *
 * @param array $viagem  plano ativo vindo do servidor: ['plano'=>..., 'carro'=>...]
 * @param array $entrada ['lat','lon','bateria','motivo','posto_falho_id','modo'=>'plus'|'simples']
 * @param array $contexto ['descartes_ids','pedidos_nivel_2','carro','buscar_postos',
 *                         'rota_calcular','rota_a_destino','postos']
 */
function etripPlanobCalcular(array $viagem, array $entrada, array $contexto = []): array
{
    $plano = (array) ($viagem['plano'] ?? []);
    $carro = (array) ($contexto['carro'] ?? $viagem['carro'] ?? []);
    $contexto['carro'] = $carro;
    $lat = (float) ($entrada['lat'] ?? 0);
    $lon = (float) ($entrada['lon'] ?? 0);
    $bateria = max(0.0, min(100.0, (float) ($entrada['bateria'] ?? 0)));
    $motivo = isset($entrada['motivo']) && $entrada['motivo'] !== '' ? (string) $entrada['motivo'] : null;
    $modo = (string) ($entrada['modo'] ?? 'plus') === 'simples' ? 'simples' : 'plus';
    $entrada['motivo'] = $motivo;
    $entrada['lat'] = $lat;
    $entrada['lon'] = $lon;
    $entrada['bateria'] = $bateria;

    $kmAtual = etripPlanobKmNaGeometria($plano, $lat, $lon);
    $bateriaPrevista = etripPlanobBateriaPrevista($plano, $kmAtual ?? 0.0);
    $paradas = (array) ($plano['paradas'] ?? []);
    $kmUltimaPartida = 0.0;
    foreach ($paradas as $parada) {
        if ((float) ($parada['km_acumulado'] ?? 0) <= ($kmAtual ?? 0.0)) {
            $kmUltimaPartida = (float) $parada['km_acumulado'];
        }
    }
    $consumoEfetivo = etripPlanobConsumoEfetivo(
        $carro, $motivo, $bateriaPrevista, $bateria,
        max(0.0, ($kmAtual ?? 0.0) - $kmUltimaPartida)
    );

    $estat = ['consultas_ocm' => 0, 'consultas_ors' => 0];
    // A ajuda simples do Free não usa descartes nem replaneja a viagem inteira.
    if ($modo === 'simples') {
        $contexto['descartes_ids'] = [];
        $resposta = etripPlanobEmergencia($entrada, $consumoEfetivo, $contexto, $estat);
    } elseif ($bateria <= RESERVA_MINIMA_PERCENTUAL) {
        $resposta = etripPlanobEmergencia($entrada, $consumoEfetivo, $contexto, $estat);
    } else {
        $resposta = etripPlanobNivel1($plano, $entrada, $consumoEfetivo, $contexto, $estat);
        if ($resposta === null) {
            $resposta = etripPlanobNivel2($plano, $entrada, $consumoEfetivo, $contexto, $estat);
        }
        if ($resposta === null) {
            $resposta = etripPlanobEmergencia($entrada, $consumoEfetivo, $contexto, $estat);
        }
    }

    $resposta['estatisticas'] = $estat;
    $resposta['consumo_efetivo'] = $consumoEfetivo;
    $resposta['bateria_prevista'] = $bateriaPrevista;
    $resposta['modo'] = $modo;
    $resposta['descarte_expira_horas'] = PLANOB_DESCARTE_HORAS;
    if ($consumoEfetivo['usou_observado']) {
        etripPlanobAvisar(
            $resposta['avisos'],
            'Bateria abaixo do previsto: usamos o consumo observado no trecho com margem extra de 10% sobre o fator de segurança.'
        );
    }
    return $resposta;
}

/**
 * Revalida, no servidor, um plano recém-calculado antes de gravá-lo como viagem ativa.
 * Reconstrói os nós/saídas/chegadas a partir dos trechos (que já vêm auditados)
 * e roda o MESMO auditor do motor.
 */
function etripPlanobAuditarPlanoSalvo(array $plano, array $carro): array
{
    $trechos = (array) ($plano['trechos'] ?? []);
    $paradas = (array) ($plano['paradas'] ?? []);
    if (!$trechos || !isset($plano['geometria']) || count((array) $plano['geometria']) < 2) {
        return ['ok' => false, 'motivo' => 'plano incompleto'];
    }
    $nos = [];
    if (!empty($plano['nos']) && is_array($plano['nos'])) {
        $nos = $plano['nos'];
    } else {
        $nos = [['tipo' => 'origem', 'km' => 0.0, 'desvio' => 0.0]];
        foreach ($paradas as $parada) {
            $posto = (array) ($parada['posto'] ?? []);
            $nos[] = [
                'tipo' => 'posto',
                'km' => (float) ($parada['km_acumulado'] ?? 0),
                'desvio' => (float) ($parada['desvio_km'] ?? ($posto['desvio_km'] ?? 0)),
                'posto' => $posto,
            ];
        }
        $nos[] = ['tipo' => 'destino', 'km' => (float) ($plano['distancia_km'] ?? 0), 'desvio' => 0.0];
    }
    if (count($trechos) !== count($nos) - 1) {
        return ['ok' => false, 'motivo' => 'trechos incompatíveis com as paradas'];
    }
    $saidas = [0 => (float) $trechos[0]['bateria_saida']];
    $chegadas = [0 => (float) $trechos[0]['bateria_saida']];
    foreach ($trechos as $i => $trecho) {
        $chegadas[$i + 1] = (float) $trecho['bateria_chegada'];
        if (isset($trechos[$i + 1])) {
            $saidas[$i + 1] = (float) $trechos[$i + 1]['bateria_saida'];
        }
    }
    $reconstruido = [
        'nos' => $nos,
        'trechos' => $trechos,
        'distancia_km' => (float) ($plano['distancia_km'] ?? 0),
        'duracao_min' => (int) ($plano['duracao_min'] ?? 0),
        '_saidas' => $saidas,
        '_chegadas' => $chegadas,
    ];
    $ctx = [
        'bateria_inicial' => (float) $trechos[0]['bateria_saida'],
        'capacidade' => (float) ($carro['bateria_kwh'] ?? 0),
        'consumo' => (float) ($carro['consumo_kwh_km'] ?? 0),
        'reserva_final' => (float) ($plano['reserva_percentual_plano'] ?? $plano['reserva_percentual_efetiva'] ?? RESERVA_MINIMA_PERCENTUAL),
        'aceitos' => etripConectoresAceitos($carro['conector'] ?? ''),
    ];
    return etripMotorAuditar($reconstruido, $ctx);
}
