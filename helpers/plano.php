<?php
/**
 * Planos da escola (migração 019). O plano é da ESCOLA, nunca da conta.
 *
 *   Básico (R$ 300/mês)  tudo do sistema; os avisos aos responsáveis saem
 *                        pela própria escola: o link wa.me pronto no
 *                        WhatsApp e o link mailto: no e-mail.
 *   Pro    (R$ 500/mês)  tudo do Básico + envio AUTOMÁTICO por e-mail e
 *                        WhatsApp (aviso de cada registro, aviso de limite,
 *                        resumo às famílias e as mensagens da coordenação).
 *
 * Preço e o que cada plano libera ficam aqui, no código: mudar é um deploy
 * revisado. O banco (tb_assinatura) diz só em que situação a escola está.
 *
 * COBRANCA_ATIVA (variável de ambiente, padrão desligada): desligada, toda
 * escola funciona como hoje (envio automático para todas) e nenhuma tela
 * pede pagamento. Ligada, vale a assinatura: sem Pro ativo (ou cortesia), a
 * escola funciona como Básico.
 *
 * Plano e pagamento nunca apagam nem escondem dados, e o registro de
 * entradas, saídas e presença nunca para por causa de pagamento.
 */

require_once __DIR__ . '/tempo.php';

const PLANOS = [
    'basico' => [
        'nome' => 'Básico',
        'preco' => 300.00,
        'descricao' => 'Tudo do BioFrequência. Os avisos aos responsáveis ficam prontos em Notificações, e a escola manda pelo WhatsApp ou pelo e-mail dela com um clique.',
        'recursos' => ['envio_automatico' => false],
    ],
    'pro' => [
        'nome' => 'Pro',
        'preco' => 500.00,
        'descricao' => 'Tudo do Básico, e os avisos saem sozinhos por e-mail e WhatsApp: a cada registro, ao passar do limite, o resumo às famílias e as mensagens da coordenação.',
        'recursos' => ['envio_automatico' => true],
    ],
];

const SITUACOES_ASSINATURA = ['sem_assinatura', 'aguardando_pagamento', 'ativa', 'em_atraso', 'cancelada', 'cortesia'];

/** Dias depois do fim do período pago em que o Pro continua funcionando (mensalidade em atraso). */
const CARENCIA_DIAS = 7;

/** A primeira mensalidade vence hoje + estes dias. */
const DIAS_ATE_PRIMEIRO_VENCIMENTO = 3;

const MOTIVOS_ENVIO_MANUAL = [
    'plano_basico' => 'Plano Básico: envio manual.',
    'pagamento_em_atraso' => 'Mensalidade em atraso: envio manual até o pagamento ser confirmado.',
];

/** "1", "true", "sim", "on", "yes" (qualquer caixa) ligam. Função pura. */
function valorLigado($valor): bool {
    return is_string($valor) && in_array(mb_strtolower(trim($valor)), ['1', 'true', 'sim', 'on', 'yes'], true);
}

function cobrancaAtiva(): bool {
    return valorLigado(getenv('COBRANCA_ATIVA'));
}

/** 300.0 -> "R$ 300,00". Função pura. */
function precoBr(float $valor): string {
    return 'R$ ' . number_format($valor, 2, ',', '.');
}

/** O mesmo dia do mês seguinte (31/01 -> 28/02 ou 29/02, como a cobrança mensal). Função pura. */
function mesSeguinte(string $data): string {
    $dia = new DateTimeImmutable($data);
    $primeiro = $dia->modify('first day of next month');
    $ultimoDia = (int) $primeiro->format('t');
    return $primeiro->setDate((int) $primeiro->format('Y'), (int) $primeiro->format('n'), min((int) $dia->format('j'), $ultimoDia))->format('Y-m-d');
}

function somarDias(string $data, int $dias): string {
    return (new DateTimeImmutable($data))->modify(($dias >= 0 ? '+' : '') . $dias . ' days')->format('Y-m-d');
}

/** O plano que um pagamento deste valor paga: o Pro a partir do preço do Pro. Função pura. */
function planoPeloValor(float $valor): string {
    return $valor >= PLANOS['pro']['preco'] - 0.005 ? 'pro' : 'basico';
}

