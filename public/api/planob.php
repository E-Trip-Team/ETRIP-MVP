<?php
/**
 * api/planob.php — Plano B (Níveis 1, 2 e 3) e ajuda de emergência simples.
 *
 * O plano original NUNCA vem do cliente: é buscado no banco pelo ID da viagem
 * ativa pertencente à sessão/usuário. Free e visitante nunca recebem resultado
 * Plus, mesmo chamando esta URL diretamente.
 */

require_once dirname(__DIR__, 2) . '/bootstrap.php';
require_once ETRIP_RAIZ . '/backend/servicos/PlanoBConfig.php';
require_once ETRIP_RAIZ . '/backend/servicos/PlanoBServico.php';
require_once ETRIP_RAIZ . '/backend/servicos/ViagemAtivaServico.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    etripApiErro('Método não permitido.', 405);
}
if (!etripLimitePermitir('planob', PLANOB_LIMITE_REQ_MINUTO)) {
    etripLimiteExcedido();
}

iniciarSessao();
$dados = etripApiCorpoJsonLimitado(PLANOB_CORPO_MAX_BYTES);
if (!$dados) {
    etripApiErro('Requisição inválida ou muito grande.', 400);
}
if (!etripCsrfValidar($dados['csrf_token'] ?? null)) {
    etripApiErro('Sessão expirada. Atualize a página e tente novamente.', 403);
}

// Validação server-side de todo valor recebido do cliente.
$lat = $dados['lat'] ?? null;
$lon = $dados['lon'] ?? null;
$bateria = $dados['bateria'] ?? null;
if (!etripPlanobPontoValido($lat, $lon) || !is_numeric($bateria)) {
    etripApiErro('Informe uma posição e uma bateria válidas.', 400);
}
$lat = (float) $lat;
$lon = (float) $lon;
$bateria = (float) $bateria;
if ($bateria < 0 || $bateria > 100) {
    etripApiErro('Informe uma bateria entre 0% e 100%.', 400);
}

$motivo = null;
if (array_key_exists('motivo', $dados) && $dados['motivo'] !== null && $dados['motivo'] !== '') {
    if (!is_string($dados['motivo']) || !in_array($dados['motivo'], PLANOB_MOTIVOS, true)) {
        etripApiErro('Motivo não reconhecido.', 400);
    }
    $motivo = $dados['motivo'];
}
$postoFalhoId = null;
if (array_key_exists('posto_falho_id', $dados) && $dados['posto_falho_id'] !== null && $dados['posto_falho_id'] !== '') {
    if (!is_numeric($dados['posto_falho_id']) || (int) $dados['posto_falho_id'] <= 0) {
        etripApiErro('Posto inválido.', 400);
    }
    $postoFalhoId = (int) $dados['posto_falho_id'];
}
$pediuPlus = !empty($dados['plano_b_completo']);

$usuarioId = usuarioLogado() ? idUsuarioLogado() : null;
$sessaoId = etripViagemAtivaSessaoId();
try {
    $viagemAtiva = etripViagemAtivaBuscar($usuarioId, $sessaoId);
} catch (Throwable $e) {
    etripRegistrarFalha('planob', 'falha ao buscar viagem ativa');
    etripApiErro('Não foi possível consultar o Plano B agora. Tente novamente.', 500);
}
if (!$viagemAtiva) {
    etripApiErro('Nenhuma viagem ativa encontrada. Calcule uma rota antes de pedir ajuda.', 400);
}

$plano = $viagemAtiva['plano'];
// O posto falho precisa existir no plano da viagem ativa buscada no servidor.
$idsDoPlano = [];
foreach ((array) ($plano['paradas'] ?? []) as $parada) {
    if (isset($parada['posto']['id'])) {
        $idsDoPlano[] = (int) $parada['posto']['id'];
    }
    if (isset($parada['backup']['id'])) {
        $idsDoPlano[] = (int) $parada['backup']['id'];
    }
}
if ($postoFalhoId !== null && !in_array($postoFalhoId, $idsDoPlano, true)) {
    etripApiErro('O posto informado não pertence a esta viagem.', 400);
}

$plus = souPremium(); // valida plano == plus E plus_ate no servidor
$modo = $plus ? 'plus' : 'simples';
$convitePlus = (!$plus && $usuarioId !== null && $pediuPlus) ? PLANOB_TEXTO_CONVITE_PLUS : null;

$carro = etripBuscarCarro((int) $viagemAtiva['carro_id']);
if (!$carro) {
    etripRegistrarFalha('planob', 'carro da viagem ativa indisponível');
    etripApiErro('Não foi possível consultar o Plano B agora. Tente novamente.', 500);
}

// Descartas vigentes só existem para ETRIP+ (memória da viagem).
$descartesIds = [];
if ($plus) {
    etripDescartesLimparExpirados();
    $descartesIds = etripDescartesIdsVigentes((int) $viagemAtiva['id']);
    if ($postoFalhoId !== null && !in_array($postoFalhoId, $descartesIds, true)) {
        try {
            etripPostoDescartar((int) $viagemAtiva['id'], $postoFalhoId, $motivo ?? 'carregador_fora_do_ar');
            $descartesIds[] = $postoFalhoId;
        } catch (Throwable $e) {
            etripRegistrarFalha('planob', 'falha ao registrar descarte');
        }
    }
}

