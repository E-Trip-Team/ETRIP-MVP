<?php
/**
 * api/viagem_iniciar.php — grava o plano calculado e auditado como viagem ativa.
 * O visitante só tem viagem ativa dentro da própria sessão.
 */

require_once dirname(__DIR__, 2) . '/bootstrap.php';
require_once ETRIP_RAIZ . '/backend/servicos/PlanoBConfig.php';
require_once ETRIP_RAIZ . '/backend/servicos/PlanoBServico.php';
require_once ETRIP_RAIZ . '/backend/servicos/ViagemAtivaServico.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    etripApiErro('Método não permitido.', 405);
}
if (!etripLimitePermitir('viagem_iniciar', 12)) {
    etripLimiteExcedido();
}

iniciarSessao();
$dados = etripApiCorpoJsonLimitado(PLANOB_INICIAR_CORPO_MAX_BYTES);
if (!$dados || !etripCsrfValidar($dados['csrf_token'] ?? null)) {
    etripApiErro('Requisição inválida.', 400);
}
if (!temCarroSelecionado()) {
    etripApiErro('Escolha um carro antes de iniciar a viagem.', 400);
}
$carro = etripBuscarCarro(carroSelecionadoId());
if (!$carro) {
    etripApiErro('Escolha um carro antes de iniciar a viagem.', 400);
}

$plano = $dados['plano'] ?? null;
$destino = is_array($plano) ? ($plano['destino'] ?? null) : null;
if (!is_array($plano) || !is_array($destino)
    || !etripPlanobPontoValido($destino['lat'] ?? null, $destino['lon'] ?? null)
    || !isset($plano['geometria'], $plano['trechos'], $plano['paradas'])
    || !is_numeric($plano['distancia_km'] ?? null)
) {
    etripApiErro('Plano de viagem inválido.', 400);
}

$auditoria = etripPlanobAuditarPlanoSalvo($plano, $carro);
if (!$auditoria['ok']) {
    etripRegistrarFalha('viagem_iniciar', 'auditoria reprovou o plano: ' . (string) $auditoria['motivo']);
    etripApiErro('Não foi possível iniciar a viagem com este plano. Calcule a rota novamente.', 400);
}

// O plano gravado é o auditado; nunca aceitamos campos de segurança do cliente.
$plano['auditado'] = true;
$plano['destino']['lat'] = (float) $plano['destino']['lat'];
$plano['destino']['lon'] = (float) $plano['destino']['lon'];
$plano['carro_id'] = (int) $carro['id'];
$plano['percentual_saida'] = max(0, min(100, (float) ($plano['percentual_saida'] ?? 80)));
$plano['percentual_chegada'] = max(0, min(100, (float) ($plano['percentual_chegada'] ?? 20)));
if (isset($plano['origem']) && is_array($plano['origem'])
    && etripPlanobPontoValido($plano['origem']['lat'] ?? null, $plano['origem']['lon'] ?? null)) {
    $plano['origem']['lat'] = (float) $plano['origem']['lat'];
    $plano['origem']['lon'] = (float) $plano['origem']['lon'];
}

$usuarioId = usuarioLogado() ? idUsuarioLogado() : null;
$sessaoId = etripViagemAtivaSessaoId();
try {
    $id = etripViagemAtivaIniciar($plano, (int) $carro['id'], $usuarioId, $sessaoId);
    etripPlanobSessaoLimpar();
} catch (Throwable $e) {
    etripRegistrarFalha('viagem_iniciar', 'falha ao gravar viagem ativa');
    etripApiErro('Não foi possível iniciar a viagem agora. Tente novamente.', 500);
}

etripApiResponder([
    'ok' => true,
    'viagem_ativa_id' => $id,
    'expira_em_horas' => PLANOB_VIAGEM_HORAS,
    'texto_estimativa' => PLANOB_TEXTO_ESTIMATIVA,
    'texto_posto_novo' => PLANOB_TEXTO_POSTO_NOVO,
]);
