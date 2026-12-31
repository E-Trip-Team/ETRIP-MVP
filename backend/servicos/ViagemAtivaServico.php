<?php
/**
 * ViagemAtivaServico — persistência da viagem ativa, descartes e registros do Plano B.
 *
 * Nenhuma coordenada exata do usuário é gravada em planob_registros: o registro
 * guarda apenas lat_aprox/lon_aprox arredondados a 2 casas decimais.
 * A autorização sempre combina sessão e usuário; um visitante só vê a própria sessão.
 */

require_once __DIR__ . '/PlanoBConfig.php';

function etripViagemAtivaSessaoId(): string
{
    iniciarSessao();
    $id = session_id();
    return $id !== '' ? $id : 'sem-sessao';
}

/** Cláusula SQL de posse: logado vê as próprias viagens (e as da sessão atual); visitante só a sessão. */
function etripViagemAtivaClausulaDono(?int $usuarioId): array
{
    if ($usuarioId !== null) {
        return [
            'sql' => '(usuario_id = ? OR (usuario_id IS NULL AND sessao_id = ?))',
            'args' => [$usuarioId, etripViagemAtivaSessaoId()],
        ];
    }
    return [
        'sql' => '(usuario_id IS NULL AND sessao_id = ?)',
        'args' => [etripViagemAtivaSessaoId()],
    ];
}

/** Inicia (ou substitui) a viagem ativa do mesmo dono com o plano já auditado pelo servidor. */
function etripViagemAtivaIniciar(array $plano, int $carroId, ?int $usuarioId, string $sessaoId): int
{
    $pdo = conectarBanco();
    // Substitui a viagem ativa anterior do mesmo dono; ON DELETE CASCADE limpa descartes e registros.
    if ($usuarioId !== null) {
        $limpa = $pdo->prepare('DELETE FROM viagens_ativas WHERE usuario_id = ? OR (usuario_id IS NULL AND sessao_id = ?)');
        $limpa->execute([$usuarioId, $sessaoId]);
    } else {
        $limpa = $pdo->prepare('DELETE FROM viagens_ativas WHERE usuario_id IS NULL AND sessao_id = ?');
        $limpa->execute([$sessaoId]);
    }

    $json = json_encode($plano, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Não foi possível gravar o plano da viagem.');
    }
    $stmt = $pdo->prepare(
        'INSERT INTO viagens_ativas
            (usuario_id, sessao_id, plano_json, destino_lat, destino_lon, carro_id, criado_em, expira_em)
         VALUES (?, ?, ?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? HOUR))'
    );
    $stmt->execute([
        $usuarioId,
        $sessaoId,
        $json,
        (float) $plano['destino']['lat'],
        (float) $plano['destino']['lon'],
        $carroId,
        PLANOB_VIAGEM_HORAS,
    ]);
    return (int) $pdo->lastInsertId();
}

function etripViagemAtivaHidratar(?array $linha): ?array
{
    if (!$linha) {
        return null;
    }
    $plano = json_decode((string) $linha['plano_json'], true);
    if (!is_array($plano)) {
        return null;
    }
    $linha['plano'] = $plano;
    $linha['id'] = (int) $linha['id'];
    $linha['carro_id'] = (int) $linha['carro_id'];
    $linha['destino_lat'] = (float) $linha['destino_lat'];
    $linha['destino_lon'] = (float) $linha['destino_lon'];
    $linha['usuario_id'] = $linha['usuario_id'] === null ? null : (int) $linha['usuario_id'];
    unset($linha['plano_json']);
    return $linha;
}

