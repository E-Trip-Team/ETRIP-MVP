<?php
/**
 * PlanoBConfig.php — ÚNICO arquivo de constantes e textos fixos do Plano B.
 *
 * Nenhuma fórmula de consumo vive aqui: o Plano B reaproveita
 * CalculoServico::calcular(), etripMotorChegada() e etripMotorAuditar().
 * O piso absoluto de 10% continua sendo RESERVA_MINIMA_PERCENTUAL
 * (ParadasConfig.php), sem duplicação.
 */

/** Descarte de posto (horas) e validade da viagem ativa (horas). */
const PLANOB_DESCARTE_HORAS = 12;
const PLANOB_VIAGEM_HORAS = 24;

/** Teto de alternativas no Plano B completo (ETRIP+). */
const PLANOB_MAX_ALTERNATIVAS_PLUS = 3;

/**
 * Margem extra de consumo quando o consumo real passou do previsto.
 * É aplicada POR CIMA do FATOR_SEGURANCA_CONSUMO já existente no motor,
 * nunca no lugar dele.
 */
const PLANOB_MARGEM_EXTRA_CONSUMO = 1.10;

/** Raio máximo (km) para o posto da emergência. */
const PLANOB_RAIO_EMERGENCIA_KM = 60;

/** Diferença (pontos percentuais) entre bateria informada e prevista que gera aviso. */
const PLANOB_DIVERGENCIA_BATERIA_AVISO = 25;

/** Conforto de chegada no 2º pedido seguido do Plano B (o padrão é 15% no motor). */
const PLANOB_CONFORTO_SEGUNDO_PEDIDO_PERCENTUAL = 20;

/** Limites do endpoint api/planob.php. */
const PLANOB_CORPO_MAX_BYTES = 16384;
const PLANOB_INICIAR_CORPO_MAX_BYTES = 262144;
const PLANOB_LIMITE_REQ_MINUTO = 12;

/** Motivos aceitos (campo opcional: o fluxo nunca depende dele). */
const PLANOB_MOTIVOS = [
    'carregador_fora_do_ar',
    'carregador_com_fila',
    'conector_incompativel',
    'carga_lenta',
    'bateria_abaixo_do_previsto',
    'desvio_de_rota',
];

/** Textos fixos — não alterar sem revisão de segurança/privacidade. */
const PLANOB_TEXTO_ESTIMATIVA = 'Sugestão baseada em estimativas. A decisão final é do motorista.';
const PLANOB_TEXTO_POSTO_NOVO = 'O posto novo também pode estar indisponível; confirme antes de seguir.';
const PLANOB_TEXTO_DADOS_DESATUALIZADOS = 'Dados locais do Plano B: podem estar desatualizados. Confirme o carregador antes de seguir.';
const PLANOB_TEXTO_CONVITE_PLUS = 'O Plano B completo com múltiplas alternativas está disponível no ETRIP+. A ajuda de emergência continua disponível.';
const PLANOB_TEXTO_FORA_DE_USO = 'Fora de uso nesta viagem';
const PLANOB_TEXTO_INDISPONIVEL_NOVAMENTE = 'Este posto pode voltar a ficar indisponível. Confirme no local antes de seguir.';

/** Orientações fixas do Nível 3 (sem tom de pânico, sem promessa de segurança). */
const PLANOB_ORIENTACOES_EMERGENCIA = [
    'Reduza o consumo: desligue o ar-condicionado, baixe a velocidade e use o modo eco.',
    'Pare em local seguro antes de a bateria acabar.',
    'Acione a assistência 24h da seguradora ou da montadora.',
    'Em risco real, ligue para os serviços de emergência.',
];

/** Rótulos legíveis dos motivos. */
const PLANOB_MOTIVO_TEXTO = [
    'carregador_fora_do_ar' => 'Carregador fora do ar',
    'carregador_com_fila' => 'Carregador com fila',
    'conector_incompativel' => 'Conector incompatível',
    'carga_lenta' => 'Carga lenta',
    'bateria_abaixo_do_previsto' => 'Bateria abaixo do previsto',
    'desvio_de_rota' => 'Desvio de rota',
];
