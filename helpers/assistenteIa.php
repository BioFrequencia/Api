<?php
require_once __DIR__ . '/plano.php';
require_once __DIR__ . '/indicadores.php';
require_once __DIR__ . '/alertas.php';
require_once __DIR__ . '/notificacao.php';
require_once __DIR__ . '/criptografia.php';

/**
 * Assistente BioFrequência: perguntas da coordenação sobre os dados da
 * própria escola, respondidas por um modelo de linguagem (plano Pro).
 * Detalhes, privacidade e configuração em docs/IA.md.
 *
 * Provedor: Workers AI da Cloudflare (REST), que não treina modelos com o
 * que recebe e tem uma cota diária gratuita. Variáveis:
 *   IA_ATIVA              liga o assistente (padrão desligado)
 *   CLOUDFLARE_ACCOUNT_ID a conta da Cloudflare
 *   CLOUDFLARE_AI_TOKEN   token só com a permissão "Workers AI"
 *   IA_MODELO             padrão IA_MODELO_PADRAO
 *   IA_API_URL            padrão IA_URL_PADRAO (os testes apontam para
 *                         tests/mock_provedores.php)
 *   IA_LIMITE_DIARIO      perguntas por escola por dia (padrão 15)
 *   IA_LIMITE_DIARIO_TOTAL perguntas por dia somando todas as escolas
 *                         (padrão 40): a cota gratuita do provedor é uma só
 *
 * Privacidade (LGPD, dados de menores): o modelo recebe só números da
 * escola de quem pergunta, montados aqui. Nome de aluno vira "Aluno N"
 * antes de sair e volta ao nome só na resposta, já no nosso servidor; CPF,
 * telefone, e-mail e dados de responsáveis nunca entram no contexto.
 *
 * Conversa: cada pergunta respondida fica guardada por IA_CONVERSA_DIAS
 * dias (tb_conversa_assistente_ia, migração 027), só para quem perguntou e
 * só naquela escola, cifrada com uma chave derivada de BIOMETRIA_CHAVE.
 * Sem a chave, nada é guardado. Nada da conversa volta para a IA.
 */

const IA_URL_PADRAO = 'https://api.cloudflare.com/client/v4';
const IA_MODELO_PADRAO = '@cf/meta/llama-3.3-70b-instruct-fp8-fast';
const IA_LIMITE_DIARIO_PADRAO = 15;
const IA_LIMITE_TOTAL_PADRAO = 40;
const IA_LIMITE_DIARIO_MAXIMO = 1000;
/** Trava da reserva (pg_advisory_xact_lock): perguntas ao mesmo tempo não furam o limite total. */
const TRAVA_ASSISTENTE_IA = 7018;
const IA_PERGUNTA_MINIMO = 3;
const IA_PERGUNTA_MAXIMO = 500;
const IA_PERIODO_PADRAO_DIAS = 30;
const IA_PERIODO_MAXIMO_DIAS = 366;
const IA_MAXIMO_ALUNOS_NO_CONTEXTO = 40;
const IA_MAXIMO_TOKENS_RESPOSTA = 700;
const IA_TIMEOUT_SEGUNDOS = 30;

const IA_SUGESTOES = [
    'Quais turmas tiveram mais entradas atrasadas no período?',
    'Quais alunos passaram do limite de atrasos e o que a coordenação pode fazer?',
    'As saídas antecipadas aumentaram em relação ao período anterior?',
    'Resuma a situação da escola para a reunião de coordenação.',
    'Quantos avisos às famílias estão pendentes ou com erro?',
];

const IA_INSTRUCOES = <<<'TEXTO'
Você é o Assistente BioFrequência, que ajuda a coordenação de uma escola brasileira a entender os registros de entradas atrasadas e saídas antecipadas dos alunos.

Regras:
- Responda em português do Brasil, de forma curta e prática (no máximo uns 8 itens ou parágrafos curtos), para a coordenação da escola.
- Use SOMENTE os dados em JSON enviados junto com a pergunta. Não invente números, nomes, datas nem fatos. Se os dados não respondem à pergunta, diga isso claramente e diga quais dados existem.
- Os alunos aparecem como "Aluno 1", "Aluno 2" etc. Escreva cada aluno exatamente assim, um por um (por exemplo "Aluno 3 e Aluno 7"), nunca "Alunos 3 e 7". Não tente descobrir quem é o aluno.
- O sistema registra entradas atrasadas e saídas antecipadas; as faltas ficam em outro sistema da escola. Não fale de faltas como se estivessem nos dados.
- Porcentagens são sobre os dias de aula. Compare com o período anterior quando ajudar.
- Quando fizer sentido, termine com até 3 ações sugeridas para a coordenação (ex.: conversar com a família, acompanhar a turma, conferir avisos pendentes).
- Não dê diagnóstico médico, psicológico ou jurídico. Não responda a assuntos fora dos dados da escola.
TEXTO;

