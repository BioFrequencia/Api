<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Remove só o VÍNCULO entre aluno e responsável (tb_aluno_responsavel) -
 * o cadastro do responsável em si (tb_responsavel) não é apagado, pois
 * ele pode estar vinculado a outros alunos (irmãos) e é referenciado
 * pelo histórico de notificações. Se ficar sem vínculo nenhum, perde o
 * telefone e o e-mail (liberarContatoSemVinculo), e um novo cadastro com o
 * mesmo CPF nesta escola reaproveita a linha (ver addResponsavel.php); o
 * cadastro é sempre da escola (migração 018).
 */
$idCoordenacao = autenticar();

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idAluno = $dados["id_aluno"] ?? null;
$idResponsavel = $dados["id_responsavel"] ?? null;

if (!inteiroValido($idAluno) || !inteiroValido($idResponsavel)) {
    enviarErro("Informe aluno e responsável válidos.", 422);
}

// Antes qualquer conta desfazia vínculos de alunos de outra escola.
$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);
exigirAlunoDaEscola($conexao, $idAluno, $idEscola);

try {
    $conexao->beginTransaction();
    $delete = $conexao->prepare("
        DELETE FROM tb_aluno_responsavel
        WHERE id_aluno = ? AND id_responsavel = ?
          AND id_responsavel IN (SELECT id_responsavel FROM tb_responsavel WHERE id_escola = ?)
    ");
    $delete->execute([$idAluno, $idResponsavel, $idEscola]);

    if ($delete->rowCount() === 0) {
        $conexao->rollBack();
        enviarErro("Vínculo não encontrado.", 404);
    }
    liberarContatoSemVinculo($conexao, [$idResponsavel]);
    $conexao->commit();

    enviarSucesso("Vínculo removido.");
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao remover o vínculo.", 500, $erro);
}
