<?php
/**
 * O banco da importação de entradas atrasadas e saídas antecipadas (as
 * regras puras ficam em helpers/importacaoOcorrencias.php): os alunos da
 * escola, o que já está registrado nos dias da planilha, o calendário e a
 * tolerância - e a gravação, pela mesma função do lançamento manual.
 */

require_once __DIR__ . '/importacaoOcorrencias.php';
require_once __DIR__ . '/registroEvento.php';
require_once __DIR__ . '/anoLetivo.php';

/** Alunos da escola, por turma e nome: id => ['nome', 'turma', 'periodo', 'inicio', 'fim']. */
function alunosDaEscolaParaOcorrencias(PDO $conexao, int $idEscola): array {
    $busca = $conexao->prepare("
        SELECT a.id_aluno, a.nome_aluno, s.nome_sala, s.periodo_sala,
               to_char(s.horario_inicio, 'HH24:MI') AS inicio,
               to_char(s.horario_fim, 'HH24:MI') AS fim
        FROM tb_aluno a
        JOIN tb_sala s ON s.id_sala = a.id_sala
        WHERE s.id_escola = ? AND a.situacao_aluno = 'ativo'
        ORDER BY s.nome_sala, a.nome_aluno, a.id_aluno
    ");
    $busca->execute([$idEscola]);
    $alunos = [];
    foreach ($busca->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $alunos[(int) $linha['id_aluno']] = [
            'nome' => $linha['nome_aluno'],
            'turma' => $linha['nome_sala'],
            'periodo' => $linha['periodo_sala'],
            'inicio' => $linha['inicio'],
            'fim' => $linha['fim'],
            'encerrada' => in_array($linha['encerrada'], [true, 't', 'true', 1, '1'], true),
        ];
    }
    return $alunos;
}

/** Turmas da escola, também as sem aluno: chaveDeNome => ['id_sala', 'nome', 'periodo', 'inicio', 'fim']. */
function turmasDaEscolaParaOcorrencias(PDO $conexao, int $idEscola): array {
    $busca = $conexao->prepare("
        SELECT id_sala, nome_sala, periodo_sala, to_char(horario_inicio, 'HH24:MI') AS inicio, to_char(horario_fim, 'HH24:MI') AS fim,
               situacao_sala = 'encerrada' AS encerrada
        FROM tb_sala WHERE id_escola = ? ORDER BY nome_sala, id_sala
    ");
    $busca->execute([$idEscola]);
    $turmas = [];
    foreach ($busca->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $turmas[chaveDeNome($linha['nome_sala'])] ??= [
            'id_sala' => (int) $linha['id_sala'],
            'nome' => $linha['nome_sala'],
            'periodo' => $linha['periodo_sala'],
            'inicio' => $linha['inicio'],
            'fim' => $linha['fim'],
            'encerrada' => in_array($linha['encerrada'], [true, 't', 'true', 1, '1'], true),
        ];
    }
    return $turmas;
}

/**
 * O que a prévia precisa saber da escola (formato em
 * montarPreviaDeOcorrencias): os alunos e as turmas, e só os registros e o
 * calendário entre a primeira e a última data da planilha.
 */
function dadosDaEscolaParaOcorrencias(PDO $conexao, int $idEscola, array $linhas): array {
    $alunos = alunosDaEscolaParaOcorrencias($conexao, $idEscola);
    $datas = [];
    foreach ($linhas as [, $valores]) {
        $data = lerDataDaCelula($valores['data'] ?? null, true);
        if ($data !== null) $datas[] = $data;
    }

    $registros = [];
    $calendario = [];
    if ($datas !== [] && $alunos !== []) {
        $inicio = min($datas);
        $fim = max($datas);
        foreach (EVENTOS_FREQUENCIA as $tipo => $c) {
            $dia = sqlDataNaEscola("r.{$c['data']}");
            $busca = $conexao->prepare("
                SELECT r.id_aluno, {$dia}::text AS dia,
                       to_char((r.{$c['data']}) AT TIME ZONE 'UTC' AT TIME ZONE '" . FUSO_ESCOLA . "', 'HH24:MI') AS hora
                FROM {$c['tabela']} r
                JOIN tb_aluno a ON a.id_aluno = r.id_aluno
                JOIN tb_sala s ON s.id_sala = a.id_sala
                WHERE s.id_escola = ? AND r.cancelado_em IS NULL AND {$dia} BETWEEN ?::date AND ?::date
                ORDER BY r.{$c['id']}
            ");
            $busca->execute([$idEscola, $inicio, $fim]);
            foreach ($busca->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $registros["{$tipo}|{$r['id_aluno']}|{$r['dia']}"] ??= $r['hora'];
            }
        }
        $calendario = calendarioDaEscola($conexao, $idEscola, $inicio, $fim);
    }

    return [
        'alunos' => $alunos,
        'turmas' => turmasDaEscolaParaOcorrencias($conexao, $idEscola),
        'registros' => $registros,
        'calendario' => $calendario,
        'tolerancia' => (int) configuracaoDaEscola($conexao, $idEscola)['tolerancia_minutos'],
    ];
}

/** Agora no fuso da escola ('Y-m-d H:i'), para a prévia recusar o futuro. */
function agoraNaEscolaParaPrevia(): string {
    return agoraUtc()->setTimezone(fusoEscola())->format('Y-m-d H:i');
}

/**
 * Grava a prévia - DENTRO da transação de quem chama: primeiro os alunos
 * novos, nas turmas que a escola já tem (sem data de nascimento e com gênero
 * "Indefinido", para completar depois), depois as linhas 'nova', pela mesma função do
 * lançamento manual, que trava cada aluno e não duplica o dia. Entrada
 * atrasada importada é lançamento da coordenação (origem 'manual').
 * Devolve as contagens e os alunos que ganharam registro (para o aviso de
 * limite).
 */
function gravarOcorrenciasImportadas(PDO $conexao, int $idEscola, int $idCoordenacao, array $previa, array $turmasDaEscola): array {
    $resultado = ['atrasos_criados' => 0, 'saidas_criadas' => 0, 'alunos_criados' => 0, 'turmas_criadas' => 0, 'alunos' => []];

    $idDaTurma = array_map(fn($turma) => $turma['id_sala'], $turmasDaEscola);
    $idDoAlunoNovo = [];
    $novoAluno = $conexao->prepare("
        INSERT INTO tb_aluno (nome_aluno, id_sala, dta_nasc_aluno, genero_aluno) VALUES (?, ?, NULL, 'Indefinido') RETURNING id_aluno
    ");
    $anoLetivo = anoLetivoVigente(anoLetivoEncerrado($conexao, $idEscola), agoraNaEscola());
    foreach ($previa['alunos_novos'] ?? [] as $aluno) {
        $novoAluno->execute([mb_substr(nomeDeAlunoPadronizado($aluno['nome']), 0, 150), $idDaTurma[$aluno['turma']]]);
        $idNovo = (int) $novoAluno->fetchColumn();
        abrirMatricula($conexao, $idNovo, (int) $idDaTurma[$aluno['turma']], $anoLetivo, $idCoordenacao);
        $idDoAlunoNovo[$aluno['chave']] = $idNovo;
        $resultado['alunos_criados']++;
    }

    foreach ($previa['linhas'] as $linha) {
        if ($linha['situacao'] !== 'nova') continue;
        $idAluno = $linha['id_aluno'] ?? $idDoAlunoNovo[$linha['chave_aluno_novo']];
        $extras = $linha['tipo'] === 'atraso' ? ['origem' => 'manual'] : ['retirado_por' => $linha['retirado_por']];
        $gravado = registrarEventoFrequencia(
            $conexao, $linha['tipo'], (int) $idAluno, $idCoordenacao, localParaUtc("{$linha['data']} {$linha['hora']}"),
            $linha['motivo'], $linha['observacao'], $linha['justificado'], $extras
        );
        if ($gravado['ja_existia']) continue;
        $resultado[$linha['tipo'] === 'atraso' ? 'atrasos_criados' : 'saidas_criadas']++;
        $resultado['alunos'][(int) $idAluno] = true;
    }
    $resultado['alunos'] = array_keys($resultado['alunos']);
    return $resultado;
}
