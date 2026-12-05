<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/anoLetivo.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Tela "Encerrar ano letivo" (só a gestão): as turmas ATIVAS da escola com
 * os alunos ativos de cada uma, a sugestão de destino de cada turma (a
 * próxima série com a mesma letra, ou "concluiu" na última - só o
 * preenchimento inicial, a gestão confirma) e em que ano a escola está.
 *
 *   {} -> { turmas: [{ id_sala, nome_sala, periodo_sala, alunos: [{ id_aluno, nome_aluno }],
 *                      sugestao: { destino: id_sala | "concluiu" | null, motivo } }],
 *           ex_alunos, encerradas, ano_atual, ano_letivo_encerrado, ano_a_encerrar, ano_novo, lembrete }
 *
 * ano_a_encerrar/ano_novo: o ano que o encerramento fecha e o que abre (em
 * janeiro e fevereiro, sempre o anterior); com ano_letivo_encerrado >=
 * ano_a_encerrar, ele já foi encerrado. Quem já está no ano novo (entrou
 * depois da virada) não aparece. lembrete: está na hora de encerrar
 * (dezembro, ou janeiro e fevereiro com o ano anterior aberto).
 *
 * A tela só oferece os destinos que seguem a ordem das séries: o site
 * repete a regra de erroNaOrdemDasSeries (lib/anoLetivo.ts), e
 * escola/encerrarAnoLetivo.php confere de novo.
 */
$idCoordenacao = autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = $conta['id_escola'];

$agora = agoraNaEscola();
$anoAEncerrar = anoParaEncerrar($agora);
try {
    $turmas = array_values(turmasComAlunosAtivos($conexao, $idEscola, $anoAEncerrar + 1));
    $stmt = $conexao->prepare("
        SELECT COUNT(*) FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala
        WHERE s.id_escola = ? AND a.situacao_aluno <> 'ativo'
    ");
    $stmt->execute([$idEscola]);
    $exAlunos = (int) $stmt->fetchColumn();
    $stmt = $conexao->prepare("SELECT COUNT(*) FROM tb_sala WHERE id_escola = ? AND situacao_sala = 'encerrada'");
    $stmt->execute([$idEscola]);
    $encerradas = (int) $stmt->fetchColumn();
    $anoEncerrado = anoLetivoEncerrado($conexao, $idEscola);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar as turmas.", 500, $erro);
}

$turmas = array_map(fn($turma) => $turma + ['sugestao' => sugestaoDeDestino($turma, $turmas)], $turmas);
$temAlunos = array_sum(array_map(fn($turma) => count($turma['alunos']), $turmas)) > 0;
enviarSucesso("Turmas carregadas.", [
    "turmas" => $turmas,
    "ex_alunos" => $exAlunos,
    "encerradas" => $encerradas,
    "ano_atual" => (int) $agora->format('Y'),
    "ano_letivo_encerrado" => $anoEncerrado,
    "ano_a_encerrar" => $anoAEncerrar,
    "ano_novo" => $anoAEncerrar + 1,
    "lembrete" => lembreteDoAnoLetivo($anoEncerrado, $temAlunos, $agora) !== null,
]);
