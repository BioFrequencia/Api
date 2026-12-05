<?php
require_once __DIR__ . '/tempo.php';

/**
 * Ciclo de vida do aluno e da turma (migrações 014 e 016).
 *
 * Fim do ano letivo: a gestão diz, para cada turma, o que acontece com os
 * alunos dela - passam para outra turma, saem da escola ou ficam onde
 * estão - e abre exceções aluno a aluno (quem repetiu, quem foi
 * transferido). A tela já vem preenchida com uma sugestão (a próxima série
 * com a mesma letra - do 9º ano, a 1ª série do Ensino Médio, se a escola
 * tem -, ou "concluiu" na última série), mas nada acontece sem
 * a gestão confirmar: o sistema nunca move, retira ou apaga aluno sozinho.
 * Os destinos seguem a ordem das séries (erroNaOrdemDasSeries): quem
 * passou vai para a série seguinte, quem repetiu fica na mesma série e só
 * conclui quem está na última - quando dá para ler a série no nome das
 * turmas; sem ela ("Sala Azul"), qualquer turma ativa vale.
 *
 * Quem sai NÃO é apagado: fica com situacao_aluno 'concluiu',
 * 'transferido' ou 'abandonou' e some das listas, do app de biometria, dos
 * alertas e do resumo às famílias; o histórico (entradas, saídas,
 * presenças, avisos e as matrículas de cada ano) continua guardado. A
 * biometria de quem sai é apagada na hora: a escola não tem mais por que
 * guardar um dado sensível (LGPD, art. 15 e 16).
 *
 * Matrícula (tb_matricula): em que turma o aluno esteve em cada ano
 * letivo e como terminou. Uma aberta por aluno (a turma atual).
 */

const SITUACOES_ALUNO = ['ativo', 'concluiu', 'transferido', 'abandonou'];
/** Trava do encerramento por escola (pg_advisory_xact_lock): dois cliques não encerram o ano duas vezes. */
const TRAVA_ANO_LETIVO = 7016;
/** Como o aluno pode sair da escola (situação e resultado da matrícula). */
const SAIDAS_DA_ESCOLA = ['concluiu', 'transferido', 'abandonou'];
const RESULTADOS_MATRICULA = ['aprovado', 'reprovado', 'concluiu', 'transferido', 'abandonou', 'remanejado'];

// ------------------------------------------------------------------ ano letivo

/** O ano pedido já foi encerrado (por outra requisição, ou antes). */
final class AnoLetivoJaEncerrado extends RuntimeException {
    public function __construct(public readonly int $anoEncerrado) {
        parent::__construct("O ano letivo de $anoEncerrado já foi encerrado.");
    }
}

/** Agora no fuso da escola (para ano e mês do calendário escolar). */
function agoraNaEscola(): DateTimeImmutable {
    return agoraUtc()->setTimezone(fusoEscola());
}

/**
 * O ano letivo em que os alunos estão agora: o do calendário, ou o
 * seguinte ao último encerrado (encerrar 2026 em dezembro já põe a escola
 * em 2027). Função pura.
 */
function anoLetivoVigente(?int $anoEncerrado, DateTimeImmutable $agoraLocal): int {
    return max((int) $agoraLocal->format('Y'), ($anoEncerrado ?? 0) + 1);
}

/**
 * Que ano o encerramento fecha: o do calendário; em janeiro e fevereiro,
 * sempre o anterior (as aulas do ano corrente ainda não começaram). Se
 * esse ano já foi encerrado, não há outro para encerrar (409). Função pura.
 */
function anoParaEncerrar(DateTimeImmutable $agoraLocal): int {
    $ano = (int) $agoraLocal->format('Y');
    return (int) $agoraLocal->format('n') <= 2 ? $ano - 1 : $ano;
}

/**
 * O ano que a gestão ainda precisa encerrar, para o lembrete do painel:
 * em dezembro, o ano corrente; em janeiro e fevereiro, o anterior - só se
 * ele não foi encerrado e a escola tem alunos ativos. Senão, null. Função pura.
 */
function lembreteDoAnoLetivo(?int $anoEncerrado, bool $temAlunosAtivos, DateTimeImmutable $agoraLocal): ?int {
    if (!$temAlunosAtivos) {
        return null;
    }
    $ano = (int) $agoraLocal->format('Y');
    $mes = (int) $agoraLocal->format('n');
    if ($mes === 12 && ($anoEncerrado ?? 0) < $ano) {
        return $ano;
    }
    if ($mes <= 2 && ($anoEncerrado ?? 0) < $ano - 1) {
        return $ano - 1;
    }
    return null;
}