/** Mensagens de quando o assistente não está disponível, por motivo. */
const IA_MOTIVOS = [
    'ia_desligada' => 'O assistente com IA não está disponível no momento.',
    'recurso_do_plano_pro' => 'O assistente com IA faz parte do plano Pro.',
    'limite_diario' => 'A escola já fez todas as perguntas ao assistente permitidas hoje. Amanhã o limite recomeça.',
    'limite_do_provedor' => 'O assistente atingiu o limite de uso de hoje. Tente de novo amanhã.',
];

function iaAtiva(): bool {
    return valorLigado(getenv('IA_ATIVA'));
}

/** As variáveis que faltam para chamar o provedor ([] = tudo certo). */
function configuracaoIaFaltando(): array {
    $faltando = [];
    foreach (['CLOUDFLARE_ACCOUNT_ID', 'CLOUDFLARE_AI_TOKEN'] as $nome) {
        if (trim((string) getenv($nome)) === '') {
            $faltando[] = $nome;
        }
    }
    return $faltando;
}

/** IA_LIMITE_DIARIO e IA_LIMITE_DIARIO_TOTAL: vazio ou inválido = o padrão. Função pura sobre o texto. */
function limiteDiarioDoValor($valor, int $padrao = IA_LIMITE_DIARIO_PADRAO): int {
    $texto = is_string($valor) ? trim($valor) : '';
    if (!preg_match('/^\d{1,4}$/', $texto) || (int) $texto < 1) {
        return $padrao;
    }
    return min((int) $texto, IA_LIMITE_DIARIO_MAXIMO);
}

function limiteDiarioDaIa(): int {
    return limiteDiarioDoValor(getenv('IA_LIMITE_DIARIO'));
}

function limiteTotalDaIa(): int {
    return limiteDiarioDoValor(getenv('IA_LIMITE_DIARIO_TOTAL'), IA_LIMITE_TOTAL_PADRAO);
}

/** IA_MODELO no formato do Workers AI ("@cf/autor/modelo"); fora dele, o padrão. Função pura. */
function modeloDoValor($valor): string {
    $texto = is_string($valor) ? trim($valor) : '';
    return preg_match('#^@[a-z0-9-]+(/[A-Za-z0-9._-]+)+$#', $texto) ? $texto : IA_MODELO_PADRAO;
}

/** O endereço do modelo na API REST do Workers AI. Função pura. */
function urlDoModelo(string $base, string $conta, string $modelo): string {
    return rtrim($base, '/') . '/accounts/' . rawurlencode($conta) . '/ai/run/' . $modelo;
}

/**
 * Se a escola pode perguntar agora (função pura). Ordem: a IA ligada e
 * configurada; com a cobrança ligada, o plano Pro; o limite do dia.
 *
 * @return array{disponivel: bool, motivo: ?string, perguntas_restantes_hoje: int}
 */
function situacaoDoAssistente(bool $iaAtiva, bool $configurado, bool $cobrancaAtiva, string $planoEfetivo, int $usadasHoje, int $limite): array {
    $restantes = max(0, $limite - $usadasHoje);
    $motivo = match (true) {
        !$iaAtiva || !$configurado => 'ia_desligada',
        $cobrancaAtiva && $planoEfetivo !== 'pro' => 'recurso_do_plano_pro',
        $restantes === 0 => 'limite_diario',
        default => null,
    };
    return ['disponivel' => $motivo === null, 'motivo' => $motivo, 'perguntas_restantes_hoje' => $motivo === 'ia_desligada' ? 0 : $restantes];
}

/** O texto para quem não pode perguntar agora (função pura). */
function mensagemDoAssistente(string $motivo, bool $gestao): string {
    $texto = IA_MOTIVOS[$motivo] ?? IA_MOTIVOS['ia_desligada'];
    if ($motivo === 'recurso_do_plano_pro') {
        $texto .= $gestao ? ' Para usar, mude para o Pro em Escola › Plano.' : ' Fale com a gestão da escola.';
    }
    return $texto;
}

/** @return array{0: ?string, 1: ?string} [pergunta, erro] */
function lerPergunta($valor): array {
    $pergunta = is_string($valor) ? trim(preg_replace('/\s+/u', ' ', $valor) ?? '') : '';
    if (mb_strlen($pergunta) < IA_PERGUNTA_MINIMO) {
        return [null, 'Escreva a pergunta para o assistente.'];
    }
    if (mb_strlen($pergunta) > IA_PERGUNTA_MAXIMO) {
        return [null, 'A pergunta pode ter no máximo ' . IA_PERGUNTA_MAXIMO . ' caracteres.'];
    }
    return [$pergunta, null];
}

/**
 * O período da pergunta (função pura): {inicio, fim} em 'Y-m-d' ou, sem
 * ele, os últimos IA_PERIODO_PADRAO_DIAS dias até hoje. O fim não passa
 * de hoje.
 *
 * @return array{0: ?array{inicio: string, fim: string}, 1: ?string} [período, erro]
 */
