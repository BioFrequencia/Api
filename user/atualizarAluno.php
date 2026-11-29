<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/anoLetivo.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Corrige o cadastro de um aluno ATIVO da escola (qualquer conta da escola):
 *
 *   { id_aluno, nome_aluno?, id_sala?, dta_nasc_aluno?: "AAAA-MM-DD" | null,
 *     genero_aluno?: "Feminino" | "Masculino" | "Indefinido" }
 *   -> { id_aluno, nome_aluno, id_sala, nome_sala, dta_nasc_aluno, genero_aluno }
 *
 * Só os campos enviados mudam; o nome fica em maiúsculas. Trocar a turma é
 * um remanejamento: a matrícula na turma de antes fecha hoje
 * ("remanejado") e outra abre na nova, no mesmo ano letivo. Os registros
 * antigos continuam com a turma em que aconteceram. Quem saiu da escola
 * precisa voltar antes (409): a ficha dele é histórico.
 */
$idCoordenacao = autenticar();
$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true);
if (!is_array($dados)) {
    enviarErro("Envie os dados do aluno em JSON.", 400);
}
$idAluno = $dados['id_aluno'] ?? null;
if (!inteiroValido($idAluno)) {
    enviarErro("Aluno inválido.", 400);
}
$idAluno = (int) $idAluno;
exigirAlunoDaEscola($conexao, $idAluno, $idEscola);

try {
    $stmt = $conexao->prepare("
        SELECT id_aluno, nome_aluno, id_sala, dta_nasc_aluno::text AS dta_nasc_aluno, genero_aluno, situacao_aluno
        FROM tb_aluno WHERE id_aluno = ?
    ");
    $stmt->execute([$idAluno]);
    $atual = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar o aluno.", 500, $erro);
}
if ($atual['situacao_aluno'] !== 'ativo') {
    enviarErro("Este aluno saiu da escola: traga o aluno de volta antes de editar o cadastro.", 409);
}

$novo = [
    'nome_aluno' => $atual['nome_aluno'],
    'id_sala' => (int) $atual['id_sala'],
    'dta_nasc_aluno' => $atual['dta_nasc_aluno'],
    'genero_aluno' => $atual['genero_aluno'],
];
if (array_key_exists('nome_aluno', $dados)) {
    if (!campoPreenchido($dados['nome_aluno'])) {
        enviarErro("Informe o nome do aluno.", 422);
    }
    $novo['nome_aluno'] = nomeDeAlunoPadronizado($dados['nome_aluno']);
    if (mb_strlen($novo['nome_aluno']) > 150) {
        enviarErro("O nome do aluno pode ter até 150 caracteres.", 422);
    }
}
if (array_key_exists('dta_nasc_aluno', $dados)) {
    $data = $dados['dta_nasc_aluno'];
    if ($data !== null && (!is_string($data) || !dataNascimentoValida($data))) {
        enviarErro("Informe uma data de nascimento válida (não pode ser futura nem implausível).", 422);
    }
    $novo['dta_nasc_aluno'] = $data;
}
if (array_key_exists('genero_aluno', $dados)) {
    if (!in_array($dados['genero_aluno'], ['Feminino', 'Masculino', 'Indefinido'], true)) {
        enviarErro("Informe um gênero válido.", 422);
    }
    $novo['genero_aluno'] = $dados['genero_aluno'];
}
$turma = null;
if (array_key_exists('id_sala', $dados)) {
    if (!inteiroValido($dados['id_sala'])) {
        enviarErro("Selecione uma turma válida.", 422);
    }
    if ((int) $dados['id_sala'] !== $novo['id_sala']) {
        $turma = exigirTurmaAtivaDaEscola($conexao, (int) $dados['id_sala'], $idEscola);
        $novo['id_sala'] = $turma['id_sala'];
    }
}

try {
    $conexao->beginTransaction();
    $conexao->prepare("
        UPDATE tb_aluno SET nome_aluno = ?, id_sala = ?, dta_nasc_aluno = ?, genero_aluno = ? WHERE id_aluno = ?
    ")->execute([$novo['nome_aluno'], $novo['id_sala'], $novo['dta_nasc_aluno'], $novo['genero_aluno'], $idAluno]);
    if ($turma !== null) {
        $ano = fecharMatricula($conexao, $idAluno, 'remanejado')
            ?? anoLetivoVigente(anoLetivoEncerrado($conexao, $idEscola), agoraNaEscola());
        abrirMatricula($conexao, $idAluno, $turma['id_sala'], $ano, (int) $idCoordenacao);
    }
    $conexao->commit();

    $stmt = $conexao->prepare("SELECT nome_sala FROM tb_sala WHERE id_sala = ?");
    $stmt->execute([$novo['id_sala']]);
    $nomeSala = $stmt->fetchColumn();
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao salvar o cadastro do aluno.", 500, $erro);
}
enviarSucesso($turma !== null ? "Cadastro salvo. O aluno agora é da turma {$nomeSala}." : "Cadastro salvo.", [
    'id_aluno' => $idAluno,
    'nome_aluno' => $novo['nome_aluno'],
    'id_sala' => $novo['id_sala'],
    'nome_sala' => $nomeSala,
    'dta_nasc_aluno' => $novo['dta_nasc_aluno'],
    'genero_aluno' => $novo['genero_aluno'],
]);
