<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A gestão exclui uma turma criada POR ENGANO: { id_sala }.
 *
 * Só a turma que nunca teve nada: nenhum aluno (em qualquer situação),
 * nenhuma matrícula e nenhum registro feito nela. Com histórico: 409 - a
 * turma que não vai mais ser usada é encerrada (escola/encerrarTurma.php),
 * nunca apagada.
 */
$idCoordenacao = autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idSala = $dados['id_sala'] ?? null;
if (!inteiroValido($idSala)) {
    enviarErro("Turma inválida.", 400);
}
$mensagemComHistorico = "A turma já tem histórico (alunos, matrículas ou registros): encerre a turma em vez de excluir.";

try {
    $conexao->beginTransaction();
    $stmt = $conexao->prepare("SELECT nome_sala FROM tb_sala WHERE id_sala = ? AND id_escola = ? FOR UPDATE");
    $stmt->execute([(int) $idSala, $conta['id_escola']]);
    $nome = $stmt->fetchColumn();
    if ($nome === false) {
        $conexao->rollBack();
        enviarErro("Turma não encontrada.", 404);
    }
    $usos = $conexao->prepare("
        SELECT EXISTS (SELECT 1 FROM tb_aluno WHERE id_sala = ?)
            OR EXISTS (SELECT 1 FROM tb_matricula WHERE id_sala = ?)
            OR EXISTS (SELECT 1 FROM tb_atraso WHERE id_sala = ?)
            OR EXISTS (SELECT 1 FROM tb_saida_antecipada WHERE id_sala = ?)
            OR EXISTS (SELECT 1 FROM tb_presenca WHERE id_sala = ?)
    ");
    $usos->execute(array_fill(0, 5, (int) $idSala));
    if ($usos->fetchColumn()) {
        $conexao->rollBack();
        enviarErro($mensagemComHistorico, 409);
    }
    $conexao->prepare("DELETE FROM tb_sala WHERE id_sala = ?")->execute([(int) $idSala]);
    $conexao->commit();
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    if ($erro->getCode() === '23503') {
        enviarErro($mensagemComHistorico, 409, $erro);
    }
    enviarErro("Erro no servidor ao excluir a turma.", 500, $erro);
}
enviarSucesso("Turma {$nome} excluída.", ['id_sala' => (int) $idSala]);