/** O último ano letivo que a escola encerrou (null: nenhum). */
function anoLetivoEncerrado(PDO $conexao, int $idEscola): ?int {
    $stmt = $conexao->prepare("SELECT ano_letivo_encerrado FROM tb_configuracao_escola WHERE id_escola = ?");
    $stmt->execute([$idEscola]);
    $ano = $stmt->fetchColumn();
    return $ano === false || $ano === null ? null : (int) $ano;
}

// ------------------------------------------------------------------ sugestão de destino

/**
 * A série e a letra lidas do nome da turma: "6º ano C", "1ª série A",
 * "3ª Série EM A", "1º A", "1A", "9 A". nivel: 'EF' (º, "ano"), 'EM' (ª,
 * "série", "EM") ou null. Nome sem série no começo ("Sala Azul", "EJA
 * Termo 1"): null. Função pura.
 *
 * @return ?array{serie: int, letra: ?string, nivel: ?string}
 */
function serieDaTurma(string $nome): ?array {
    $texto = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $nome) ?? ''), 'UTF-8');
    $padrao = '/^(\d{1,2})\s*([º°ª]|[oa](?=\s*(?:ano|s[ée]rie)\b))?\s*(ano|s[ée]rie)?\s*(?:(em|ef|e\.m\.?|e\.f\.?)\s*)?(?:-\s*)?([a-z])?$/u';
    if (!preg_match($padrao, $texto, $m)) {
        return null;
    }
    $serie = (int) $m[1];
    if ($serie < 1 || $serie > 9) {
        return null;
    }
    $ordinal = $m[2] ?? '';
    $palavra = $m[3] ?? '';
    $explicito = str_replace('.', '', $m[4] ?? '');
    $nivel = null;
    if ($explicito !== '') {
        $nivel = strtoupper($explicito);
    } elseif ($palavra === 'ano' || in_array($ordinal, ['º', '°', 'o'], true)) {
        $nivel = 'EF';
    } elseif ($palavra !== '' || in_array($ordinal, ['ª', 'a'], true)) {
        $nivel = 'EM';
    }
    $letra = ($m[5] ?? '') !== '' ? strtoupper($m[5]) : null;
    return ['serie' => $serie, 'letra' => $letra, 'nivel' => $nivel];
}

/**
 * O que a tela do fim do ano sugere para uma turma: a turma da série
 * seguinte com a mesma letra (entre as turmas ATIVAS da escola; do 9º ano,
 * a 1ª série do Ensino Médio), ou "concluiu" na última série da escola, ou
 * null quando não dá para saber.
 * É só o preenchimento inicial: a gestão confirma. Função pura.
 *
 * @param array $turma  {id_sala, nome_sala}
 * @param array $turmas [{id_sala, nome_sala}] as turmas ativas da escola
 * @return array{destino: int|string|null, motivo: string}
 */
function sugestaoDeDestino(array $turma, array $turmas): array {
    $idSala = (int) $turma['id_sala'];
    $nomes = array_column($turmas, 'nome_sala', 'id_sala');
    $nomes[$idSala] = (string) $turma['nome_sala'];
    $series = seriesDaEscola($nomes);
    $atual = $series[$idSala] ?? null;
    if ($atual === null) {
        return ['destino' => null, 'motivo' => 'Não deu para ler a série no nome da turma: escolha o destino.'];
    }
    $temEnsinoMedio = false;
    foreach ($series as $idOutra => $lida) {
        $temEnsinoMedio = $temEnsinoMedio || $lida['nivel'] === 'EM';
        if ($idOutra === $idSala || $lida['letra'] !== $atual['letra'] || !eSerieSeguinte($atual, $lida)) {
            continue;
        }
        return ['destino' => $idOutra, 'motivo' => $lida['serie'] === 1
            ? "Do 9º ano para a 1ª série do Ensino Médio: {$nomes[$idOutra]}."
            : "Próxima série: {$nomes[$idOutra]}."];
    }
    if ($atual['serie'] === 9 && $atual['nivel'] !== 'EM' && $temEnsinoMedio) {
        return ['destino' => null, 'motivo' => 'A escola tem Ensino Médio, mas não a 1ª série com a mesma letra: escolha o destino (a turma da 1ª série, ou "concluiu" para quem sai da escola).'];
    }
    if (eUltimaSerie($atual, $series)) {
        return ['destino' => 'concluiu', 'motivo' => $atual['nivel'] === 'EF'
            ? 'Último ano do Ensino Fundamental e a escola não tem Ensino Médio: os alunos concluem.'
            : 'Última série da escola: os alunos concluem.'];
    }
    if (podeConcluir($atual, $series)) {
        return ['destino' => null, 'motivo' => 'A escola não tem turma da série seguinte: escolha se os alunos concluíram (saem da escola) ou ficam na turma.'];
    }
    return ['destino' => null, 'motivo' => 'A escola não tem a turma da série seguinte com a mesma letra: escolha o destino.'];
}