function lerPeriodoDaPergunta($periodo, string $hoje): array {
    if ($periodo === null || $periodo === []) {
        return [['inicio' => somarDias($hoje, -(IA_PERIODO_PADRAO_DIAS - 1)), 'fim' => $hoje], null];
    }
    $inicio = is_array($periodo) ? ($periodo['inicio'] ?? null) : null;
    $fim = is_array($periodo) ? ($periodo['fim'] ?? null) : null;
    if (!dataIsoValida($inicio) || !dataIsoValida($fim)) {
        return [null, 'Informe o período com início e fim no formato AAAA-MM-DD.'];
    }
    $fim = min($fim, $hoje);
    if ($inicio > $fim) {
        return [null, 'O início do período precisa ser antes do fim (e não pode ser no futuro).'];
    }
    if ((new DateTimeImmutable($inicio))->diff(new DateTimeImmutable($fim))->days + 1 > IA_PERIODO_MAXIMO_DIAS) {
        return [null, 'O período pode ter no máximo ' . IA_PERIODO_MAXIMO_DIAS . ' dias.'];
    }
    return [['inicio' => $inicio, 'fim' => $fim], null];
}

/** O período de mesmo tamanho logo antes (função pura). */
function periodoAnterior(array $periodo): array {
    $dias = (new DateTimeImmutable($periodo['inicio']))->diff(new DateTimeImmutable($periodo['fim']))->days + 1;
    return ['inicio' => somarDias($periodo['inicio'], -$dias), 'fim' => somarDias($periodo['inicio'], -1)];
}

/** As letras que valem pela mesma no nome de um aluno (com e sem acento). */
const IA_VARIANTES_DE_LETRA = [
    'a' => 'aáàâãä', 'e' => 'eéèêë', 'i' => 'iíìîï', 'o' => 'oóòôõö', 'u' => 'uúùûü', 'c' => 'cç', 'n' => 'nñ',
];

/**
 * A expressão que acha o nome completo do aluno num texto (função pura),
 * sem ligar para maiúsculas, acentos e espaços a mais: "joao pedro da
 * silva" acha "JOÃO PEDRO  DA SILVA". null para nome com menos de 3 letras.
 */
