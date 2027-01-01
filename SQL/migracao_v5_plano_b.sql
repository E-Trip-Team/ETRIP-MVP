-- ============================================================
-- migracao_v5_plano_b.sql — ETRIP (feature/plano-B_Etrip+)
-- Viagem ativa, memória de postos descartados e registros do Plano B.
-- Sem DROP. Aplicar apenas após backup recente.
-- ============================================================

USE etrip;

CREATE TABLE IF NOT EXISTS viagens_ativas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NULL DEFAULT NULL COMMENT 'NULL para visitante',
    sessao_id VARCHAR(128) NOT NULL,
    plano_json LONGTEXT NOT NULL COMMENT 'plano auditado com paradas e postos reserva',
    destino_lat DECIMAL(9,6) NOT NULL,
    destino_lon DECIMAL(9,6) NOT NULL,
    carro_id INT NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expira_em DATETIME NOT NULL COMMENT '24 h após a criação',
    KEY idx_va_usuario (usuario_id, expira_em),
    KEY idx_va_sessao (sessao_id, expira_em),
    KEY idx_va_expira (expira_em),
    CONSTRAINT fk_va_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS postos_descartados (
    id INT AUTO_INCREMENT PRIMARY KEY,
    viagem_ativa_id INT NOT NULL,
    posto_id INT NOT NULL,
    motivo VARCHAR(40) NOT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expira_em DATETIME NOT NULL COMMENT 'PLANOB_DESCARTE_HORAS após o descarte',
    KEY idx_pd_viagem (viagem_ativa_id, expira_em),
    KEY idx_pd_posto (posto_id, expira_em),
    CONSTRAINT fk_pd_viagem FOREIGN KEY (viagem_ativa_id) REFERENCES viagens_ativas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS planob_registros (
    id INT AUTO_INCREMENT PRIMARY KEY,
    viagem_ativa_id INT NULL DEFAULT NULL,
    motivo VARCHAR(40) NULL DEFAULT NULL,
    bateria_informada DECIMAL(5,2) NOT NULL,
    nivel_usado VARCHAR(20) NOT NULL,
    resultado VARCHAR(255) NOT NULL,
    lat_aprox DECIMAL(5,2) NULL DEFAULT NULL COMMENT 'coordenada arredondada a 2 casas, nunca exata',
    lon_aprox DECIMAL(6,2) NULL DEFAULT NULL COMMENT 'coordenada arredondada a 2 casas, nunca exata',
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pr_viagem (viagem_ativa_id, criado_em),
    CONSTRAINT fk_pr_viagem FOREIGN KEY (viagem_ativa_id) REFERENCES viagens_ativas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
