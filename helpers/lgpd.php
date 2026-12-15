<?php
require_once __DIR__ . '/escola.php';
require_once __DIR__ . '/logAcessoDado.php';
require_once __DIR__ . '/consentimentoBiometria.php';
require_once __DIR__ . '/contatoResponsavel.php';
require_once __DIR__ . '/descadastroEmail.php';
require_once __DIR__ . '/resposta.php';

/**
 * Direitos dos titulares (LGPD, art. 18) - alunos e responsáveis - pela
 * gestão da escola, que é a controladora dos dados:
 *   - exportar tudo o que o sistema guarda de um aluno ou responsável
 *     (JSON ou CSV), com registro de quem exportou (tb_log_acesso_dado);
 *   - anonimizar, só a pedido explícito da gestão (nunca sozinho): o
 *     cadastro fica, sem nome nem dados pessoais, para os números da
 *     escola (faltas, atrasos, presenças) continuarem certos; a biometria
 *     é apagada;
 *   - registrar os pedidos (tb_pedido_titular) com o prazo de 15 dias;
 *   - o tempo de guarda depois do cancelamento (retencao_meses), sem
 *     exclusão automática.
 */

const TIPOS_DE_PEDIDO = [
    'confirmacao' => 'Confirmação de que há dados',
    'acesso' => 'Acesso aos dados',
    'correcao' => 'Correção de dados',
    'anonimizacao' => 'Anonimização ou exclusão',
    'portabilidade' => 'Portabilidade',
    'informacao' => 'Informação sobre compartilhamento',
    'revogacao' => 'Revogação de consentimento',
    'oposicao' => 'Oposição a um tratamento',
];
const PRAZO_DO_PEDIDO_DIAS = 15;
const RETENCAO_PADRAO_MESES = 12;
const MARCA_DA_ANONIMIZACAO = '[apagado na anonimização]';

/** O dia em que vence o pedido recebido em $recebidoEm (Y-m-d). Função pura. */
function prazoDoPedido(string $recebidoEm): string {
    return (new DateTimeImmutable($recebidoEm))->modify('+' . PRAZO_DO_PEDIDO_DIAS . ' days')->format('Y-m-d');
}

/** no_prazo | vence_hoje | atrasado | encerrado. Função pura. */
function situacaoDoPrazo(string $prazo, string $situacao, string $hoje): string {
    if ($situacao !== 'aberto') {
        return 'encerrado';
    }
    return $hoje < $prazo ? 'no_prazo' : ($hoje === $prazo ? 'vence_hoje' : 'atrasado');
}

/**
 * Lê um pedido novo: { tipo, titular: aluno|responsavel, id_aluno | id_responsavel,
 * solicitante, descricao?, recebido_em? (Y-m-d, padrão hoje) }. Função pura.
 *
 * @return array{0: ?array, 1: ?string}
 */
function lerPedidoDoTitular(array $dados, string $hoje): array {
    $tipo = $dados['tipo'] ?? null;
    if (!is_string($tipo) || !isset(TIPOS_DE_PEDIDO[$tipo])) {
        return [null, 'Escolha o tipo do pedido.'];
    }
    $titular = $dados['titular'] ?? null;
    if (!in_array($titular, ['aluno', 'responsavel'], true)) {
        return [null, 'Diga se o pedido é sobre um aluno ou sobre um responsável.'];
    }
    $campoId = $titular === 'aluno' ? 'id_aluno' : 'id_responsavel';
    $id = $dados[$campoId] ?? null;
    if (!is_int($id) && !(is_string($id) && ctype_digit($id)) || (int) $id <= 0) {
        return [null, $titular === 'aluno' ? 'Escolha o aluno do pedido.' : 'Escolha o responsável do pedido.'];
    }
    $solicitante = is_string($dados['solicitante'] ?? null) ? trim($dados['solicitante']) : '';
    if ($solicitante === '' || mb_strlen($solicitante) > 150) {
        return [null, 'Informe quem fez o pedido (até 150 caracteres).'];
    }
    $descricao = $dados['descricao'] ?? null;
    if ($descricao !== null && (!is_string($descricao) || mb_strlen(trim($descricao)) > 1000)) {
        return [null, 'A descrição pode ter até 1000 caracteres.'];
    }
    $recebidoEm = $dados['recebido_em'] ?? $hoje;
    $data = is_string($recebidoEm) ? DateTimeImmutable::createFromFormat('!Y-m-d', $recebidoEm) : false;
    if ($data === false || $data->format('Y-m-d') !== $recebidoEm || $recebidoEm > $hoje) {
        return [null, 'Informe a data em que o pedido chegou (não pode ser futura).'];
    }
    return [[
        'tipo' => $tipo,
        'titular' => $titular,
        'id_aluno' => $titular === 'aluno' ? (int) $id : null,
        'id_responsavel' => $titular === 'responsavel' ? (int) $id : null,
        'solicitante' => $solicitante,
        'descricao' => is_string($descricao) && trim($descricao) !== '' ? trim($descricao) : null,
        'recebido_em' => $recebidoEm,
        'prazo_em' => prazoDoPedido($recebidoEm),
    ], null];
}