// ------------------------------------------------------------------ ordem das séries

/**
 * As séries das turmas ativas da escola (id_sala => serieDaTurma, só as
 * lidas), com a etapa vista pela escola toda: muitas escolas chamam o
 * Médio de "1º ano", então, numa escola sem turma de 4º ou 5º ano e sem
 * nenhuma turma escrita como Médio ("série", "ª", "EM"), as turmas de 1ª
 * a 3ª ("1º ANO A", "3°A", "2A") são do Ensino Médio. Função pura.
 *
 * @param array<int, string> $nomesDasTurmas id_sala => nome
 * @return array<int, array{serie: int, letra: ?string, nivel: ?string}>
 */
function seriesDaEscola(array $nomesDasTurmas): array {
    $series = [];
    foreach ($nomesDasTurmas as $idSala => $nome) {
        $lida = serieDaTurma((string) $nome);
        if ($lida !== null) {
            $series[(int) $idSala] = $lida;
        }
    }
    foreach ($series as $lida) {
        if ($lida['nivel'] === 'EM' || $lida['serie'] === 4 || $lida['serie'] === 5) {
            return $series;
        }
    }
    foreach ($series as $idSala => $lida) {
        if ($lida['serie'] <= 3) {
            $series[$idSala]['nivel'] = 'EM';
        }
    }
    return $series;
}

/** Etapas compatíveis: iguais, ou uma delas não está no nome da turma ("1A"). Função pura. */
function etapasCompativeis(?string $a, ?string $b): bool {
    return $a === null || $b === null || $a === $b;
}

/**
 * $destino é a série seguinte à $origem: a série + 1 na mesma etapa, ou,
 * do 9º ano, a 1ª série do Ensino Médio (nunca o 1º ano do Fundamental).
 * Use as séries de seriesDaEscola. Função pura.
 */
function eSerieSeguinte(array $origem, array $destino): bool {
    if ($destino['serie'] === $origem['serie'] + 1 && etapasCompativeis($origem['nivel'], $destino['nivel'])) {
        return true;
    }
    return $origem['serie'] === 9 && $origem['nivel'] !== 'EM' && $destino['serie'] === 1 && $destino['nivel'] === 'EM';
}

/** A mesma série (de qualquer letra). Função pura. */
function eMesmaSerie(array $a, array $b): bool {
    return $a['serie'] === $b['serie'] && etapasCompativeis($a['nivel'], $b['nivel']);
}

/**
 * A última série pelo nome, de onde a tela sugere concluir: o 9º ano no
 * Fundamental; a 3ª série no Médio (ou a maior que a escola tiver, como a
 * 4ª dos cursos técnicos); sem a etapa no nome, a maior série entre as
 * turmas da escola. Função pura.
 *
 * @param array[] $series seriesDaEscola
 */
function eUltimaSerie(array $atual, array $series): bool {
    if ($atual['nivel'] === 'EF') {
        return $atual['serie'] === 9;
    }
    $maior = $atual['nivel'] === 'EM' ? 3 : 0;
    foreach ($series as $outra) {
        if ($atual['nivel'] === null || $outra['nivel'] === 'EM') {
            $maior = max($maior, $outra['serie']);
        }
    }
    return $atual['serie'] >= $maior;
}

/**
 * Pode marcar "concluiu": na última série (eUltimaSerie) ou quando a
 * escola não tem nenhuma série depois desta (a escola que vai só até o 5º
 * ano). Função pura.
 *
 * @param array[] $series seriesDaEscola
 */
function podeConcluir(array $atual, array $series): bool {
    if (eUltimaSerie($atual, $series)) {
        return true;
    }
    foreach ($series as $outra) {
        if (eSerieSeguinte($atual, $outra) || ($outra['serie'] > $atual['serie'] && etapasCompativeis($atual['nivel'], $outra['nivel']))) {
            return false;
        }
    }
    return true;
}

/** "2º ano", "1ª série" (sem a etapa no nome, "2ª série"); do 9º ano, a seguinte é a "1ª série do Ensino Médio". Função pura. */
function nomeDaSerie(array $serie, bool $seguinte = false): string {
    if ($seguinte && $serie['serie'] === 9 && $serie['nivel'] !== 'EM') {
        return '1ª série do Ensino Médio';
    }
    $numero = $serie['serie'] + ($seguinte ? 1 : 0);
    return $serie['nivel'] === 'EF' ? "{$numero}º ano" : "{$numero}ª série";
}

