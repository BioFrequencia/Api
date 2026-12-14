<?php
/**
 * Planos da escola (migração 019). O plano é da ESCOLA, nunca da conta.
 *
 *   Básico (R$ 300/mês ou R$ 3.000/ano)  o sistema completo pelo site e pelo
 *        tablet; os avisos aos responsáveis esperam em Notificações e saem
 *        pelo WhatsApp e pelo e-mail do BioFrequência quando a equipe clica
 *        em "Enviar". Até 5 contas ativas na equipe.
 *   Pro    (R$ 450/mês ou R$ 4.500/ano)  tudo do Básico + envio AUTOMÁTICO
 *        por e-mail e WhatsApp (cada registro, alertas, resumo semanal ou
 *        mensal), o software desktop para Windows, o Assistente com IA para
 *        relatórios (helpers/assistenteIa.php) e até 15 contas ativas.
 *
 * Preço e o que cada plano libera ficam aqui, no código: mudar é um deploy
 * revisado. O banco (tb_assinatura) diz só em que situação a escola está.
 *
 * COBRANCA_ATIVA (variável de ambiente, padrão desligada): desligada, toda
 * escola funciona como hoje (envio automático para todas) e nenhuma tela
 * pede pagamento. Ligada, os dois planos são pagos: a escola só usa o
 * sistema com o acesso liberado (acessoDaEscola: assinatura em dia,
 * carência, cortesia ou período de teste) e, sem Pro ativo (ou cortesia),
 * funciona como Básico.
 *
 * Plano e pagamento nunca apagam dados: a escola bloqueada continua
 * entrando, vê o plano e paga; tudo volta como estava.
 */

require_once __DIR__ . '/tempo.php';

const PLANOS = [
    'basico' => [
        'nome' => 'Básico',
        'preco_mensal' => 300.00,
        'preco_anual' => 3000.00,
        'limite_contas' => 5,
        'descricao' => 'Tudo do BioFrequência pelo site e pelo tablet. Os avisos aos responsáveis ficam prontos em Notificações e saem pelo WhatsApp e pelo e-mail do BioFrequência quando a equipe clica em Enviar.',
        'textos' => [
            'Sistema completo pelo site e pelo tablet',
            'Avisos às famílias enviados pela equipe com um clique',
            'Até 5 contas na equipe',
        ],
        'recursos' => ['envio_automatico' => false, 'software_desktop' => false, 'assistente_ia' => false],
    ],
    'pro' => [
        'nome' => 'Pro',
        'preco_mensal' => 450.00,
        'preco_anual' => 4500.00,
        'limite_contas' => 15,
        'descricao' => 'Tudo do Básico, e os avisos saem sozinhos por e-mail e WhatsApp, com o software desktop para Windows e o assistente com IA para relatórios.',
        'textos' => [
            'Tudo do Básico',
            'Envio automático de e-mail e WhatsApp às famílias: cada registro, alertas e resumo semanal ou mensal',
            'Software desktop para Windows',
            'Até 15 contas na equipe',
            'Assistente com IA para relatórios',
        ],
        'recursos' => ['envio_automatico' => true, 'software_desktop' => true, 'assistente_ia' => true],
    ],
];

