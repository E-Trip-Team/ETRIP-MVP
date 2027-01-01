<?php
/**
 * logout.php — encerra a sessão, remove a viagem ativa e apaga os dados locais
 * do Plano B guardados no aparelho antes de voltar para o login.
 */

require_once dirname(__DIR__) . '/bootstrap.php';
require_once ETRIP_RAIZ . '/backend/servicos/ViagemAtivaServico.php';

iniciarSessao();
try {
    etripViagemAtivaEncerrar(usuarioLogado() ? idUsuarioLogado() : null, etripViagemAtivaSessaoId());
    etripPlanobSessaoLimpar();
} catch (Throwable $e) {
    /* logout não deve falhar por erro de limpeza */
}

$_SESSION = [];
session_destroy();
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <title>Saindo — ETRIP</title>
</head>
<body>
    <p>Encerrando sessão e removendo dados locais do Plano B...</p>
    <script>
        try {
            localStorage.removeItem('etrip-planob-offline');
            localStorage.removeItem('etrip-planob-descartes');
        } catch (e) {
            /* armazenamento indisponível */
        }
        location.replace('login.php');
    </script>
</body>
</html>