/**
 * Os dados exportados viram linhas "seção, item, campo, valor" (uma linha
 * por campo), com o BOM para o Excel abrir os acentos. Função pura.
 */
function csvDaExportacao(array $dados): string {
    $saida = fopen('php://temp', 'r+');
    fputcsv($saida, ['secao', 'item', 'campo', 'valor'], ',', '"', '');
    foreach ($dados as $secao => $conteudo) {
        $itens = is_array($conteudo) && array_is_list($conteudo) ? $conteudo : [$conteudo];
        foreach ($itens as $indice => $item) {
            foreach (is_array($item) ? $item : ['valor' => $item] as $campo => $valor) {
                if (is_bool($valor)) {
                    $valor = $valor ? 'sim' : 'não';
                } elseif (is_array($valor)) {
                    $valor = json_encode($valor, JSON_UNESCAPED_UNICODE);
                }
                // Planilhas executam células que começam com = + - @ (injeção de fórmula).
                $texto = (string) ($valor ?? '');
                if ($texto !== '' && str_contains('=+-@', $texto[0]) && !is_numeric($texto)) {
                    $texto = "'" . $texto;
                }
                fputcsv($saida, [$secao, $indice + 1, $campo, $texto], ',', '"', '');
            }
        }
    }
    rewind($saida);
    $csv = stream_get_contents($saida);
    fclose($saida);
    return "\xEF\xBB\xBF" . $csv;
}

/** O texto que comunica o tempo de guarda à escola. Função pura. */
function textoDaRetencao(int $meses): string {
    return "Se o plano for cancelado, os dados da escola ficam guardados por $meses "
        . ($meses === 1 ? 'mês' : 'meses') . ' e podem ser exportados nesse período. '
        . 'O BioFrequência não apaga nada automaticamente: a exclusão depois desse prazo só é feita com aviso à gestão da escola.';
}