/** Busca a viagem ativa vigente pertencente à sessão/usuário. */
function etripViagemAtivaBuscar(?int $usuarioId, string $sessaoId): ?array
{
    $dono = etripViagemAtivaClausulaDono($usuarioId);
    $stmt = conectarBanco()->prepare(
        'SELECT * FROM viagens_ativas
         WHERE ' . $dono['sql'] . ' AND expira_em > NOW()
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute($dono['args']);
    return etripViagemAtivaHidratar($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
}

/** Busca uma viagem ativa por ID, conferindo posse e validade. */
function etripViagemAtivaPorId(int $id, ?int $usuarioId, string $sessaoId): ?array
{
    $dono = etripViagemAtivaClausulaDono($usuarioId);
    $stmt = conectarBanco()->prepare(
        'SELECT * FROM viagens_ativas
         WHERE id = ? AND ' . $dono['sql'] . ' AND expira_em > NOW()
         LIMIT 1'
    );
    $stmt->execute(array_merge([$id], $dono['args']));
    return etripViagemAtivaHidratar($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
}

/** Apaga a viagem ativa (e, por cascata, descartes e registros). */
function etripViagemAtivaEncerrar(?int $usuarioId, string $sessaoId): bool
{
    $dono = etripViagemAtivaClausulaDono($usuarioId);
    $stmt = conectarBanco()->prepare('DELETE FROM viagens_ativas WHERE ' . $dono['sql']);
    $stmt->execute($dono['args']);
    return $stmt->rowCount() > 0;
}

/** Atualiza o plano da viagem ativa depois que o motorista escolhe uma alternativa auditada. */
function etripViagemAtivaAtualizarPlano(int $id, array $plano): void
{
    $json = json_encode($plano, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        throw new RuntimeException('Não foi possível atualizar o plano da viagem.');
    }
    $stmt = conectarBanco()->prepare('UPDATE viagens_ativas SET plano_json = ? WHERE id = ?');
    $stmt->execute([$json, $id]);
}

/** Descartas vigentes (não expirados) de uma viagem ativa. */
function etripDescartesVigentes(int $viagemAtivaId): array
{
    $stmt = conectarBanco()->prepare(
        'SELECT id, viagem_ativa_id, posto_id, motivo, criado_em, expira_em
         FROM postos_descartados
         WHERE viagem_ativa_id = ? AND expira_em > NOW()
         ORDER BY id DESC'
    );
    $stmt->execute([$viagemAtivaId]);
    $linhas = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($linhas as &$linha) {
        $linha['id'] = (int) $linha['id'];
        $linha['posto_id'] = (int) $linha['posto_id'];
        $linha['viagem_ativa_id'] = (int) $linha['viagem_ativa_id'];
    }
    unset($linha);
    return $linhas;
}

/** Apenas os IDs dos postos descartados vigentes. */
function etripDescartesIdsVigentes(int $viagemAtivaId): array
{
    return array_values(array_unique(array_map(
        fn(array $d) => (int) $d['posto_id'],
        etripDescartesVigentes($viagemAtivaId)
    )));
}

/** Marca um posto como fora de uso nesta viagem por PLANOB_DESCARTE_HORAS. */
function etripPostoDescartar(int $viagemAtivaId, int $postoId, string $motivo): void
{
    $motivo = in_array($motivo, PLANOB_MOTIVOS, true) ? $motivo : 'carregador_fora_do_ar';
    $stmt = conectarBanco()->prepare(
        'INSERT INTO postos_descartados (viagem_ativa_id, posto_id, motivo, criado_em, expira_em)
         VALUES (?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? HOUR))'
    );
    $stmt->execute([$viagemAtivaId, $postoId, $motivo, PLANOB_DESCARTE_HORAS]);
}

/** Remove registros de descarte já expirados. */
function etripDescartesLimparExpirados(): void
{
    conectarBanco()->exec('DELETE FROM postos_descartados WHERE expira_em <= NOW()');
}

/**
 * Registra um pedido de Plano B sem guardar coordenadas exatas.
 * lat/lon são arredondados a 2 casas (≈1,1 km) antes do INSERT.
 */
function etripPlanobRegistrar(
    int $viagemAtivaId,
    ?string $motivo,
    float $bateriaInformada,
    string $nivelUsado,
    string $resultado,
    ?float $lat,
    ?float $lon
): void {
    $latAprox = $lat === null ? null : round($lat, 2);
    $lonAprox = $lon === null ? null : round($lon, 2);
    $stmt = conectarBanco()->prepare(
        'INSERT INTO planob_registros
            (viagem_ativa_id, motivo, bateria_informada, nivel_usado, resultado, lat_aprox, lon_aprox, criado_em)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
    );
    $stmt->execute([
        $viagemAtivaId,
        $motivo !== null && in_array($motivo, PLANOB_MOTIVOS, true) ? $motivo : null,
        max(0, min(100, $bateriaInformada)),
        substr($nivelUsado, 0, 20),
        substr($resultado, 0, 255),
        $latAprox,
        $lonAprox,
    ]);
}

/** Quantos pedidos de Nível 2 esta viagem ativa já fez (para o 2º pedido seguido). */
function etripPlanobContarPedidosNivel2(int $viagemAtivaId): int
{
    $stmt = conectarBanco()->prepare(
        "SELECT COUNT(*) FROM planob_registros WHERE viagem_ativa_id = ? AND nivel_usado = 'nivel_2'"
    );
    $stmt->execute([$viagemAtivaId]);
    return (int) $stmt->fetchColumn();
}

/**
 * Último resultado do Plano B fica na sessão (servidor), nunca no navegador.
 * Permite que "usar esta alternativa" atualize a viagem ativa sem aceitar
 * plano enviado pelo cliente.
 */
function etripPlanobSessaoSalvar(int $viagemAtivaId, array $resultado): void
{
    iniciarSessao();
    $_SESSION['etrip_planob_ultimo'] = [
        'viagem_ativa_id' => $viagemAtivaId,
        'resultado' => $resultado,
        'criado_em' => time(),
    ];
}

function etripPlanobSessaoLer(int $viagemAtivaId): ?array
{
    iniciarSessao();
    $salvo = $_SESSION['etrip_planob_ultimo'] ?? null;
    if (!is_array($salvo) || (int) ($salvo['viagem_ativa_id'] ?? 0) !== $viagemAtivaId) {
        return null;
    }
    if (time() - (int) ($salvo['criado_em'] ?? 0) > 3600) {
        unset($_SESSION['etrip_planob_ultimo']);
        return null;
    }
    return is_array($salvo['resultado'] ?? null) ? $salvo['resultado'] : null;
}

function etripPlanobSessaoLimpar(): void
{
    iniciarSessao();
    unset($_SESSION['etrip_planob_ultimo']);
}
