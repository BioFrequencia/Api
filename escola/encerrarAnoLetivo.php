<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/anoLetivo.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A gestão encerra o ano letivo (ver helpers/anoLetivo.php).
 *
 *   {
 *     ano_novo?: 2027,             (só o seguinte ao ano a encerrar, ver escola/anoLetivo.php; é o padrão)
 *     turmas:   [{ id_sala, destino: "manter" | "concluiu" | "transferido" | "abandonou" | id_sala }],
 *     excecoes: [{ id_aluno, destino: ..., resultado?: "aprovado" | "reprovado" }]   (opcional)
 *     encerrar_turmas_vazias?: false   (true: encerra as turmas que tinham alunos e ficaram sem nenhum)
 *   }
 *   -> { movidos, sairam, reprovados, biometrias_apagadas, turmas_encerradas, ano_novo }
 *
 * Os destinos são turmas ATIVAS da escola e seguem a ordem das séries
 * (422 com a turma ou o aluno): quem passou vai para a série seguinte,
 * quem repetiu fica na mesma série e só conclui quem está na última - ver
 * erroNaOrdemDasSeries. Turma com nome sem série ("Sala Azul") vale para
 * qualquer destino. Turma fora da lista fica como está.
 *
 * Quem sai não é apagado: some das listas e do app, com o histórico
 * guardado; a biometria dele é apagada. Quem continua ganha a matrícula do ano novo. O mesmo ano não
 * pode ser encerrado duas vezes (409). Quem já está no ano novo (entrou
 * em janeiro ou fevereiro, antes do encerramento) fica de fora. Dá para trazer alguém de volta na
 * ficha do aluno (user/situacaoAluno.php).
 *
 * encerrar_turmas_vazias é false por padrão: a turma da série inicial
 * (6º A, 1ª série A) fica vazia depois de promover todo mundo, mas recebe
 * os alunos novos do ano que vem.
 */
$idCoordenacao = autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$turmasPedidas = is_array($dados['turmas'] ?? null) ? $dados['turmas'] : null;
$excecoes = is_array($dados['excecoes'] ?? []) ? ($dados['excecoes'] ?? []) : null;
if ($turmasPedidas === null || $excecoes === null) {
    enviarErro("Informe o que acontece com cada turma.", 400);
}
$encerrarVazias = ($dados['encerrar_turmas_vazias'] ?? false) === true;

$anoEsperado = anoParaEncerrar(agoraNaEscola()) + 1;
$anoNovo = $dados['ano_novo'] ?? $anoEsperado;
if ($anoNovo !== $anoEsperado) {
    enviarErro("Ano letivo novo inválido: agora o encerramento fecha " . ($anoEsperado - 1) . " e abre $anoEsperado.", 422);
}

try {
    $anoEncerrado = anoLetivoEncerrado($conexao, $idEscola);
    if ($anoEncerrado !== null && $anoEncerrado >= $anoNovo - 1) {
        enviarErro("O ano letivo de " . ($anoNovo - 1) . " já foi encerrado. Para corrigir um aluno, use a ficha dele.", 409);
    }
    $turmas = turmasComAlunosAtivos($conexao, $idEscola, $anoNovo);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar as turmas.", 500, $erro);
}

$alunosPorTurma = array_map(fn($turma) => array_column($turma['alunos'], 'id_aluno'), $turmas);
$nomesDasTurmas = array_map(fn($turma) => $turma['nome_sala'], $turmas);
$nomesDosAlunos = array_column(array_merge([], ...array_values(array_column($turmas, 'alunos'))), 'nome_aluno', 'id_aluno');
[$plano, $erro] = planoDoEncerramento($alunosPorTurma, $turmasPedidas, $excecoes, null, $nomesDasTurmas, $nomesDosAlunos);
if ($erro !== null) {
    enviarErro($erro, 422);
}

try {
    $resultado = aplicarEncerramento($conexao, $idEscola, $plano, $alunosPorTurma, $anoNovo, (int) $idCoordenacao, $encerrarVazias);
} catch (AnoLetivoJaEncerrado $ja) {
    enviarErro("O ano letivo de {$ja->anoEncerrado} já foi encerrado. Para corrigir um aluno, use a ficha dele.", 409);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao encerrar o ano letivo. Nada foi alterado.", 500, $erro);
}
$partes = [];
if ($resultado['movidos'] > 0) {
    $partes[] = $resultado['movidos'] . ($resultado['movidos'] === 1 ? ' aluno mudou de turma' : ' alunos mudaram de turma');
}
if ($resultado['reprovados'] > 0) {
    $partes[] = $resultado['reprovados'] . ($resultado['reprovados'] === 1 ? ' repetiu o ano' : ' repetiram o ano');
}
if ($resultado['sairam'] > 0) {
    $partes[] = $resultado['sairam'] . ($resultado['sairam'] === 1 ? ' saiu da escola' : ' saíram da escola');
}
if ($resultado['turmas_encerradas'] > 0) {
    $partes[] = $resultado['turmas_encerradas'] . ($resultado['turmas_encerradas'] === 1 ? ' turma encerrada' : ' turmas encerradas');
}
$ultima = array_pop($partes);
$resumo = empty($partes) ? $ultima : implode(', ', $partes) . ' e ' . $ultima;
enviarSucesso("Ano letivo de " . ($anoNovo - 1) . " encerrado: $resumo.", $resultado + ['ano_novo' => $anoNovo]);