/** Ciclos de cobrança: o nome no Asaas e como aparece. Mudar de ciclo é cancelar e assinar de novo. */
const CICLOS = [
    'mensal' => ['asaas' => 'MONTHLY', 'nome' => 'Mensal', 'sufixo' => '/mês', 'cobranca' => 'mensalidade'],
    'anual' => ['asaas' => 'YEARLY', 'nome' => 'Anual', 'sufixo' => '/ano', 'cobranca' => 'anuidade'],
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

/** Por que o acesso está bloqueado: o pedaço da frase "...está bloqueado porque ___". */
const MOTIVOS_ACESSO_BLOQUEADO = [
    'sem_assinatura' => 'a escola ainda não escolheu um plano',
    'teste_encerrado' => 'o período de teste terminou',
    'pagamento_em_atraso' => 'a mensalidade não foi paga',
    'assinatura_cancelada' => 'a assinatura foi cancelada',
];

/** Maior período de teste aceito em DIAS_DE_TESTE. */
const MAXIMO_DIAS_DE_TESTE = 365;

/** "1", "true", "sim", "on", "yes" (qualquer caixa) ligam. Função pura. */
function valorLigado($valor): bool {
    return is_string($valor) && in_array(mb_strtolower(trim($valor)), ['1', 'true', 'sim', 'on', 'yes'], true);
}

function cobrancaAtiva(): bool {
    return valorLigado(getenv('COBRANCA_ATIVA'));
}

/** Dias de teste da escola que ainda não pagou (DIAS_DE_TESTE; vazio ou inválido = 0, sem teste). Função pura sobre o texto. */
function diasDeTesteDoValor($valor): int {
    $texto = is_string($valor) ? trim($valor) : '';
    return preg_match('/^\d{1,4}$/', $texto) ? min((int) $texto, MAXIMO_DIAS_DE_TESTE) : 0;
}

function diasDeTeste(): int {
    return diasDeTesteDoValor(getenv('DIAS_DE_TESTE'));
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

/** O mesmo dia do ano seguinte (29/02 -> 28/02). Função pura. */
function anoSeguinte(string $data): string {
    $dia = new DateTimeImmutable($data);
    $ano = (int) $dia->format('Y') + 1;
    $ultimoDia = (int) (new DateTimeImmutable("$ano-" . $dia->format('m') . '-01'))->format('t');
    return $dia->setDate($ano, (int) $dia->format('n'), min((int) $dia->format('j'), $ultimoDia))->format('Y-m-d');
}

/** O fim do período que um pagamento com vencimento em $data cobre. Função pura. */
function periodoSeguinte(string $data, string $ciclo): string {
    return $ciclo === 'anual' ? anoSeguinte($data) : mesSeguinte($data);
}

function precoDoPlano(string $plano, string $ciclo): float {
    return PLANOS[$plano][$ciclo === 'anual' ? 'preco_anual' : 'preco_mensal'];
}

/** O plano que um pagamento deste valor paga, no ciclo: o Pro a partir do preço do Pro. Função pura. */
function planoPeloValor(float $valor, string $ciclo = 'mensal'): string {
    return $valor >= precoDoPlano('pro', $ciclo) - 0.005 ? 'pro' : 'basico';
}

/** Contas ativas que a equipe da escola pode ter no plano (gestão + coordenação). */
function limiteDeContasDoPlano(string $plano): int {
    return PLANOS[$plano]['limite_contas'];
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
 * @return array{plano_efetivo: string, recursos: array{envio_automatico: bool, software_desktop: bool, assistente_ia: bool}, em_carencia: bool,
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

/**
 * O acesso pela assinatura, sem o período de teste (função pura).
 * @return array{0: bool, 1: string, 2: ?string, 3: bool} [liberado, motivo, último dia, em carência]
 */
function acessoPelaAssinatura(?array $assinatura, string $hoje): array {
    $situacao = $assinatura['situacao'] ?? 'sem_assinatura';
    $pagoAte = $assinatura['pago_ate'] ?? null;
    // Pago (ou vencendo) até $base: depois dela, CARENCIA_DIAS de carência.
    $comCarencia = function (?string $base, string $motivoEmDia) use ($hoje): array {
        if ($base === null) {
            return [false, 'pagamento_em_atraso', null, false];
        }
        $ate = somarDias($base, CARENCIA_DIAS);
        if ($hoje > $ate) {
            return [false, 'pagamento_em_atraso', null, false];
        }
        return $hoje > $base ? [true, 'carencia', $ate, true] : [true, $motivoEmDia, $ate, false];
    };
    switch ($situacao) {
        case 'cortesia':
            return [true, 'cortesia', null, false];
        case 'ativa':
            // Marcada à mão sem data: vale até a equipe mudar.
            return $pagoAte === null ? [true, 'em_dia', null, false] : $comCarencia($pagoAte, 'em_dia');
        case 'em_atraso':
            $resultado = $comCarencia($pagoAte ?? $assinatura['em_atraso_desde'] ?? $assinatura['vencimento'] ?? null, 'em_dia');
            return $resultado[0] ? [true, 'carencia', $resultado[2], true] : $resultado;
        case 'aguardando_pagamento':
            // A primeira mensalidade: vale até o vencimento dela (ou o fim de um período já pago) mais a carência.
            $datas = array_filter([$pagoAte, $assinatura['vencimento'] ?? null]);
            return $comCarencia($datas === [] ? null : max($datas), 'aguardando_pagamento');
        case 'cancelada':
            return $pagoAte !== null && $hoje <= $pagoAte
                ? [true, 'cancelada_ate_fim_do_periodo', $pagoAte, false]
                : [false, 'assinatura_cancelada', null, false];
    }
    return [false, 'sem_assinatura', null, false];
}

/**
 * Se a escola pode usar o sistema hoje (função pura). Com a cobrança
 * ligada, os dois planos são pagos; fica liberada com:
 *  - cortesia;
 *  - assinatura ativa: até o fim do período pago (pago_ate) mais a carência;
 *  - aguardando o primeiro pagamento: até o vencimento mais a carência;
 *  - em atraso: na carência;
 *  - cancelada: até o fim do período já pago;
 *  - período de teste: $diasTeste dias a partir de $inicioTeste (o dia da
 *    primeira conta aprovada da escola), contando o primeiro dia. Vale
 *    junto com a assinatura: assinar durante o teste não o encurta.
 * Fora disso, bloqueada (login, plano, pagamento e suporte continuam).
 *
 * @return array{acesso: string, motivo_acesso: string, acesso_ate: ?string, em_teste: bool, teste_ate: ?string,
 *               dias_restantes_teste: ?int, acesso_em_carencia: bool}
 *   teste_ate: o último dia do teste (também depois que ele acabou); null sem teste.
 */
function acessoDaEscola(?array $assinatura, bool $cobrancaAtiva, string $hoje, ?string $inicioTeste = null, int $diasTeste = 0): array {
    $testeAte = $cobrancaAtiva && $diasTeste > 0 && $inicioTeste !== null ? somarDias($inicioTeste, $diasTeste - 1) : null;
    $emTeste = $testeAte !== null && $hoje >= $inicioTeste && $hoje <= $testeAte;
    $resultado = fn(bool $liberado, string $motivo, ?string $ate = null, bool $emCarencia = false) => [
        'acesso' => $liberado ? 'liberado' : 'bloqueado',
        'motivo_acesso' => $motivo,
        'acesso_ate' => $liberado ? $ate : null,
        'em_teste' => $emTeste,
        'teste_ate' => $testeAte,
        'dias_restantes_teste' => $emTeste ? (int) (new DateTimeImmutable($hoje))->diff(new DateTimeImmutable($testeAte))->days + 1 : null,
        'acesso_em_carencia' => $liberado && $emCarencia,
    ];
    if (!$cobrancaAtiva) {
        return $resultado(true, 'cobranca_desligada');
    }
    [$liberado, $motivo, $ate, $emCarencia] = acessoPelaAssinatura($assinatura, $hoje);

    if ($liberado && in_array($motivo, ['cortesia', 'em_dia'], true)) {
        return $resultado(true, $motivo, $ate);
    }
    if ($emTeste) {
        return $resultado(true, 'periodo_de_teste', $ate !== null && $ate > $testeAte ? $ate : $testeAte);
    }
    if ($liberado) {
        return $resultado(true, $motivo, $ate, $emCarencia);
    }
    return $resultado(false, $motivo === 'sem_assinatura' && $testeAte !== null ? 'teste_encerrado' : $motivo);
}

/** "2027-03-14" -> "14/03/2027". Função pura. */
function dataCurtaBr(string $data): string {
    return (new DateTimeImmutable($data))->format('d/m/Y');
}

/**
 * O que dizer sobre o acesso (função pura): por que está bloqueado e o que
 * fazer, ou o aviso enquanto ainda está liberado (teste, carência,
 * cancelamento). null quando não há nada a dizer. $gestao: quem pode
 * resolver (escolher o plano e pagar) recebe o caminho; o resto da equipe,
 * a quem pedir.
 */
function mensagemDoAcesso(array $acesso, bool $gestao): ?string {
    $ate = $acesso['acesso_ate'] === null ? null : dataCurtaBr($acesso['acesso_ate']);
    if ($acesso['acesso'] === 'bloqueado') {
        $porque = MOTIVOS_ACESSO_BLOQUEADO[$acesso['motivo_acesso']] ?? 'falta regularizar o plano da escola';
        return "O acesso da escola ao BioFrequência está bloqueado porque $porque. "
            . ($gestao ? 'Para liberar, escolha um plano e faça o pagamento em Escola › Plano, no site.'
                       : 'Peça à gestão da escola para regularizar o plano.')
            . ' Nenhum dado foi apagado.';
    }
    switch ($acesso['motivo_acesso']) {
        case 'periodo_de_teste':
            $dias = (int) $acesso['dias_restantes_teste'];
            return 'Período de teste: ' . ($dias === 1 ? 'hoje é o último dia.' : "faltam $dias dias.")
                . ($gestao ? ' Escolha um plano em Escola › Plano para continuar usando depois.' : '');
        case 'carencia':
            return "A mensalidade está em atraso. O acesso continua até $ate."
                . ($gestao ? ' Pague em Escola › Plano para não perder o acesso.' : ' Avise a gestão da escola.');
        case 'aguardando_pagamento':
            return $gestao ? "Falta pagar a primeira mensalidade. Pague em Escola › Plano até $ate para não perder o acesso." : null;
        case 'cancelada_ate_fim_do_periodo':
            return "A assinatura foi cancelada: o acesso continua até $ate."
                . ($gestao ? ' Para continuar depois, assine de novo em Escola › Plano.' : '');
    }
    return null;
}

/**
 * Os planos para a tela: nome, preços, textos e o que liberam. preco/preco_texto: o mensal.
 * preco_anual_cheio: 12 mensalidades (o preço riscado); economia_anual: quanto o anual poupa;
 * preco_anual_por_mes: o anual dividido por 12. A tela não guarda preço nenhum. Função pura.
 */
function planosParaTela(): array {
    $planos = [];
    foreach (PLANOS as $chave => $plano) {
        $planos[] = [
            'plano' => $chave,
            'nome' => $plano['nome'],
            'preco' => $plano['preco_mensal'],
            'preco_texto' => precoBr($plano['preco_mensal']) . CICLOS['mensal']['sufixo'],
            'preco_mensal' => $plano['preco_mensal'],
            'preco_anual' => $plano['preco_anual'],
            'preco_anual_texto' => precoBr($plano['preco_anual']) . CICLOS['anual']['sufixo'],
            'preco_anual_cheio' => round($plano['preco_mensal'] * 12, 2),
            'economia_anual' => round(max(0, $plano['preco_mensal'] * 12 - $plano['preco_anual']), 2),
            'preco_anual_por_mes' => round($plano['preco_anual'] / 12, 2),
            'limite_contas' => $plano['limite_contas'],
            'descricao' => $plano['descricao'],
            'textos' => $plano['textos'],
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
 * que vale hoje (acesso e plano) e os planos. $comPagador: só a gestão vê
 * quem paga. $teste: [início, dias] do período de teste (inicioDoTeste,
 * diasDeTeste). $gestao: muda o texto de mensagem_acesso.
 *
 * em_carencia/carencia_ate: a carência do acesso ou do Pro (a mensalidade
 * venceu e ainda está tudo liberado até carencia_ate).
 */
function resumoDaAssinatura(?array $assinatura, bool $cobrancaAtiva, string $hoje, bool $comPagador = false,
                            array $teste = [null, 0], bool $gestao = false): array {
    $direitos = direitosDaEscola($assinatura, $cobrancaAtiva, $hoje);
    $acesso = acessoDaEscola($assinatura, $cobrancaAtiva, $hoje, $teste[0], $teste[1]);
    $emCarencia = $direitos['em_carencia'] || $acesso['acesso_em_carencia'];
    $direitos['em_carencia'] = $emCarencia;
    $direitos['carencia_ate'] = $emCarencia ? ($acesso['acesso_em_carencia'] ? $acesso['acesso_ate'] : $direitos['carencia_ate']) : null;
    unset($acesso['acesso_em_carencia']);
    $resumo = [
        'cobranca_ativa' => $cobrancaAtiva,
        'plano' => $assinatura['plano'] ?? null,
        'plano_pendente' => $assinatura['plano_pendente'] ?? null,
        'ciclo' => $assinatura['ciclo'] ?? null,
        'situacao' => $assinatura['situacao'] ?? 'sem_assinatura',
    ] + $acesso + ['mensagem_acesso' => mensagemDoAcesso($acesso, $gestao)] + $direitos + [
        'link_pagamento' => $assinatura['link_pagamento'] ?? null,
        'vencimento' => $assinatura['vencimento'] ?? null,
        'pago_ate' => $assinatura['pago_ate'] ?? null,
        'em_atraso_desde' => $assinatura['em_atraso_desde'] ?? null,
        'carencia_dias' => CARENCIA_DIAS,
        'limite_contas' => $cobrancaAtiva ? limiteDeContasDoPlano($direitos['plano_efetivo']) : null,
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

const COLUNAS_ASSINATURA = "id_escola, plano, plano_pendente, ciclo, situacao, asaas_cliente_id, asaas_assinatura_id, cobranca_atual_id,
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

/** A subconsulta do início do teste ('YYYY-MM-DD') da escola $escola (coluna ou "?"). */
function sqlInicioDoTeste(string $escola): string {
    return "(SELECT to_char(COALESCE(
            MIN(" . sqlDataNaEscola('COALESCE(ct.aprovado_em, ct.criado_em)') . ") FILTER (WHERE ct.situacao = 'ativo'),
            MIN(" . sqlDataNaEscola('ct.criado_em') . ")), 'YYYY-MM-DD')
        FROM tb_coordenacao ct WHERE ct.id_escola = $escola)";
}

/**
 * O primeiro dia do período de teste da escola ('Y-m-d', no fuso dela): o
 * da primeira conta aprovada (aprovada ou, sem a data, criada) ou, sem
 * nenhuma aprovada ainda, o da primeira conta criada. null sem conta.
 */
function inicioDoTeste(PDO $conexao, int $idEscola): ?string {
    $stmt = $conexao->prepare("SELECT " . sqlInicioDoTeste('?'));
    $stmt->execute([$idEscola]);
    $inicio = $stmt->fetchColumn();
    return is_string($inicio) && $inicio !== '' ? $inicio : null;
}

/** [início, dias] do teste da escola; sem DIAS_DE_TESTE (ou com a cobrança desligada) nem lê o banco. */
function testeDaEscola(PDO $conexao, int $idEscola): array {
    $dias = diasDeTeste();
    return $dias > 0 && cobrancaAtiva() ? [inicioDoTeste($conexao, $idEscola), $dias] : [null, 0];
}

/** O acesso da escola hoje (acessoDaEscola com o banco). */
function acessoDaEscolaNoBanco(PDO $conexao, int $idEscola): array {
    if (!cobrancaAtiva()) {
        return acessoDaEscola(null, false, hojeNaEscola());
    }
    [$inicio, $dias] = testeDaEscola($conexao, $idEscola);
    return acessoDaEscola(linhaDaAssinatura($conexao, $idEscola), true, hojeNaEscola(), $inicio, $dias);
}

/** A situação da escola para a tela (resumoDaAssinatura com o banco). */
function planoDaEscola(PDO $conexao, int $idEscola, bool $comPagador = false, bool $gestao = false): array {
    return resumoDaAssinatura(linhaDaAssinatura($conexao, $idEscola), cobrancaAtiva(), hojeNaEscola(), $comPagador,
        testeDaEscola($conexao, $idEscola), $gestao);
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

/** O plano que vale hoje para a escola ('basico' ou 'pro'); com a cobrança desligada, 'pro' sem ler o banco. */
function planoEfetivoNoBanco(PDO $conexao, int $idEscola): string {
    if (!cobrancaAtiva()) {
        return 'pro';
    }
    return direitosDaEscola(linhaDaAssinatura($conexao, $idEscola), true, hojeNaEscola())['plano_efetivo'];
}

/**
 * Se dá para ativar mais uma conta na equipe (função pura): null quando dá;
 * senão o corpo do erro "limite_de_contas". $emUso: contas ativas hoje.
 */
function limiteDeContasAtingido(string $planoEfetivo, int $emUso): ?array {
    $limite = limiteDeContasDoPlano($planoEfetivo);
    return $emUso < $limite ? null
        : ['codigo' => 'limite_de_contas', 'limite' => $limite, 'em_uso' => $emUso, 'plano_efetivo' => $planoEfetivo];
}

/** A mensagem do limite de contas (função pura). */
function mensagemDoLimiteDeContas(array $limite): string {
    $plano = PLANOS[$limite['plano_efetivo']]['nome'];
    return "O plano $plano permite até {$limite['limite']} contas ativas na equipe da escola (gestão e coordenação), e a escola já tem {$limite['em_uso']}. "
        . ($limite['plano_efetivo'] === 'pro'
            ? 'Para liberar mais uma, desative uma conta que não é mais usada.'
            : 'Para liberar mais uma, desative uma conta que não é mais usada ou mude para o Pro (até ' . limiteDeContasDoPlano('pro') . ' contas) em Escola › Plano.')
        . ' Nenhuma conta foi desativada.';
}
