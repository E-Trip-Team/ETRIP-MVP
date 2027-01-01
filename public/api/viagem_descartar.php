<?php
/**
 * api/viagem_descartar.php — marca um posto "fora de uso nesta viagem" (ETRIP+).
 * O descarte vale por PLANOB_DESCARTE_HORAS e nunca é sugerido de novo enquanto
 * estiver vigente.
 */

require_once dirname(__DIR__, 2) . '/bootstrap.php';
require_once ETRIP_RAIZ . '/backend/servicos/PlanoBConfig.php';
require_once ETRIP_RAIZ . '/backend/servicos/PlanoBServico.php';
require_once ETRIP_RAIZ . '/backend/servicos/ViagemAtivaServico.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    etripApiErro('Método não permitido.', 405);
}
if (!etripLimitePermitir('viagem_descartar', 12)) {
    etripLimiteExcedido();
}

iniciarSessao();
$dados = etripApiCorpoJsonLimitado(PLANOB_CORPO_MAX_BYTES);
if (!$dados || !etripCsrfValidar($dados['csrf_token'] ?? null)) {
    etripApiErro('Requisição inválida.', 400);
}
if (!isset($dados['posto_id']) || !is_numeric($dados['posto_id']) || (int) $dados['posto_id'] <= 0) {
    etripApiErro('Posto inválido.', 400);
}
$postoId = (int) $dados['posto_id'];
$motivo = isset($dados['motivo']) && in_array($dados['motivo'], PLANOB_MOTIVOS, true)
    ? $dados['motivo'] : 'carregador_fora_do_ar';

$viagem = etripViagemAtivaBuscar(usuarioLogado() ? idUsuarioLogado() : null, etripViagemAtivaSessaoId());
if (!$viagem) {
    etripApiErro('Nenhuma viagem ativa encontrada.', 400);
}
$idsDoPlano = [];
foreach ((array) ($viagem['plano']['paradas'] ?? []) as $parada) {
    if (isset($parada['posto']['id'])) {
        $idsDoPlano[] = (int) $parada['posto']['id'];
    }
    if (isset($parada['backup']['id'])) {
        $idsDoPlano[] = (int) $parada['backup']['id'];
    }
}
if (!in_array($postoId, $idsDoPlano, true)) {
    etripApiErro('O posto informado não pertence a esta viagem.', 400);
}

if (!souPremium()) {
    etripApiResponder([
        'ok' => false,
        'descartado' => false,
        'convite_plus' => usuarioLogado() ? PLANOB_TEXTO_CONVITE_PLUS : null,
    ]);
}

try {
    etripDescartesLimparExpirados();
    etripPostoDescartar((int) $viagem['id'], $postoId, $motivo);
} catch (Throwable $e) {
    etripRegistrarFalha('viagem_descartar', 'falha ao marcar descarte');
    etripApiErro('Não foi possível marcar o posto agora.', 500);
}

etripApiResponder([
    'ok' => true,
    'descartado' => true,
    'posto_id' => $postoId,
    'expira_em_horas' => PLANOB_DESCARTE_HORAS,
    'texto' => PLANOB_TEXTO_FORA_DE_USO,
    'csrf_token' => etripCsrfToken(),
]);
