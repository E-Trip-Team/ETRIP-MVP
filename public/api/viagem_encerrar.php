<?php
/**
 * api/viagem_encerrar.php — apaga a viagem ativa e, por cascata, os descartes
 * e registros do Plano B dessa viagem.
 */

require_once dirname(__DIR__, 2) . '/bootstrap.php';
require_once ETRIP_RAIZ . '/backend/servicos/PlanoBConfig.php';
require_once ETRIP_RAIZ . '/backend/servicos/ViagemAtivaServico.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    etripApiErro('Método não permitido.', 405);
}
if (!etripLimitePermitir('viagem_encerrar', 12)) {
    etripLimiteExcedido();
}

iniciarSessao();
$dados = etripApiCorpoJsonLimitado(PLANOB_CORPO_MAX_BYTES);
if (!$dados || !etripCsrfValidar($dados['csrf_token'] ?? null)) {
    etripApiErro('Requisição inválida.', 400);
}

$usuarioId = usuarioLogado() ? idUsuarioLogado() : null;
$sessaoId = etripViagemAtivaSessaoId();
try {
    etripViagemAtivaEncerrar($usuarioId, $sessaoId);
    etripPlanobSessaoLimpar();
} catch (Throwable $e) {
    etripRegistrarFalha('viagem_encerrar', 'falha ao encerrar viagem ativa');
    etripApiErro('Não foi possível encerrar a viagem agora. Tente novamente.', 500);
}

etripApiResponder(['ok' => true]);