/**
 * O que a escola pode usar hoje (função pura).
 *
 * $assinatura: a linha de tb_assinatura (ou null: a escola nunca assinou).
 * Regras, com a cobrança ligada:
 *  - cortesia: Pro, sem cobrança (dada pela equipe do sistema);
 *  - ativa ou em atraso, no Pro: vale até o fim do período pago (pago_ate)
 *    mais CARENCIA_DIAS; depois, funciona como Básico até pagar. Quem nunca
 *    pagou (pago_ate vazio) não tem carência;
 *  - cancelada no Pro: vale até o fim do período já pago, sem carência;
 *  - troca do Pro para o Básico pedida: o Pro vale até o fim do período pago;
 *  - o resto (sem assinatura, aguardando o primeiro pagamento, Básico): Básico.
 *
 * @return array{plano_efetivo: string, recursos: array{envio_automatico: bool}, em_carencia: bool,
 *               carencia_ate: ?string, motivo_envio_manual: ?array{codigo: string, texto: string}}
 */
function direitosDaEscola(?array $assinatura, bool $cobrancaAtiva, string $hoje): array {
    $resultado = fn(string $plano, bool $emCarencia = false, ?string $carenciaAte = null, ?string $motivo = null) => [
        'plano_efetivo' => $plano,
        'recursos' => PLANOS[$plano]['recursos'],
        'em_carencia' => $emCarencia,
        'carencia_ate' => $carenciaAte,
        'motivo_envio_manual' => $motivo === null ? null : ['codigo' => $motivo, 'texto' => MOTIVOS_ENVIO_MANUAL[$motivo]],
    ];
    if (!$cobrancaAtiva) {
        return $resultado('pro');
    }
    $situacao = $assinatura['situacao'] ?? 'sem_assinatura';
    $plano = $assinatura['plano'] ?? 'basico';
    $pagoAte = $assinatura['pago_ate'] ?? null;
    if ($situacao === 'cortesia') {
        return $resultado('pro');
    }
    if ($plano !== 'pro' || !in_array($situacao, ['ativa', 'em_atraso', 'cancelada'], true)) {
        return $resultado('basico', motivo: 'plano_basico');
    }
    if ($pagoAte === null) {
        // Ativa sem data (marcada à mão sem prazo) vale; em atraso ou cancelada sem nunca ter pago, não.
        return $situacao === 'ativa' ? $resultado('pro') : $resultado('basico', motivo: $situacao === 'em_atraso' ? 'pagamento_em_atraso' : 'plano_basico');
    }
    if ($situacao === 'cancelada' || ($assinatura['plano_pendente'] ?? null) === 'basico') {
        return $hoje <= $pagoAte ? $resultado('pro') : $resultado('basico', motivo: 'plano_basico');
    }
    if ($hoje <= $pagoAte) {
        return $resultado('pro');
    }
    $carenciaAte = somarDias($pagoAte, CARENCIA_DIAS);
    return $hoje <= $carenciaAte
        ? $resultado('pro', true, $carenciaAte)
        : $resultado('basico', motivo: 'pagamento_em_atraso');
}

/** Os planos para a tela: nome, preço e o que liberam. Função pura. */
function planosParaTela(): array {
    $planos = [];
    foreach (PLANOS as $chave => $plano) {
        $planos[] = [
            'plano' => $chave,
            'nome' => $plano['nome'],
            'preco' => $plano['preco'],
            'preco_texto' => precoBr($plano['preco']) . '/mês',
            'descricao' => $plano['descricao'],
            'recursos' => $plano['recursos'],
        ];
    }
    return $planos;
}

/** "123.456.789-09" / "12.345.678/0001-95" com o meio escondido, para a tela. Função pura. */
function documentoMascarado(?string $documento): ?string {
    $d = preg_replace('/\D/', '', (string) $documento) ?? '';
    if (strlen($d) === 14) {
        return substr($d, 0, 2) . '.' . substr($d, 2, 3) . '.' . substr($d, 5, 3) . '/' . substr($d, 8, 4) . '-' . substr($d, 12);
    }
    if (strlen($d) === 11) {
        return '***.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-**';
    }
    return null;
}

