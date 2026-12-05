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
 * A gestão exclui o cadastro de um aluno feito POR ENGANO: { id_aluno }.
 *
 * Só sem histórico nenhum (entradas, saídas, presenças, avisos,
 * acompanhamentos, biometria, ocorrências, check-ins, app vinculado...).
 * Saem junto os vínculos com os responsáveis e as matrículas; os
 * responsáveis continuam cadastrados (o que fica sem aluno nenhum perde o
 * telefone e o e-mail, ver liberarContatoSemVinculo). Com histórico: 409 com as contagens
 * em dados.historico - aí o caminho é "Retirar da escola", que guarda tudo.
 */
$idCoordenacao = autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idAluno = $dados['id_aluno'] ?? null;
if (!inteiroValido($idAluno)) {
    enviarErro("Aluno inválido.", 400);
}
$idAluno = (int) $idAluno;
exigirAlunoDaEscola($conexao, $idAluno, $conta['id_escola']);

$mensagemComHistorico = "Este aluno já tem histórico no sistema, e o cadastro não pode ser excluído. Use \"Retirar da escola\": "
    . "ele sai das listas e o histórico fica guardado.";
try {
    $conexao->beginTransaction();
    $historico = historicoDoAluno($conexao, $idAluno);
    if (array_sum($historico) > 0) {
        $conexao->rollBack();
        enviarErro($mensagemComHistorico . ' Tem: ' . resumoDoHistorico($historico) . '.', 409, null, ['historico' => $historico]);
    }
    $stmt = $conexao->prepare("SELECT nome_aluno FROM tb_aluno WHERE id_aluno = ?");
    $stmt->execute([$idAluno]);
    $nome = (string) $stmt->fetchColumn();
    $responsaveis = $conexao->prepare("SELECT id_responsavel FROM tb_aluno_responsavel WHERE id_aluno = ?");
    $responsaveis->execute([$idAluno]);
    $idsResponsavel = $responsaveis->fetchAll(PDO::FETCH_COLUMN);
    $conexao->prepare("DELETE FROM tb_aluno_responsavel WHERE id_aluno = ?")->execute([$idAluno]);
    liberarContatoSemVinculo($conexao, $idsResponsavel);
    $conexao->prepare("UPDATE tb_responsavel SET id_aluno = NULL WHERE id_aluno = ?")->execute([$idAluno]);
    $conexao->prepare("DELETE FROM tb_codigo_vinculo WHERE id_aluno = ?")->execute([$idAluno]);
    $conexao->prepare("DELETE FROM tb_matricula WHERE id_aluno = ?")->execute([$idAluno]);
    $conexao->prepare("DELETE FROM tb_aluno WHERE id_aluno = ?")->execute([$idAluno]);
    $conexao->commit();
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    // Uma tabela de histórico que a contagem não conhece: o banco recusa, e a resposta é a mesma.
    if ($erro->getCode() === '23503') {
        enviarErro($mensagemComHistorico, 409, $erro);
    }
    enviarErro("Erro no servidor ao excluir o cadastro do aluno.", 500, $erro);
}
enviarSucesso("Cadastro de {$nome} excluído.", ['id_aluno' => $idAluno]);