$contexto = [
    'carro' => $carro,
    'descartes_ids' => $descartesIds,
    'pedidos_nivel_2' => $plus ? etripPlanobContarPedidosNivel2((int) $viagemAtiva['id']) : 0,
    'rota_calcular' => 'etripRotaCalcular',
    'rota_a_destino' => function (float $latO, float $lonO, float $latD, float $lonD): array {
        $r = etripRotaCalcular($latO, $lonO, $latD, $lonD);
        return [
            'fonte' => (string) ($r['fonte'] ?? 'local'),
            'distancia_km' => (float) ($r['distancia_km'] ?? 0),
            'duracao_min' => (int) ($r['duracao_min'] ?? 0),
            'geometria' => (array) ($r['geometria'] ?? []),
        ];
    },
    'buscar_postos' => function (float $pLat, float $pLon, float $raio): array {
        return etripPostosListar($pLat, $pLon, $raio, 100);
    },
    'buscar_cidades' => function (float $pLat, float $pLon): string {
        $r = etripGeocodingReverse($pLat, $pLon);
        return (string) ($r['resultados'][0]['cidade'] ?? '');
    },
    'rota_com_paradas' => 'etripRotaComParadas',
];

$entrada = [
    'lat' => $lat,
    'lon' => $lon,
    'bateria' => $bateria,
    'motivo' => $motivo,
    'posto_falho_id' => $postoFalhoId,
    'modo' => $modo,
];

try {
    $resultado = etripPlanobCalcular(['plano' => $plano, 'carro' => $carro], $entrada, $contexto);
} catch (Throwable $e) {
    etripRegistrarFalha('planob', 'falha ao calcular alternativas');
    etripApiErro('Não foi possível calcular o Plano B agora. Tente novamente.', 500);
}

// Bateria informada mais de 25 pontos diferente da prevista: aceitar, mas avisar.
$prevista = $resultado['bateria_prevista'] ?? null;
if ($prevista !== null && abs($prevista - $bateria) > PLANOB_DIVERGENCIA_BATERIA_AVISO) {
    etripPlanobAvisar(
        $resultado['avisos'],
        'A bateria informada difere bastante da estimativa do plano (' . round($prevista) . '%), mas seguimos com o valor que você digitou.'
    );
}
if ($resultado['fonte'] === 'local') {
    etripPlanobAvisar($resultado['avisos'], PLANOB_TEXTO_DADOS_DESATUALIZADOS);
}

$nivel = (int) $resultado['nivel'];
$textosNivel = [1 => 'Nível 1 · posto reserva', 2 => 'Nível 2 · replanejamento', 3 => 'Nível 3 · emergência'];
$classificacoes = array_column($resultado['alternativas'], 'classificacao');
if ($nivel === 3 || in_array('emergencia', $classificacoes, true)) {
    $classificacaoGeral = 'emergencia';
} elseif (in_array('segura', $classificacoes, true) && $resultado['fonte'] !== 'local') {
    $classificacaoGeral = 'segura';
} else {
    $classificacaoGeral = 'com_atencao';
}

$nivelLog = 'nivel_' . $nivel;
$resultadoLog = $classificacaoGeral . '|' . count($resultado['alternativas']) . ' alternativas';
try {
    etripPlanobRegistrar(
        (int) $viagemAtiva['id'], $motivo, $bateria, $nivelLog,
        $resultadoLog, $lat, $lon
    );
    if ($plus) {
        etripPlanobSessaoSalvar((int) $viagemAtiva['id'], $resultado);
    }
} catch (Throwable $e) {
    etripRegistrarFalha('planob', 'falha ao registrar pedido');
}

etripApiResponder([
    'ok' => true,
    'modo' => $modo,
    'nivel' => $nivel,
    'nivel_texto' => $textosNivel[$nivel] ?? 'Emergência',
    'classificacao' => $classificacaoGeral,
    'alternativas' => $resultado['alternativas'],
    'avisos' => array_values(array_unique(array_filter(
        $resultado['avisos'], fn($a) => is_string($a) && $a !== ''
    ))),
    'fonte' => $resultado['fonte'],
    'orientacoes_emergencia' => $nivel === 3 ? PLANOB_ORIENTACOES_EMERGENCIA : [],
    'texto_estimativa' => PLANOB_TEXTO_ESTIMATIVA,
    'texto_posto_novo' => PLANOB_TEXTO_POSTO_NOVO,
    'convite_plus' => $convitePlus,
    'descarte_expira_horas' => PLANOB_DESCARTE_HORAS,
    'posto_descartado_id' => $plus ? $resultado['posto_a_descartar'] : null,
    'estatisticas' => $resultado['estatisticas'],
    'bateria_prevista' => $prevista,
    'csrf_token' => etripCsrfToken(),
]);