/**
 * Confere um destino do fim do ano pela ordem das séries. Só vale quando
 * dá para ler a série da turma de origem; turma de destino sem série no
 * nome ("Sala Azul") é aceita - a gestão confere.
 *   - Passou de ano: só uma turma da série seguinte. Ficar na turma
 *     ("manter", que fecha a matrícula sem resultado e abre outra na mesma
 *     turma) só quando a escola não tem a série seguinte: a turma continua
 *     e pode ser renomeada para o ano novo.
 *   - Repetiu: a mesma série, em qualquer turma dela, ou fica na turma.
 *   - "concluiu": só da última série (podeConcluir). Transferido e
 *     "deixou a escola" valem de qualquer série.
 * Mandar para a própria turma é o mesmo que "manter". Devolve a mensagem
 * para a gestão, ou null quando vale. Função pura.
 *
 * @param int|string $destino 'manter' | uma saída da escola | id_sala
 * @param array<int, string> $nomesDasTurmas id_sala => nome das turmas ativas da escola
 * @param ?string $nomeDoAluno null: é a escolha da turma toda
 */
function erroNaOrdemDasSeries(int $idOrigem, $destino, bool $repetiu, array $nomesDasTurmas, ?string $nomeDoAluno = null): ?string {
    $series = seriesDaEscola($nomesDasTurmas);
    $origem = $series[$idOrigem] ?? null;
    if ($origem === null || $destino === 'transferido' || $destino === 'abandonou') {
        return null;
    }
    if ($destino === $idOrigem) {
        $destino = 'manter';
    }
    $nomeOrigem = (string) $nomesDasTurmas[$idOrigem];
    $turma = $nomeDoAluno === null ? "Os alunos da turma $nomeOrigem" : "$nomeDoAluno ($nomeOrigem)";
    [$passou, $podem, $estao] = $nomeDoAluno === null ? ['passaram', 'podem', 'estão'] : ['passou', 'pode', 'está'];

    if ($destino === 'concluiu') {
        return podeConcluir($origem, $series) ? null
            : "$turma não $estao na última série: só conclui quem termina o 9º ano, a 3ª série do Ensino Médio ou a última série da escola.";
    }
    if ($repetiu) {
        if ($destino === 'manter' || !isset($series[$destino]) || eMesmaSerie($origem, $series[$destino])) {
            return null;
        }
        return "$turma repetiu o ano: fica na mesma série (" . nomeDaSerie($origem) . "), em qualquer turma dela, não na turma {$nomesDasTurmas[$destino]}.";
    }
    $seguinte = nomeDaSerie($origem, true);
    if ($destino === 'manter') {
        foreach ($series as $lida) {
            if (eSerieSeguinte($origem, $lida)) {
                return "$turma $passou de ano e não $podem ficar na mesma série: escolha uma turma da série seguinte ($seguinte)."
                    . ($nomeDoAluno === null ? ' Quem repetiu, marque "Repetiu o ano" na lista da turma.' : ' Se repetiu, marque "Repetiu o ano".');
            }
        }
        return null;
    }
    if (!isset($series[$destino]) || eSerieSeguinte($origem, $series[$destino])) {
        return null;
    }
    return "$turma $passou de ano: só $podem ir para uma turma da série seguinte ($seguinte), não para a turma {$nomesDasTurmas[$destino]}.";
}

// ------------------------------------------------------------------ plano do encerramento

/** Destinos aceitos para uma turma ou um aluno: 'manter', uma saída da escola ou o id de uma turma. */
function destinoValido($destino, array $idsTurmas): bool {
    if ($destino === 'manter' || in_array($destino, SAIDAS_DA_ESCOLA, true)) {
        return true;
    }
    return is_int($destino) && in_array($destino, $idsTurmas, true);
}

/**
 * O que acontece com cada aluno ativo, a partir das escolhas por turma e
 * das exceções por aluno. Uma exceção pode dizer o resultado do ano:
 * "reprovado" (repetiu: fica na turma ou vai para a que a gestão escolher).
 * Com $nomesDasTurmas, os destinos escolhidos seguem a ordem das séries
 * (erroNaOrdemDasSeries); a escolha da turma só é conferida quando algum
 * aluno dela segue a turma. Turma fora da lista fica como está (nada a
 * conferir: ninguém muda de série). Função pura.
 *
 * @param array<int, int[]> $alunosPorTurma id_sala => ids dos alunos ATIVOS
 * @param array $turmas    [{id_sala: int, destino: 'manter'|'concluiu'|'transferido'|'abandonou'|int}]
 * @param array $excecoes  [{id_aluno: int, destino: ..., resultado?: 'aprovado'|'reprovado'}]
 * @param int[] $idsDestino turmas que podem receber alunos (as ativas da escola)
 * @param ?array<int, string> $nomesDasTurmas id_sala => nome das turmas ativas (null: sem conferir as séries)
 * @param array<int, string> $nomesDosAlunos id_aluno => nome, para as mensagens
 * @return array{0: ?array{mover: array<int,int>, sair: array<int,string>, reprovados: int[]}, 1: ?string} [plano, erro]
 */