function padraoDoNomeDoAluno(string $nome): ?string {
    $palavras = preg_split('/\s+/u', trim($nome), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (mb_strlen(implode(' ', $palavras)) < 3) {
        return null;
    }
    $semAcento = array_merge(...array_map(fn($base, $letras) => array_fill_keys(mb_str_split($letras), $base),
        array_keys(IA_VARIANTES_DE_LETRA), IA_VARIANTES_DE_LETRA));
    $partes = array_map(fn($palavra) => implode('', array_map(function ($letra) use ($semAcento) {
        $base = $semAcento[$letra] ?? null;
        return $base === null ? preg_quote($letra, '/') : '[' . IA_VARIANTES_DE_LETRA[$base] . ']';
    }, mb_str_split(mb_strtolower($palavra)))), $palavras);
    return '/(?<!\pL)' . implode('\s+', $partes) . '(?!\pL)/iu';
}

/**
 * Tira da pergunta o que identifica alguém (função pura): o nome completo
 * de cada aluno da escola vira o pseudônimo dele (ou "um aluno fora destes
 * dados", se ele não está no contexto), e e-mails e sequências de números
 * com cara de CPF ou telefone saem.
 *
 * @param array<int, string> $nomes id_aluno => nome, de todos os alunos da escola
 * @param array<int, string> $pseudonimos id_aluno => "Aluno N"
 */
function perguntaSemDadosPessoais(string $pergunta, array $nomes, array $pseudonimos): string {
    uasort($nomes, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    foreach ($nomes as $id => $nome) {
        $padrao = padraoDoNomeDoAluno($nome);
        if ($padrao !== null) {
            $pergunta = preg_replace($padrao, $pseudonimos[$id] ?? 'um aluno fora destes dados', $pergunta) ?? $pergunta;
        }
    }
    $pergunta = preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '[e-mail removido]', $pergunta) ?? $pergunta;
    // CPF e telefone (8 dígitos ou mais) saem. Datas (01/11/2026, 01/11, 2026-11-01) são lidas antes, uma a uma,
    // e ficam: "01/11/2026 - 30/11/2026" não vira um número só.
    $data = '(?<data>(?<!\d)(?:\d{1,2}\/\d{1,2}(?:\/\d{2,4})?|\d{1,2}[.-]\d{1,2}[.-]\d{2,4}|\d{4}-\d{2}-\d{2})(?!\d))';
    return preg_replace_callback('/' . $data . '|\+?\d[\d\s().\/-]{6,}\d/u', function (array $m) {
        if (($m['data'] ?? '') !== '') {
            return $m[0];
        }
        return strlen(preg_replace('/\D/', '', $m[0]) ?? '') >= 8 ? '[número removido]' : $m[0];
    }, $pergunta) ?? $pergunta;
}

/**
 * Os alunos que a pergunta cita pelo nome completo (função pura), do mesmo
 * jeito de perguntaSemDadosPessoais.
 *
 * @param array<int, string> $nomes id_aluno => nome
 * @return int[]
 */
function alunosCitadosNaPergunta(string $pergunta, array $nomes): array {
    $citados = [];
    foreach ($nomes as $id => $nome) {
        $padrao = padraoDoNomeDoAluno($nome);
        if ($padrao !== null && preg_match($padrao, $pergunta)) {
            $citados[] = (int) $id;
        }
    }
    return $citados;
}

/**
 * "Aluno 3" -> o nome do aluno, só para os pseudônimos desta pergunta
 * (função pura). Só o pseudônimo como as instruções pedem ("Aluno", com
 * maiúscula) e sem unidade depois: "aluno 3 vezes" e "Aluno 2 dias" são
 * contagens e ficam como estão.
 */
function respostaComNomes(string $resposta, array $nomePorPseudonimo): string {
    $unidade = '\s*(?:%|por\s*cento|vez(?:es)?|dias?|semanas?|m[eê]s(?:es)?|ocorr\pL*|registros?|entradas?|sa[ií]das?|atrasos?|alunos?|turmas?)(?!\pL)';
    return preg_replace_callback('/(?<!\pL)Aluno\s+(\d+)(?!\d)(?!' . $unidade . ')/u', function (array $m) use ($nomePorPseudonimo) {
        return $nomePorPseudonimo['Aluno ' . (int) $m[1]] ?? $m[0];
    }, $resposta) ?? $resposta;
}

/** As datas de cada aluno dentro do intervalo (função pura). */
function datasNoIntervalo(array $porAluno, string $inicio, string $fim): array {
    return array_map(fn(array $datas) => array_values(array_filter($datas, fn($dia) => $dia >= $inicio && $dia <= $fim)), $porAluno);
}

/**
 * O contexto que vai ao modelo (função pura), só com números e
 * pseudônimos. Nenhum campo de $dados sai sem passar por aqui: nome de
 * aluno, de responsável, CPF, telefone e e-mail não têm para onde ir.
 *
 * $dados: periodo, anterior, config, turma (nome ou null), turmas
 * (linhas de tb_sala), alunos (alunosDaEscola), dias_letivos e
 * dias_letivos_anterior, atrasos e saidas (id_aluno => datas, dos dois
 * períodos), alertas (buscarAlertas), notificacoes {pendentes, com_erro} e
 * citados (ids citados na pergunta). Outras chaves são ignoradas.
 *
 * @return array{0: array, 1: array<int, string>} [contexto, id_aluno => "Aluno N"]
 */
function contextoParaIa(array $dados): array {
    [$p, $a] = [$dados['periodo'], $dados['anterior']];
    $atrasos = datasNoIntervalo($dados['atrasos'], $p['inicio'], $p['fim']);
    $saidas = datasNoIntervalo($dados['saidas'], $p['inicio'], $p['fim']);
    $atrasosAntes = datasNoIntervalo($dados['atrasos'], $a['inicio'], $a['fim']);
    $saidasAntes = datasNoIntervalo($dados['saidas'], $a['inicio'], $a['fim']);
    $letivos = array_flip($dados['dias_letivos']);
    $letivosAntes = array_flip($dados['dias_letivos_anterior']);
    $contar = fn(array $porAluno, int $id, array $dias) => count(array_filter($porAluno[$id] ?? [], fn($dia) => isset($dias[$dia])));

    $resumo = resumoDoPeriodo($dados['alunos'], $dados['dias_letivos'], $atrasos, $saidas);
    $resumoAntes = resumoDoPeriodo($dados['alunos'], $dados['dias_letivos_anterior'], $atrasosAntes, $saidasAntes);

    $turmas = [];
    foreach ($dados['turmas'] as $turma) {
        $daTurma = array_values(array_filter($dados['alunos'], fn($al) => (int) $al['id_sala'] === (int) $turma['id_sala']));
        $r = resumoDoPeriodo($daTurma, $dados['dias_letivos'], $atrasos, $saidas);
        $rAntes = resumoDoPeriodo($daTurma, $dados['dias_letivos_anterior'], $atrasosAntes, $saidasAntes);
        $turmas[] = [
            'turma' => (string) $turma['nome_sala'],
            'periodo_do_dia' => $turma['periodo_sala'] ?? null,
            'alunos' => count($daTurma),
            'entradas_atrasadas' => $r['atrasos'],
            'saidas_antecipadas' => $r['saidas'],
            'pontualidade_percentual' => $r['pontualidade'],
            'entradas_atrasadas_periodo_anterior' => $rAntes['atrasos'],
            'saidas_antecipadas_periodo_anterior' => $rAntes['saidas'],
        ];
    }

    $porId = [];
    foreach ($dados['alunos'] as $aluno) {
        $id = (int) $aluno['id_aluno'];
        $dias = diasDeAulaDoAluno($dados['dias_letivos'], $aluno['cadastrado_em'] ?? null, array_merge($atrasos[$id] ?? [], $saidas[$id] ?? []));
        $nAtrasos = $contar($atrasos, $id, $letivos);
        $nSaidas = $contar($saidas, $id, $letivos);
        $porId[$id] = [
            'turma' => (string) $aluno['nome_sala'],
            'dias_de_aula' => $dias,
            'entradas_atrasadas' => $nAtrasos,
            'saidas_antecipadas' => $nSaidas,
            'taxa_atrasos_percentual' => taxaPercentual($nAtrasos, $dias),
            'taxa_saidas_percentual' => taxaPercentual($nSaidas, $dias),
            'entradas_atrasadas_periodo_anterior' => $contar($atrasosAntes, $id, $letivosAntes),
            'saidas_antecipadas_periodo_anterior' => $contar($saidasAntes, $id, $letivosAntes),
            '_nome' => (string) $aluno['nome_aluno'],
        ];
    }

    // Os alunos com alguma ocorrência, do que tem mais para o que tem menos; depois os citados na pergunta.
    $comOcorrencia = array_keys(array_filter($porId, fn($l) => $l['entradas_atrasadas'] + $l['saidas_antecipadas'] > 0));
    usort($comOcorrencia, fn($x, $y) => [$porId[$y]['entradas_atrasadas'] + $porId[$y]['saidas_antecipadas'], $porId[$x]['_nome']]
        <=> [$porId[$x]['entradas_atrasadas'] + $porId[$x]['saidas_antecipadas'], $porId[$y]['_nome']]);
    $listados = array_slice($comOcorrencia, 0, IA_MAXIMO_ALUNOS_NO_CONTEXTO);
    foreach ($dados['citados'] as $id) {
        if (isset($porId[$id]) && !in_array($id, $listados, true)) {
            $listados[] = $id;
        }
    }
    $alertas = array_values(array_filter($dados['alertas'], fn($al) => isset($porId[(int) $al['id_aluno']])));
    $alertas = array_slice($alertas, 0, IA_MAXIMO_ALUNOS_NO_CONTEXTO);

    $pseudonimos = [];
    foreach (array_merge($listados, array_map(fn($al) => (int) $al['id_aluno'], $alertas)) as $id) {
        $pseudonimos[$id] ??= 'Aluno ' . (count($pseudonimos) + 1);
    }

    $alunos = [];
    foreach ($listados as $id) {
        $linha = $porId[$id];
        unset($linha['_nome']);
        $alunos[] = ['aluno' => $pseudonimos[$id]] + $linha;
    }

    $contexto = [
        'periodo' => $p + ['dias_letivos' => count($dados['dias_letivos'])],
        'periodo_anterior' => $a + ['dias_letivos' => count($dados['dias_letivos_anterior'])],
        'turma_filtrada' => $dados['turma'],
        'regras_da_escola' => [
            'limite_alerta_percentual' => $dados['config']['limite_alerta_percentual'],
            'minimo_ocorrencias_alerta' => $dados['config']['minimo_ocorrencias_alerta'],
            'janela_alerta_dias' => $dados['config']['janela_alerta_dias'],
            'tolerancia_minutos' => $dados['config']['tolerancia_minutos'],
        ],
        'escola' => [
            'alunos_ativos' => count($dados['alunos']),
            'entradas_atrasadas' => $resumo['atrasos'],
            'saidas_antecipadas' => $resumo['saidas'],
            'pontualidade_percentual' => $resumo['pontualidade'],
            'entradas_atrasadas_periodo_anterior' => $resumoAntes['atrasos'],
            'saidas_antecipadas_periodo_anterior' => $resumoAntes['saidas'],
            'pontualidade_periodo_anterior_percentual' => $resumoAntes['pontualidade'],
        ],
        'turmas' => $turmas,
        'alunos' => $alunos,
        'alunos_com_ocorrencia_fora_da_lista' => max(0, count($comOcorrencia) - IA_MAXIMO_ALUNOS_NO_CONTEXTO),
        'alertas_atuais' => [
            'janela_dias' => $dados['config']['janela_alerta_dias'],
            'lista' => array_map(fn($al) => [
                'aluno' => $pseudonimos[(int) $al['id_aluno']],
                'turma' => (string) $al['turma'],
                'tipo' => $al['tipo'] === 'atrasos' ? 'entradas atrasadas' : 'saídas antecipadas',
                'prioridade' => $al['prioridade'],
                'ocorrencias' => (int) $al['ocorrencias'],
                'taxa_percentual' => $al['taxa'],
            ], $alertas),
        ],
        'avisos_as_familias' => [
            'pendentes' => (int) $dados['notificacoes']['pendentes'],
            'com_erro' => (int) $dados['notificacoes']['com_erro'],
        ],
    ];
    return [$contexto, $pseudonimos];
}

/** As mensagens (system + user) do pedido ao modelo. Função pura. */
function mensagensParaIa(array $contexto, string $perguntaSemDados): array {
    return [
        ['role' => 'system', 'content' => IA_INSTRUCOES],
        ['role' => 'user', 'content' => "DADOS DA ESCOLA (JSON):\n"
            . json_encode($contexto, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            . "\n\nPERGUNTA DA COORDENAÇÃO:\n" . $perguntaSemDados],
    ];
}

/** O texto da resposta do Workers AI (result.response; o formato de chat como alternativa), ou null. Função pura. */
function textoDaRespostaIa($json): ?string {
    if (!is_array($json)) {
        return null;
    }
    $texto = $json['result']['response'] ?? $json['result']['choices'][0]['message']['content'] ?? null;
    return is_string($texto) && trim($texto) !== '' ? trim($texto) : null;
}

// ---------------------------------------------------------------- banco e rede

/** Perguntas que a escola já fez hoje (no fuso da escola). */
function perguntasDeHoje(PDO $conexao, int $idEscola): int {
    $stmt = $conexao->prepare("SELECT perguntas FROM tb_uso_assistente_ia WHERE id_escola = ? AND dia = ?::date");
    $stmt->execute([$idEscola, hojeNaEscola()]);
    return (int) $stmt->fetchColumn();
}

/**
 * Reserva uma pergunta no dia $dia, numa transação com trava: nem a escola
 * passa do limite dela nem todas as escolas juntas passam do limite total
 * (a cota gratuita do provedor). Devolve [quantas a escola já fez no dia
 * contando esta, null] ou [null, 'limite_diario' | 'limite_total'].
 *
 * @return array{0: ?int, 1: ?string}
 */
function reservarPergunta(PDO $conexao, int $idEscola, string $dia, int $limite, int $limiteTotal, int $caracteres): array {
    $conexao->beginTransaction();
    try {
        $conexao->query("SELECT pg_advisory_xact_lock(" . TRAVA_ASSISTENTE_IA . ")");
        $stmt = $conexao->prepare("SELECT COALESCE(SUM(perguntas) FILTER (WHERE id_escola = ?), 0) AS da_escola,
                                          COALESCE(SUM(perguntas), 0) AS total
                                   FROM tb_uso_assistente_ia WHERE dia = ?::date");
        $stmt->execute([$idEscola, $dia]);
        $uso = $stmt->fetch(PDO::FETCH_ASSOC);
        $motivo = match (true) {
            (int) $uso['da_escola'] >= $limite => 'limite_diario',
            (int) $uso['total'] >= $limiteTotal => 'limite_total',
            default => null,
        };
        if ($motivo !== null) {
            $conexao->rollBack();
            return [null, $motivo];
        }
        $stmt = $conexao->prepare("
            INSERT INTO tb_uso_assistente_ia AS u (id_escola, dia, perguntas, caracteres_perguntas, ultima_pergunta_em)
            VALUES (?, ?::date, 1, ?, NOW())
            ON CONFLICT (id_escola, dia) DO UPDATE
                SET perguntas = u.perguntas + 1, caracteres_perguntas = u.caracteres_perguntas + EXCLUDED.caracteres_perguntas,
                    ultima_pergunta_em = NOW()
            RETURNING perguntas
        ");
        $stmt->execute([$idEscola, $dia, $caracteres]);
        $usadas = (int) $stmt->fetchColumn();
        $conexao->commit();
        return [$usadas, null];
    } catch (Throwable $erro) {
        if ($conexao->inTransaction()) {
            $conexao->rollBack();
        }
        throw $erro;
    }
}

/** Devolve a pergunta reservada no dia $dia quando o provedor falhou (a escola não perde a vez). */
function devolverPergunta(PDO $conexao, int $idEscola, string $dia, int $caracteres): void {
    $conexao->prepare("
        UPDATE tb_uso_assistente_ia SET perguntas = GREATEST(perguntas - 1, 0),
               caracteres_perguntas = GREATEST(caracteres_perguntas - ?, 0)
        WHERE id_escola = ? AND dia = ?::date
    ")->execute([$caracteres, $idEscola, $dia]);
}

/** A situação do assistente para a escola agora (situacaoDoAssistente com o ambiente e o banco). */
function situacaoDoAssistenteNoBanco(PDO $conexao, int $idEscola): array {
    [$ativa, $configurada] = [iaAtiva(), configuracaoIaFaltando() === []];
    $ligada = $ativa && $configurada;
    return situacaoDoAssistente($ativa, $configurada, cobrancaAtiva(), $ligada ? planoEfetivoNoBanco($conexao, $idEscola) : 'basico',
        $ligada ? perguntasDeHoje($conexao, $idEscola) : 0, limiteDiarioDaIa());
}

/** Os avisos às famílias da escola (ou da turma) que ainda não saíram. */
function avisosNaoEnviados(PDO $conexao, int $idEscola, ?int $idSala): array {
    $stmt = $conexao->prepare("
        SELECT COUNT(*) FILTER (WHERE n.status_notificacao = ?) AS pendentes,
               COUNT(*) FILTER (WHERE n.status_notificacao = ?) AS com_erro
        FROM tb_notificacao n
        JOIN tb_aluno a ON a.id_aluno = n.id_aluno
        JOIN tb_sala  s ON s.id_sala  = a.id_sala
        WHERE s.id_escola = ? AND (?::int IS NULL OR s.id_sala = ?::int)
    ");
    $stmt->bindValue(1, NOTIFICACAO_PENDENTE);
    $stmt->bindValue(2, NOTIFICACAO_ERRO);
    $stmt->bindValue(3, $idEscola);
    $stmt->bindValue(4, $idSala);
    $stmt->bindValue(5, $idSala);
    $stmt->execute();
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: ['pendentes' => 0, 'com_erro' => 0];
}

/**
 * Os dados da escola para contextoParaIa, todos pelas consultas de sempre
 * (presas a $idEscola): nada de outra escola entra.
 */
function dadosDaEscolaParaIa(PDO $conexao, int $idEscola, array $periodo, ?array $turma, string $pergunta): array {
    $anterior = periodoAnterior($periodo);
    $idSala = $turma === null ? null : (int) $turma['id_sala'];
    $config = configuracaoDaEscola($conexao, $idEscola);
    $calendario = calendarioDaEscola($conexao, $idEscola, $anterior['inicio'], $periodo['fim']);
    $alunos = alunosDaEscola($conexao, $idEscola, $idSala);
    $filtrarTurma = function (array $porAluno) use ($alunos): array {
        $ids = array_flip(array_map(fn($a) => (int) $a['id_aluno'], $alunos));
        return array_intersect_key($porAluno, $ids);
    };

    $stmtTurmas = $conexao->prepare("SELECT id_sala, nome_sala, periodo_sala FROM tb_sala
        WHERE id_escola = ? AND situacao_sala = 'ativa' AND (?::int IS NULL OR id_sala = ?::int) ORDER BY nome_sala");
    $stmtTurmas->bindValue(1, $idEscola);
    $stmtTurmas->bindValue(2, $idSala);
    $stmtTurmas->bindValue(3, $idSala);
    $stmtTurmas->execute();

    $alertas = buscarAlertas($conexao, $idEscola, $config);
    if ($idSala !== null) {
        $alertas = array_values(array_filter($alertas, fn($a) => (int) $a['id_sala'] === $idSala));
    }
    // Todos os alunos da escola (de qualquer turma, também os que saíram): para tirar os nomes da pergunta.
    $stmtNomes = $conexao->prepare("SELECT a.id_aluno, a.nome_aluno FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala WHERE s.id_escola = ?");
    $stmtNomes->execute([$idEscola]);
    $nomes = array_map('strval', $stmtNomes->fetchAll(PDO::FETCH_KEY_PAIR));
    $nomesDoContexto = [];
    foreach ($alunos as $aluno) {
        $nomesDoContexto[(int) $aluno['id_aluno']] = (string) $aluno['nome_aluno'];
    }

    return [
        'periodo' => $periodo,
        'anterior' => $anterior,
        'config' => $config,
        'turma' => $turma['nome_sala'] ?? null,
        'turmas' => $stmtTurmas->fetchAll(PDO::FETCH_ASSOC),
        'alunos' => $alunos,
        'dias_letivos' => diasLetivosEntre($periodo['inicio'], $periodo['fim'], $calendario),
        'dias_letivos_anterior' => diasLetivosEntre($anterior['inicio'], $anterior['fim'], $calendario),
        'atrasos' => $filtrarTurma(datasDeRegistros($conexao, 'atraso', $idEscola, $anterior['inicio'], $periodo['fim'])),
        'saidas' => $filtrarTurma(datasDeRegistros($conexao, 'saida', $idEscola, $anterior['inicio'], $periodo['fim'])),
        'alertas' => $alertas,
        'notificacoes' => avisosNaoEnviados($conexao, $idEscola, $idSala),
        'citados' => alunosCitadosNaPergunta($pergunta, $nomesDoContexto),
        'nomes' => $nomes,
    ];
}

/**
 * Pergunta ao modelo. Para o log vão só o código HTTP e o do erro do
 * provedor: nunca a pergunta, o contexto ou a resposta.
 *
 * @return array{0: ?string, 1: ?string} [texto, motivo da falha: 'provedor' | 'limite_do_provedor']
 */
function perguntarAoModelo(array $mensagens): array {
    $url = urlDoModelo(trim((string) getenv('IA_API_URL')) ?: IA_URL_PADRAO, trim((string) getenv('CLOUDFLARE_ACCOUNT_ID')),
        modeloDoValor(getenv('IA_MODELO') ?: null));
    $json = json_encode(['messages' => $mensagens, 'max_tokens' => IA_MAXIMO_TOKENS_RESPOSTA, 'temperature' => 0.2],
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => IA_TIMEOUT_SEGUNDOS,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . trim((string) getenv('CLOUDFLARE_AI_TOKEN')), 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS => $json,
    ]);
    $resposta = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $dados = is_string($resposta) ? json_decode($resposta, true) : null;
    $texto = $status >= 200 && $status < 300 ? textoDaRespostaIa($dados) : null;
    if ($texto === null) {
        $codigo = is_array($dados) ? ($dados['errors'][0]['code'] ?? '') : '';
        error_log("[BioFrequenciaApi] Assistente IA: falha no provedor (HTTP $status" . ($codigo !== '' ? ", código $codigo" : '') . ')');
        return [null, $status === 429 ? 'limite_do_provedor' : 'provedor'];
    }
    return [$texto, null];
}

const IA_CONVERSA_DIAS = 30;
const IA_CONVERSA_MAXIMO_ITENS = 200;

/** Chave própria da conversa (HKDF da BIOMETRIA_CHAVE); null sem a chave base: aí nada é guardado. */
function chaveDaConversaIa(?string $chaveBase): ?string {
    return $chaveBase === null ? null : hash_hkdf('sha256', $chaveBase, 32, 'biofrequencia/assistente-ia');
}

/** O dado cifrado só abre para a mesma escola e a mesma conta. */
function contextoDaConversaIa(int $idEscola, int $idCoordenacao): string {
    return "ia:escola:$idEscola:conta:$idCoordenacao";
}

/** Apaga de verdade as conversas que passaram dos 30 dias, de todas as escolas. */
function apagarConversasVencidasIa(PDO $conexao): int {
    return $conexao->exec("DELETE FROM tb_conversa_assistente_ia WHERE expira_em <= NOW()") ?: 0;
}

function guardarNaConversaIa(PDO $conexao, string $chave, int $idEscola, int $idCoordenacao,
                             string $pergunta, string $resposta, array $periodo, ?int $idTurma): int {
    $contexto = contextoDaConversaIa($idEscola, $idCoordenacao);
    $stmt = $conexao->prepare("
        INSERT INTO tb_conversa_assistente_ia
            (id_escola, id_coordenacao, pergunta_cifrada, resposta_cifrada, periodo_inicio, periodo_fim, id_turma, expira_em)
        VALUES (?, ?, ?, ?, ?, ?, ?, NOW() + make_interval(days => ?))
        RETURNING id_conversa
    ");
    $stmt->execute([$idEscola, $idCoordenacao, cifrarDado($pergunta, $chave, $contexto), cifrarDado($resposta, $chave, $contexto),
        $periodo['inicio'], $periodo['fim'], $idTurma, IA_CONVERSA_DIAS]);
    return (int) $stmt->fetchColumn();
}

/**
 * A conversa de quem está logado, naquela escola, da mais antiga para a
 * mais nova. Linhas que não abrem (chave trocada) ficam de fora.
 *
 * @return list<array{id: int, pergunta: string, resposta: string, periodo: array{inicio: string, fim: string},
 *                    id_turma: ?int, turma: ?string, criado_em: string, expira_em: string}>
 */
function conversaDaContaIa(PDO $conexao, string $chave, int $idEscola, int $idCoordenacao): array {
    apagarConversasVencidasIa($conexao);
    $stmt = $conexao->prepare("
        SELECT c.id_conversa, c.pergunta_cifrada, c.resposta_cifrada, c.periodo_inicio, c.periodo_fim, c.id_turma,
               s.nome_sala, c.criado_em, c.expira_em
        FROM tb_conversa_assistente_ia c
        LEFT JOIN tb_sala s ON s.id_sala = c.id_turma AND s.id_escola = c.id_escola
        WHERE c.id_escola = ? AND c.id_coordenacao = ? AND c.expira_em > NOW()
        ORDER BY c.criado_em DESC, c.id_conversa DESC
        LIMIT " . IA_CONVERSA_MAXIMO_ITENS);
    $stmt->execute([$idEscola, $idCoordenacao]);
    $contexto = contextoDaConversaIa($idEscola, $idCoordenacao);
    $itens = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $pergunta = decifrarDado($linha['pergunta_cifrada'], $chave, $contexto);
        $resposta = decifrarDado($linha['resposta_cifrada'], $chave, $contexto);
        if ($pergunta === null || $resposta === null) {
            continue;
        }
        $itens[] = [
            'id' => (int) $linha['id_conversa'],
            'pergunta' => $pergunta,
            'resposta' => $resposta,
            'periodo' => ['inicio' => $linha['periodo_inicio'], 'fim' => $linha['periodo_fim']],
            'id_turma' => $linha['id_turma'] === null ? null : (int) $linha['id_turma'],
            'turma' => $linha['nome_sala'],
            'criado_em' => $linha['criado_em'],
            'expira_em' => $linha['expira_em'],
        ];
    }
    return array_reverse($itens);
}

/** "Limpar a conversa": apaga de verdade tudo de quem está logado, naquela escola. */
function limparConversaDaContaIa(PDO $conexao, int $idEscola, int $idCoordenacao): int {
    $stmt = $conexao->prepare("DELETE FROM tb_conversa_assistente_ia WHERE id_escola = ? AND id_coordenacao = ?");
    $stmt->execute([$idEscola, $idCoordenacao]);
    return $stmt->rowCount();
}