function linhasDe(PDO $conexao, string $sql, array $parametros): array {
    $stmt = $conexao->prepare($sql);
    $stmt->execute($parametros);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Tudo o que o sistema guarda do aluno (a biometria só como "existe": os vetores não saem). */
function dadosDoAluno(PDO $conexao, int $idAluno): array {
    $p = [$idAluno];
    $cadastro = linhasDe($conexao, "
        SELECT a.id_aluno, a.nome_aluno, a.dta_nasc_aluno, a.genero_aluno, a.situacao_aluno, a.criado_em, a.anonimizado_em,
               s.nome_sala AS turma, e.nome_escola AS escola
        FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala JOIN tb_escola e ON e.id_escola = s.id_escola
        WHERE a.id_aluno = ?", $p)[0] ?? [];
    return [
        'aluno' => $cadastro,
        'matriculas' => linhasDe($conexao, "
            SELECT m.ano_letivo, s.nome_sala AS turma, m.inicio, m.fim, m.resultado
            FROM tb_matricula m JOIN tb_sala s ON s.id_sala = m.id_sala WHERE m.id_aluno = ? ORDER BY m.inicio", $p),
        'responsaveis' => linhasDe($conexao, "
            SELECT r.nome_responsavel, ar.parentesco
            FROM tb_aluno_responsavel ar JOIN tb_responsavel r ON r.id_responsavel = ar.id_responsavel
            WHERE ar.id_aluno = ? ORDER BY r.nome_responsavel", $p),
        'atrasos' => linhasDe($conexao, "
            SELECT dta_atraso AS momento, motivo_atraso AS motivo, justificado_atraso AS justificado, observacao_atraso AS observacao,
                   origem, cancelado_em
            FROM tb_atraso WHERE id_aluno = ? ORDER BY dta_atraso", $p),
        'saidas_antecipadas' => linhasDe($conexao, "
            SELECT dta_saida AS momento, motivo_saida AS motivo, justificado_saida AS justificado, observacao_saida AS observacao,
                   retirado_por, cancelado_em
            FROM tb_saida_antecipada WHERE id_aluno = ? ORDER BY dta_saida", $p),
        'faltas' => linhasDe($conexao, "
            SELECT dta_falta AS momento, motivo_falta AS motivo, justificado_falta AS justificado, observacao_falta AS observacao
            FROM tb_falta WHERE id_aluno = ? ORDER BY dta_falta", $p),
        'presencas' => linhasDe($conexao, "
            SELECT dia_letivo, registrada_em, metodo, cancelado_em FROM tb_presenca WHERE id_aluno = ? ORDER BY registrada_em", $p),
        'acompanhamentos' => linhasDe($conexao, "
            SELECT data_registro, canal, observacao FROM tb_acompanhamento WHERE id_aluno = ? ORDER BY data_registro", $p),
        'ocorrencias_do_celular' => linhasDe($conexao, "
            SELECT criado_em, tipo, motivo, observacao, status FROM tb_ocorrencia_pendente WHERE id_aluno = ? ORDER BY criado_em", $p),
        'avisos_as_familias' => linhasDe($conexao, "
            SELECT n.data_envio_notificacao AS enviado_em, n.canal, n.tipo_aviso, n.assunto, n.mensagem, n.status_notificacao AS situacao,
                   r.nome_responsavel AS para
            FROM tb_notificacao n LEFT JOIN tb_responsavel r ON r.id_responsavel = n.id_responsavel
            WHERE n.id_aluno = ? ORDER BY n.id_notificacao", $p),
        'biometria' => [
            'facial_cadastrada' => (int) linhasDe($conexao, "SELECT count(*) AS n FROM tb_biometria_facial WHERE id_aluno = ?", $p)[0]['n'] > 0,
            'digitais_cadastradas' => (int) linhasDe($conexao, "SELECT count(*) AS n FROM tb_biometria_digital WHERE id_aluno = ?", $p)[0]['n'],
            'observacao' => 'Os vetores biométricos ficam cifrados e não são exportados.',
        ],
        'consentimento_biometria' => linhasDe($conexao, "
            SELECT acao, nome_responsavel, metodo, versao_termo, evidencia, origem, criado_em
            FROM tb_evento_consentimento_biometria WHERE id_aluno = ? ORDER BY criado_em, id_evento", $p),
    ];
}

/** Tudo o que o sistema guarda do responsável nesta escola. */
function dadosDoResponsavel(PDO $conexao, int $idResponsavel, int $idEscola): array {
    $cadastro = linhasDe($conexao, "
        SELECT id_responsavel, nome_responsavel, cpf_responsavel, telefone_responsavel, email_responsavel, genero_responsavel,
               canal_preferido, anonimizado_em
        FROM tb_responsavel WHERE id_responsavel = ? AND id_escola = ?", [$idResponsavel, $idEscola])[0] ?? [];
    $email = (string) ($cadastro['email_responsavel'] ?? '');
    $telefone = telefoneParaWhatsapp($cadastro['telefone_responsavel'] ?? null);
    return [
        'responsavel' => $cadastro,
        'alunos' => linhasDe($conexao, "
            SELECT a.nome_aluno, ar.parentesco FROM tb_aluno_responsavel ar JOIN tb_aluno a ON a.id_aluno = ar.id_aluno
            WHERE ar.id_responsavel = ? ORDER BY a.nome_aluno", [$idResponsavel]),
        'avisos_recebidos' => linhasDe($conexao, "
            SELECT data_envio_notificacao AS enviado_em, canal, tipo_aviso, assunto, mensagem, status_notificacao AS situacao
            FROM tb_notificacao WHERE id_responsavel = ? ORDER BY id_notificacao", [$idResponsavel]),
        'consentimentos_biometria' => linhasDe($conexao, "
            SELECT e.acao, a.nome_aluno, e.metodo, e.versao_termo, e.evidencia, e.criado_em
            FROM tb_evento_consentimento_biometria e JOIN tb_aluno a ON a.id_aluno = e.id_aluno
            WHERE e.id_responsavel = ? ORDER BY e.criado_em, e.id_evento", [$idResponsavel]),
        'preferencias_de_contato' => [
            'email_descadastrado' => $email !== '' && (bool) linhasDe($conexao,
                "SELECT 1 FROM tb_descadastro_email WHERE id_escola = ? AND email_hash = ?", [$idEscola, hashDoEmailDeAviso($email)]),
            'whatsapp_descadastrado' => $telefone !== null && (bool) linhasDe($conexao,
                "SELECT 1 FROM tb_descadastro_whatsapp WHERE telefone_hash IN (?, ?)", array_pad(hashesDoTelefone($telefone), 2, '')),
        ],
    ];
}

/** Troca o texto das mensagens (fica a contagem de avisos, sem o conteúdo). */
function apagarTextoDosAvisos(PDO $conexao, string $coluna, int $id): int {
    $stmt = $conexao->prepare("UPDATE tb_notificacao SET mensagem = ?, assunto = NULL WHERE $coluna = ? AND mensagem IS DISTINCT FROM ?");
    $stmt->execute([MARCA_DA_ANONIMIZACAO, $id, MARCA_DA_ANONIMIZACAO]);
    return $stmt->rowCount();
}

/**
 * Anonimiza o responsável (precisa estar numa transação): sem nome, CPF,
 * contato e gênero; sem vínculos com alunos; os textos dos avisos
 * apagados; as sessões do app da família com o CPF encerradas. Os
 * eventos do consentimento da biometria ficam (prova do que foi
 * autorizado, art. 8º, § 2º).
 */
function anonimizarResponsavel(PDO $conexao, int $idResponsavel, int $idEscola, int $idCoordenacao): array {
    $busca = $conexao->prepare("SELECT cpf_responsavel FROM tb_responsavel WHERE id_responsavel = ? AND id_escola = ? FOR UPDATE");
    $busca->execute([$idResponsavel, $idEscola]);
    $cpf = $busca->fetchColumn();
    $vinculos = $conexao->prepare("DELETE FROM tb_aluno_responsavel WHERE id_responsavel = ?");
    $vinculos->execute([$idResponsavel]);
    $conexao->prepare("
        UPDATE tb_responsavel SET nome_responsavel = ?, cpf_responsavel = NULL, telefone_responsavel = NULL,
               email_responsavel = NULL, genero_responsavel = NULL, anonimizado_em = NOW()
        WHERE id_responsavel = ? AND id_escola = ?
    ")->execute(["RESPONSÁVEL ANONIMIZADO #$idResponsavel", $idResponsavel, $idEscola]);
    $avisos = apagarTextoDosAvisos($conexao, 'id_responsavel', $idResponsavel);
    $sessoes = 0;
    if (is_string($cpf) && $cpf !== '') {
        $apaga = $conexao->prepare("DELETE FROM tb_sessao_familia WHERE cpf_responsavel = ?");
        $apaga->execute([preg_replace('/\D/', '', $cpf)]);
        $sessoes = $apaga->rowCount();
    }
    registrarAcessoDado($conexao, $idEscola, $idCoordenacao, 'anonimizacao', 'tb_responsavel', $idResponsavel, 'Anonimização a pedido do titular');
    return ['vinculos_removidos' => $vinculos->rowCount(), 'avisos_sem_texto' => $avisos, 'sessoes_encerradas' => $sessoes];
}

/**
 * Anonimiza o aluno que já saiu da escola (precisa estar numa transação):
 * nome trocado por "ALUNO ANONIMIZADO #id", sem nascimento e gênero; a
 * biometria e o consentimento atual apagados (com o evento de revogação);
 * observações e "quem buscou" apagados; textos dos avisos apagados;
 * vínculos com responsáveis removidos - quem fica sem nenhum aluno é
 * anonimizado também. Ficam as datas, os tipos e os motivos dos registros
 * (os números da escola), as matrículas e o histórico de auditoria (só
 * inclusões, prova de quem cancelou o quê).
 */
function anonimizarAluno(PDO $conexao, int $idAluno, int $idEscola, int $idCoordenacao): array {
    $conexao->prepare("
        UPDATE tb_aluno SET nome_aluno = ?, dta_nasc_aluno = NULL, genero_aluno = NULL, anonimizado_em = NOW() WHERE id_aluno = ?
    ")->execute(["ALUNO ANONIMIZADO #$idAluno", $idAluno]);
    $conexao->prepare("DELETE FROM tb_backup_nome_aluno WHERE id_aluno = ?")->execute([$idAluno]);

    $consentimento = $conexao->prepare("SELECT 1 FROM tb_consentimento_biometria WHERE id_aluno = ?");
    $consentimento->execute([$idAluno]);
    $tinhaConsentimento = $consentimento->fetchColumn() !== false;
    $biometria = 0;
    foreach (['tb_biometria_facial', 'tb_biometria_digital', 'tb_consentimento_biometria'] as $tabela) {
        $apaga = $conexao->prepare("DELETE FROM $tabela WHERE id_aluno = ?");
        $apaga->execute([$idAluno]);
        $biometria += $tabela === 'tb_consentimento_biometria' ? 0 : $apaga->rowCount();
    }
    if ($tinhaConsentimento) {
        registrarEventoDeConsentimento($conexao, $idAluno, $idEscola, 'revogado', null, null, [], 'anonimizacao', $idCoordenacao);
    }
    $conexao->prepare("UPDATE tb_dispositivo_aluno SET ativo = FALSE, revogado_em = COALESCE(revogado_em, NOW()) WHERE id_aluno = ?")
        ->execute([$idAluno]);

    foreach ([
        "UPDATE tb_atraso SET observacao_atraso = NULL WHERE id_aluno = ?",
        "UPDATE tb_falta SET observacao_falta = NULL WHERE id_aluno = ?",
        "UPDATE tb_saida_antecipada SET observacao_saida = NULL, retirado_por = NULL WHERE id_aluno = ?",
        "UPDATE tb_acompanhamento SET observacao = NULL WHERE id_aluno = ?",
        "UPDATE tb_ocorrencia_pendente SET observacao = NULL, observacao_revisao = NULL WHERE id_aluno = ?",
    ] as $sql) {
        $conexao->prepare($sql)->execute([$idAluno]);
    }
    $avisos = apagarTextoDosAvisos($conexao, 'id_aluno', $idAluno);

    $busca = $conexao->prepare("DELETE FROM tb_aluno_responsavel WHERE id_aluno = ? RETURNING id_responsavel");
    $busca->execute([$idAluno]);
    $responsaveis = array_map('intval', $busca->fetchAll(PDO::FETCH_COLUMN));
    $anonimizados = 0;
    foreach ($responsaveis as $idResponsavel) {
        $outros = $conexao->prepare("SELECT 1 FROM tb_aluno_responsavel WHERE id_responsavel = ? LIMIT 1");
        $outros->execute([$idResponsavel]);
        if ($outros->fetchColumn() === false) {
            anonimizarResponsavel($conexao, $idResponsavel, $idEscola, $idCoordenacao);
            $anonimizados++;
        }
    }

    registrarAcessoDado($conexao, $idEscola, $idCoordenacao, 'anonimizacao', 'tb_aluno', $idAluno, 'Anonimização a pedido do titular');
    return [
        'biometrias_apagadas' => $biometria,
        'avisos_sem_texto' => $avisos,
        'responsaveis_desvinculados' => count($responsaveis),
        'responsaveis_anonimizados' => $anonimizados,
    ];
}

/** Marca como concluído o pedido ligado a uma ação (exportação, anonimização), se for desta escola e estiver aberto. */
function concluirPedidoDoTitular(PDO $conexao, ?int $idPedido, int $idEscola, int $idCoordenacao, string $resposta): bool {
    if ($idPedido === null) {
        return false;
    }
    $stmt = $conexao->prepare("
        UPDATE tb_pedido_titular SET situacao = 'concluido', resposta = ?, concluido_por = ?, concluido_em = NOW()
        WHERE id_pedido = ? AND id_escola = ? AND situacao = 'aberto'
    ");
    $stmt->execute([mb_substr($resposta, 0, 1000), $idCoordenacao, $idPedido, $idEscola]);
    return $stmt->rowCount() === 1;
}

/** Meses de guarda depois do cancelamento (padrão 12). */
function retencaoDaEscola(PDO $conexao, int $idEscola): int {
    $stmt = $conexao->prepare("SELECT retencao_meses FROM tb_configuracao_escola WHERE id_escola = ?");
    $stmt->execute([$idEscola]);
    $meses = $stmt->fetchColumn();
    return $meses === false ? RETENCAO_PADRAO_MESES : (int) $meses;
}

/** Lê "formato" (json, o padrão, ou csv) e o id_pedido opcional. Função pura. */
function lerOpcoesDaExportacao(array $dados): array {
    $formato = $dados['formato'] ?? 'json';
    $idPedido = $dados['id_pedido'] ?? null;
    if (!in_array($formato, ['json', 'csv'], true)) {
        return [null, 'Escolha o formato: JSON ou CSV.'];
    }
    if ($idPedido !== null && !(is_int($idPedido) && $idPedido > 0)) {
        return [null, 'Pedido inválido.'];
    }
    return [['formato' => $formato, 'id_pedido' => $idPedido], null];
}

/** Entrega a exportação: JSON no formato de sempre da API, ou o arquivo CSV. */
function entregarExportacao(array $dados, string $formato, string $nomeArquivo): void {
    if ($formato === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $nomeArquivo . '.csv"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo csvDaExportacao($dados);
        exit;
    }
    header('Cache-Control: no-store');
    enviarSucesso("Dados exportados.", ['exportado_em' => gmdate('Y-m-d\\TH:i:s\\Z'), 'dados' => $dados]);
}