function planoDoEncerramento(
    array $alunosPorTurma, array $turmas, array $excecoes, ?array $idsDestino = null, ?array $nomesDasTurmas = null, array $nomesDosAlunos = []
): array {
    $idsTurmas = array_map('intval', array_keys($alunosPorTurma));
    $idsDestino = $idsDestino === null ? $idsTurmas : array_map('intval', $idsDestino);
    $turmaDoAluno = [];
    foreach ($alunosPorTurma as $idSala => $alunos) {
        foreach ($alunos as $idAluno) {
            $turmaDoAluno[(int) $idAluno] = (int) $idSala;
        }
    }

    $destinoDaTurma = [];
    foreach ($turmas as $turma) {
        $idSala = $turma['id_sala'] ?? null;
        $destino = $turma['destino'] ?? null;
        if (!is_int($idSala) || !in_array($idSala, $idsTurmas, true)) {
            return [null, "Turma inválida na lista."];
        }
        if (!destinoValido($destino, $idsDestino)) {
            return [null, "Destino inválido para uma das turmas."];
        }
        $destinoDaTurma[$idSala] = $destino;
    }
    $destinos = [];
    foreach ($destinoDaTurma as $idSala => $destino) {
        foreach ($alunosPorTurma[$idSala] as $idAluno) {
            $destinos[(int) $idAluno] = $destino;
        }
    }
    $reprovados = [];
    $comExcecao = [];
    foreach ($excecoes as $excecao) {
        $idAluno = $excecao['id_aluno'] ?? null;
        $destino = $excecao['destino'] ?? null;
        $resultado = $excecao['resultado'] ?? null;
        if (!is_int($idAluno) || !isset($turmaDoAluno[$idAluno])) {
            return [null, "Aluno inválido nas exceções."];
        }
        if (!destinoValido($destino, $idsDestino)) {
            return [null, "Destino inválido para um dos alunos."];
        }
        if ($resultado !== null && !in_array($resultado, ['aprovado', 'reprovado'], true)) {
            return [null, "Resultado inválido para um dos alunos: use aprovado ou reprovado."];
        }
        if ($resultado === 'reprovado' && in_array($destino, SAIDAS_DA_ESCOLA, true)) {
            return [null, "Quem sai da escola não tem \"repetiu o ano\": escolha a turma dele no ano que vem."];
        }
        $destinos[$idAluno] = $destino;
        $comExcecao[$idAluno] = [$destino, $resultado === 'reprovado'];
        if ($resultado === 'reprovado') {
            $reprovados[] = $idAluno;
        }
    }

    if ($nomesDasTurmas !== null) {
        foreach ($destinoDaTurma as $idSala => $destino) {
            $seguem = array_filter($alunosPorTurma[$idSala], fn($idAluno) => !isset($comExcecao[(int) $idAluno]));
            $erro = empty($seguem) ? null : erroNaOrdemDasSeries($idSala, $destino, false, $nomesDasTurmas);
            if ($erro !== null) {
                return [null, $erro];
            }
        }
        foreach ($comExcecao as $idAluno => [$destino, $repetiu]) {
            $nome = $nomesDosAlunos[$idAluno] ?? 'Um dos alunos';
            $erro = erroNaOrdemDasSeries($turmaDoAluno[$idAluno], $destino, $repetiu, $nomesDasTurmas, $nome);
            if ($erro !== null) {
                return [null, $erro];
            }
        }
    }

    $plano = ['mover' => [], 'sair' => [], 'reprovados' => []];
    foreach ($destinos as $idAluno => $destino) {
        if (in_array($idAluno, $reprovados, true)) {
            $plano['reprovados'][] = $idAluno;
        }
        if ($destino === 'manter' || $destino === $turmaDoAluno[$idAluno]) {
            continue;
        }
        if (is_int($destino)) {
            $plano['mover'][$idAluno] = $destino;
        } else {
            $plano['sair'][$idAluno] = $destino;
        }
    }
    if (empty($plano['mover']) && empty($plano['sair']) && empty($plano['reprovados'])) {
        return [null, "Nada para mudar: todas as turmas ficaram como estão."];
    }
    ksort($plano['mover']);
    ksort($plano['sair']);
    sort($plano['reprovados']);
    return [$plano, null];
}

/**
 * Turmas ATIVAS da escola com os alunos ativos de cada uma (para a tela e
 * para o plano): [id_sala => ['id_sala', 'nome_sala', 'periodo_sala', 'alunos' => [{id_aluno, nome_aluno}]]].
 *
 * Com $anoNovo, deixa de fora quem já está no ano novo (matrícula aberta
 * com ano_letivo >= $anoNovo): quem entrou em janeiro ou fevereiro, antes
 * de a gestão encerrar o ano anterior, não tem esse ano para encerrar.
 */
