<?php
/**
 * api/viagem_escolher.php — aplica uma alternativa do último Plano B calculado
 * à viagem ativa. O cliente envia SÓ o índice: o plano auditado vem da sessão
 * no servidor e passa novamente pelo auditor antes de ser gravado.
 */

require_once dirname(__DIR__, 2) . '/bootstrap.php';
require_once ETRIP_RAIZ . '/backend/servicos/PlanoBConfig.php';
require_once ETRIP_RAIZ . '/backend/servicos/PlanoBServico.php';
require_once ETRIP_RAIZ . '/backend/servicos/ViagemAtivaServico.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    etripApiErro('Método não permitido.', 405);
}
if (!etripLimitePermitir('viagem_escolher', 12)) {
    etripLimiteExcedido();
}

iniciarSessao();
$dados = etripApiCorpoJsonLimitado(PLANOB_CORPO_MAX_BYTES);
if (!$dados || !etripCsrfValidar($dados['csrf_token'] ?? null)) {
    etripApiErro('Requisição inválida.', 400);
}
if (!isset($dados['alternativa_indice']) || !is_numeric($dados['alternativa_indice'])) {
    etripApiErro('Alternativa inválida.', 400);
}
$indice = (int) $dados['alternativa_indice'];
if ($indice < 0) {
    etripApiErro('Alternativa inválida.', 400);
}

$viagem = etripViagemAtivaBuscar(usuarioLogado() ? idUsuarioLogado() : null, etripViagemAtivaSessaoId());
if (!$viagem) {
    etripApiErro('Nenhuma viagem ativa encontrada.', 400);
}
$ultimo = etripPlanobSessaoLer((int) $viagem['id']);
$alternativas = (array) ($ultimo['alternativas'] ?? []);
if (!isset($alternativas[$indice]) || !is_array($alternativas[$indice])) {
    etripApiErro('Alternativa não encontrada. Peça o Plano B novamente.', 400);
}
$planoAtualizado = (array) ($alternativas[$indice]['plano_atualizado'] ?? []);
if (!$planoAtualizado) {
    etripApiErro('Esta alternativa não substitui a viagem planejada.', 400);
}
$carro = etripBuscarCarro((int) $viagem['carro_id']);
if (!$carro) {
    etripApiErro('Não foi possível atualizar a viagem agora.', 500);
}
$auditoria = etripPlanobAuditarPlanoSalvo($planoAtualizado, $carro);
if (!$auditoria['ok']) {
    etripRegistrarFalha('viagem_escolher', 'auditoria reprovou alternativa');
    etripApiErro('Esta alternativa não passou na auditoria de segurança.', 400);
}

$planoAtualizado['auditado'] = true;
$planoAtualizado['origem_do_plano_b'] = true;
try {
    etripViagemAtivaAtualizarPlano((int) $viagem['id'], $planoAtualizado);
} catch (Throwable $e) {
    etripRegistrarFalha('viagem_escolher', 'falha ao atualizar plano da viagem');
    etripApiErro('Não foi possível atualizar a viagem agora. Tente novamente.', 500);
}

etripApiResponder(['ok' => true, 'plano' => $planoAtualizado]);