/**
 * A situação completa para a tela (função pura): a linha da assinatura, o
 * que vale hoje e os planos. $comPagador: só a gestão vê quem paga.
 */
function resumoDaAssinatura(?array $assinatura, bool $cobrancaAtiva, string $hoje, bool $comPagador = false): array {
    $direitos = direitosDaEscola($assinatura, $cobrancaAtiva, $hoje);
    $resumo = [
        'cobranca_ativa' => $cobrancaAtiva,
        'plano' => $assinatura['plano'] ?? null,
        'plano_pendente' => $assinatura['plano_pendente'] ?? null,
        'situacao' => $assinatura['situacao'] ?? 'sem_assinatura',
    ] + $direitos + [
        'link_pagamento' => $assinatura['link_pagamento'] ?? null,
        'vencimento' => $assinatura['vencimento'] ?? null,
        'pago_ate' => $assinatura['pago_ate'] ?? null,
        'em_atraso_desde' => $assinatura['em_atraso_desde'] ?? null,
        'carencia_dias' => CARENCIA_DIAS,
        'planos' => planosParaTela(),
    ];
    if ($comPagador) {
        $resumo['pagador'] = ($assinatura['pagador_nome'] ?? null) === null ? null : [
            'nome' => $assinatura['pagador_nome'],
            'cpf_cnpj' => documentoMascarado($assinatura['pagador_cpf_cnpj'] ?? null),
            'email' => $assinatura['pagador_email'] ?? null,
        ];
    }
    return $resumo;
}

// ---------------------------------------------------------------- banco

const COLUNAS_ASSINATURA = "id_escola, plano, plano_pendente, situacao, asaas_cliente_id, asaas_assinatura_id, cobranca_atual_id,
    link_pagamento, to_char(vencimento, 'YYYY-MM-DD') AS vencimento, to_char(pago_ate, 'YYYY-MM-DD') AS pago_ate,
    to_char(em_atraso_desde, 'YYYY-MM-DD') AS em_atraso_desde, pagador_cpf_cnpj, pagador_nome, pagador_email, observacao,
    to_char(atualizado_em, 'YYYY-MM-DD HH24:MI:SS') AS atualizado_em, atualizado_por";

/** A linha de tb_assinatura da escola, ou null se ela nunca assinou. */
function linhaDaAssinatura(PDO $conexao, int $idEscola): ?array {
    $stmt = $conexao->prepare("SELECT " . COLUNAS_ASSINATURA . " FROM tb_assinatura WHERE id_escola = ?");
    $stmt->execute([$idEscola]);
    $linha = $stmt->fetch(PDO::FETCH_ASSOC);
    return $linha === false ? null : $linha;
}

/** A situação da escola para a tela (resumoDaAssinatura com o banco). */
function planoDaEscola(PDO $conexao, int $idEscola, bool $comPagador = false): array {
    return resumoDaAssinatura(linhaDaAssinatura($conexao, $idEscola), cobrancaAtiva(), hojeNaEscola(), $comPagador);
}

/**
 * Por que a escola está sem envio automático agora (null: ela tem). Com a
 * cobrança desligada, nem lê o banco: é o funcionamento de antes. Guardado
 * durante a requisição (um aviso para vários responsáveis lê uma vez só).
 * Se a tabela não puder ser lida, vale o Básico com a cobrança ligada: o
 * sistema nunca manda sozinho o que a escola não assinou.
 */
function motivoDoEnvioManual(PDO $conexao, int $idEscola): ?array {
    if (!cobrancaAtiva()) {
        return null;
    }
    static $porEscola = [];
    if (!array_key_exists($idEscola, $porEscola)) {
        try {
            $assinatura = linhaDaAssinatura($conexao, $idEscola);
        } catch (PDOException $erro) {
            error_log('[BioFrequenciaApi] Assinatura não lida: ' . $erro->getMessage());
            $assinatura = null;
        }
        $porEscola[$idEscola] = direitosDaEscola($assinatura, true, hojeNaEscola())['motivo_envio_manual'];
    }
    return $porEscola[$idEscola];
}

function envioAutomaticoLiberado(PDO $conexao, int $idEscola): bool {
    return motivoDoEnvioManual($conexao, $idEscola) === null;
}