function turmasComAlunosAtivos(PDO $conexao, int $idEscola, ?int $anoNovo = null): array {
    $stmt = $conexao->prepare("
        SELECT s.id_sala, s.nome_sala, s.periodo_sala, a.id_aluno, a.nome_aluno
        FROM tb_sala s
        LEFT JOIN tb_aluno a ON a.id_sala = s.id_sala AND a.situacao_aluno = 'ativo'
            AND (?::int IS NULL OR NOT EXISTS (
                SELECT 1 FROM tb_matricula m WHERE m.id_aluno = a.id_aluno AND m.fim IS NULL AND m.ano_letivo >= ?::int))
        WHERE s.id_escola = ? AND s.situacao_sala = 'ativa'
        ORDER BY s.nome_sala, s.id_sala, a.nome_aluno, a.id_aluno
    ");
    $stmt->execute([$anoNovo, $anoNovo, $idEscola]);
    $turmas = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $idSala = (int) $linha['id_sala'];
        $turmas[$idSala] ??= ['id_sala' => $idSala, 'nome_sala' => $linha['nome_sala'], 'periodo_sala' => $linha['periodo_sala'], 'alunos' => []];
        if ($linha['id_aluno'] !== null) {
            $turmas[$idSala]['alunos'][] = ['id_aluno' => (int) $linha['id_aluno'], 'nome_aluno' => $linha['nome_aluno']];
        }
    }
    return $turmas;
}

// ------------------------------------------------------------------ matrículas

/** Abre a matrícula do aluno na turma, a partir de hoje (no calendário da escola). */
function abrirMatricula(PDO $conexao, int $idAluno, int $idSala, int $anoLetivo, ?int $idCoordenacao): void {
    $stmt = $conexao->prepare("
        INSERT INTO tb_matricula (id_aluno, id_sala, ano_letivo, inicio, registrado_por) VALUES (?, ?, ?, ?::date, ?)
    ");
    $stmt->execute([$idAluno, $idSala, $anoLetivo, hojeNaEscola(), $idCoordenacao]);
}

/**
 * Fecha a matrícula aberta do aluno hoje, com o resultado (null: o ano
 * terminou sem resultado informado). Devolve o ano letivo dela (null: o
 * aluno não tinha matrícula aberta).
 */
function fecharMatricula(PDO $conexao, int $idAluno, ?string $resultado): ?int {
    $stmt = $conexao->prepare("
        UPDATE tb_matricula SET fim = GREATEST(inicio, ?::date), resultado = ?
        WHERE id_aluno = ? AND fim IS NULL
        RETURNING ano_letivo
    ");
    $stmt->execute([hojeNaEscola(), $resultado, $idAluno]);
    $ano = $stmt->fetchColumn();
    return $ano === false ? null : (int) $ano;
}

// ------------------------------------------------------------------ cadastro feito por engano

const ROTULOS_DO_HISTORICO = [
    'atrasos' => ['entrada atrasada', 'entradas atrasadas'],
    'saidas' => ['saída antecipada', 'saídas antecipadas'],
    'presencas' => ['presença', 'presenças'],
    'notificacoes' => ['aviso aos responsáveis', 'avisos aos responsáveis'],
    'acompanhamentos' => ['acompanhamento', 'acompanhamentos'],
    'faltas' => ['falta antiga', 'faltas antigas'],
    'ocorrencias' => ['ocorrência enviada pelo app', 'ocorrências enviadas pelo app'],
    'checkins' => ['check-in biométrico', 'check-ins biométricos'],
    'biometria' => ['dado de biometria', 'dados de biometria'],
    'alertas' => ['alerta', 'alertas'],
    'dispositivos' => ['celular vinculado', 'celulares vinculados'],
];

/**
 * Tudo o que o sistema guardou sobre o aluno além do cadastro, por tipo.
 * Qualquer número acima de zero impede excluir o cadastro.
 *
 * @return array<string, int> chaves de ROTULOS_DO_HISTORICO
 */
function historicoDoAluno(PDO $conexao, int $idAluno): array {
    $stmt = $conexao->prepare("
        WITH a AS (SELECT ?::int AS id)
        SELECT
            (SELECT COUNT(*) FROM tb_atraso WHERE id_aluno = (SELECT id FROM a)) AS atrasos,
            (SELECT COUNT(*) FROM tb_saida_antecipada WHERE id_aluno = (SELECT id FROM a)) AS saidas,
            (SELECT COUNT(*) FROM tb_presenca WHERE id_aluno = (SELECT id FROM a)) AS presencas,
            (SELECT COUNT(*) FROM tb_notificacao WHERE id_aluno = (SELECT id FROM a)) AS notificacoes,
            (SELECT COUNT(*) FROM tb_acompanhamento WHERE id_aluno = (SELECT id FROM a)) AS acompanhamentos,
            (SELECT COUNT(*) FROM tb_falta WHERE id_aluno = (SELECT id FROM a)) AS faltas,
            (SELECT COUNT(*) FROM tb_ocorrencia_pendente WHERE id_aluno = (SELECT id FROM a)) AS ocorrencias,
            (SELECT COUNT(*) FROM tb_checkin_biometrico WHERE id_aluno = (SELECT id FROM a))
              + (SELECT COUNT(*) FROM tb_identificacao_biometrica WHERE id_aluno = (SELECT id FROM a)) AS checkins,
            (SELECT COUNT(*) FROM tb_biometria_facial WHERE id_aluno = (SELECT id FROM a))
              + (SELECT COUNT(*) FROM tb_biometria_digital WHERE id_aluno = (SELECT id FROM a))
              + (SELECT COUNT(*) FROM tb_consentimento_biometria WHERE id_aluno = (SELECT id FROM a))
              + (SELECT COUNT(*) FROM tb_verificacao_facial WHERE id_aluno = (SELECT id FROM a)) AS biometria,
            (SELECT COUNT(*) FROM tb_aviso_limite WHERE id_aluno = (SELECT id FROM a))
              + (SELECT COUNT(*) FROM tb_alerta_nivel WHERE id_aluno = (SELECT id FROM a))
              + (SELECT COUNT(*) FROM tb_alerta_encerrado WHERE id_aluno = (SELECT id FROM a)) AS alertas,
            (SELECT COUNT(*) FROM tb_dispositivo_aluno WHERE id_aluno = (SELECT id FROM a)) AS dispositivos
    ");
    $stmt->execute([$idAluno]);
    return array_map('intval', $stmt->fetch(PDO::FETCH_ASSOC));
}

/** "3 entradas atrasadas, 1 saída antecipada e 2 alertas" - só o que tem. Função pura. */
function resumoDoHistorico(array $historico): string {
    $partes = [];
    foreach (ROTULOS_DO_HISTORICO as $chave => [$um, $varios]) {
        $quantos = (int) ($historico[$chave] ?? 0);
        if ($quantos > 0) {
            $partes[] = $quantos . ' ' . ($quantos === 1 ? $um : $varios);
        }
    }
    if (count($partes) <= 1) {
        return $partes[0] ?? 'nada';
    }
    $ultima = array_pop($partes);
    return implode(', ', $partes) . ' e ' . $ultima;
}

/**
 * Apaga a biometria (rosto e digitais) dos alunos que saíram. O
 * consentimento fica registrado como histórico do que a família autorizou.
 */
function apagarBiometriaDe(PDO $conexao, array $idsAlunos): int {
    if (empty($idsAlunos)) {
        return 0;
    }
    $lista = '{' . implode(',', array_map('intval', $idsAlunos)) . '}';
    $apagadas = 0;
    foreach (['tb_biometria_facial', 'tb_biometria_digital'] as $tabela) {
        $stmt = $conexao->prepare("DELETE FROM $tabela WHERE id_aluno = ANY(?::int[])");
        $stmt->execute([$lista]);
        $apagadas += $stmt->rowCount();
    }
    return $apagadas;
}

/**
 * Aplica o plano numa transação só. Para cada aluno ativo da escola:
 *   - sai da escola: situação, matrícula fechada com a saída como
 *     resultado e a biometria apagada;
 *   - continua (mudou de turma ou ficou): a matrícula do ano fecha com
 *     "aprovado" (mudou de turma), "reprovado" (exceção) ou sem resultado
 *     (ficou na turma), e outra abre no ano novo, na turma de destino.
 * Todos os movimentos partem da turma de ANTES (1º A -> 2º A e 2º A ->
 * 3º A ao mesmo tempo não empurram ninguém duas vezes). Com
 * $encerrarVazias, as turmas que TINHAM alunos e ficaram sem nenhum são
 * encerradas (as que já estavam vazias, como as criadas para o ano novo,
 * ficam como estão). Por fim, grava o ano encerrado (anoNovo - 1). Quem
 * já tem a matrícula aberta no ano novo fica como está.
 *
 * A escola fica travada durante a gravação e o ano é conferido de novo
 * lá dentro: se outra requisição já encerrou o mesmo ano, nada muda e sai
 * AnoLetivoJaEncerrado (os alunos não sobem duas séries).
 *
 * @param array<int, int[]> $alunosPorTurma id_sala => ids dos alunos ativos (antes)
 * @return array{movidos: int, sairam: int, reprovados: int, biometrias_apagadas: int, turmas_encerradas: int}
 */
function aplicarEncerramento(
    PDO $conexao, int $idEscola, array $plano, array $alunosPorTurma, int $anoNovo, int $idCoordenacao, bool $encerrarVazias
): array {
    $conexao->beginTransaction();
    try {
        $conexao->prepare("SELECT pg_advisory_xact_lock(?, ?)")->execute([TRAVA_ANO_LETIVO, $idEscola]);
        $jaEncerrado = anoLetivoEncerrado($conexao, $idEscola);
        if ($jaEncerrado !== null && $jaEncerrado >= $anoNovo - 1) {
            $conexao->rollBack();
            throw new AnoLetivoJaEncerrado($jaEncerrado);
        }
        // Quem já está no ano novo (matrícula aberta nele) não tem o ano anterior para encerrar.
        $noAnoNovo = $conexao->prepare("SELECT id_aluno FROM tb_matricula WHERE fim IS NULL AND ano_letivo >= ? AND id_aluno = ANY(?::int[])");
        $noAnoNovo->execute([$anoNovo, '{' . implode(',', array_map('intval', array_merge(...array_values($alunosPorTurma)))) . '}']);
        $jaNoAnoNovo = array_flip(array_map('intval', $noAnoNovo->fetchAll(PDO::FETCH_COLUMN)));
        $mover = $conexao->prepare("UPDATE tb_aluno SET id_sala = ? WHERE id_aluno = ? AND situacao_aluno = 'ativo'");
        $sair = $conexao->prepare("UPDATE tb_aluno SET situacao_aluno = ?, saiu_em = NOW() WHERE id_aluno = ? AND situacao_aluno = 'ativo'");
        $movidos = 0;
        $sairam = [];
        foreach ($alunosPorTurma as $idSala => $alunos) {
            foreach ($alunos as $idAluno) {
                $idAluno = (int) $idAluno;
                if (isset($jaNoAnoNovo[$idAluno])) {
                    continue;
                }
                if (isset($plano['sair'][$idAluno])) {
                    $sair->execute([$plano['sair'][$idAluno], $idAluno]);
                    if ($sair->rowCount() > 0) {
                        fecharMatricula($conexao, $idAluno, $plano['sair'][$idAluno]);
                        $sairam[] = $idAluno;
                    }
                    continue;
                }
                $destino = $plano['mover'][$idAluno] ?? (int) $idSala;
                if ($destino !== (int) $idSala) {
                    $mover->execute([$destino, $idAluno]);
                    $movidos += $mover->rowCount();
                }
                $resultado = in_array($idAluno, $plano['reprovados'], true)
                    ? 'reprovado'
                    : ($destino !== (int) $idSala ? 'aprovado' : null);
                fecharMatricula($conexao, $idAluno, $resultado);
                abrirMatricula($conexao, $idAluno, $destino, $anoNovo, $idCoordenacao);
            }
        }
        $biometrias = apagarBiometriaDe($conexao, $sairam);

        $encerradas = 0;
        $tinhamAlunos = array_keys(array_filter($alunosPorTurma, fn($alunos) => count($alunos) > 0));
        if ($encerrarVazias && !empty($tinhamAlunos)) {
            $encerrar = $conexao->prepare("
                UPDATE tb_sala s SET situacao_sala = 'encerrada', encerrada_em = NOW(), encerrada_por = ?
                WHERE s.id_escola = ? AND s.situacao_sala = 'ativa' AND s.id_sala = ANY(?::int[])
                  AND NOT EXISTS (SELECT 1 FROM tb_aluno a WHERE a.id_sala = s.id_sala AND a.situacao_aluno = 'ativo')
            ");
            $encerrar->execute([$idCoordenacao, $idEscola, '{' . implode(',', array_map('intval', $tinhamAlunos)) . '}']);
            $encerradas = $encerrar->rowCount();
        }

        $conexao->prepare("
            INSERT INTO tb_configuracao_escola (id_escola, ano_letivo_encerrado) VALUES (?, ?)
            ON CONFLICT (id_escola) DO UPDATE SET ano_letivo_encerrado = EXCLUDED.ano_letivo_encerrado
        ")->execute([$idEscola, $anoNovo - 1]);
        $conexao->commit();
    } catch (PDOException $erro) {
        if ($conexao->inTransaction()) {
            $conexao->rollBack();
        }
        throw $erro;
    }
    return [
        'movidos' => $movidos,
        'sairam' => count($sairam),
        'reprovados' => count($plano['reprovados']),
        'biometrias_apagadas' => $biometrias,
        'turmas_encerradas' => $encerradas,
    ];
}
