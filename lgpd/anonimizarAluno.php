<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/lgpd.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Anonimiza um aluno que já saiu da escola, a pedido explícito da gestão
 * (nunca automático): ver anonimizarAluno em helpers/lgpd.php. Não tem
 * volta - por isso pede { confirmacao: "ANONIMIZAR" }.
 *
 *   { id_aluno, confirmacao: "ANONIMIZAR", id_pedido? }
 *
 * 409: o aluno ainda está ativo (registre a saída antes) ou já foi anonimizado.
 */
$idCoordenacao = (int) autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idAluno = $dados['id_aluno'] ?? null;
$idPedido = $dados['id_pedido'] ?? null;
if (!inteiroValido($idAluno)) {
    enviarErro("Informe um aluno válido.", 422);
}
if (($dados['confirmacao'] ?? null) !== 'ANONIMIZAR') {
    enviarErro('Para anonimizar, confirme digitando ANONIMIZAR. Não tem volta.', 422, null, ['campo' => 'confirmacao']);
}
if ($idPedido !== null && !(is_int($idPedido) && $idPedido > 0)) {
    enviarErro("Pedido inválido.", 422);
}
$idAluno = (int) $idAluno;
exigirAlunoDaEscola($conexao, $idAluno, $idEscola);

try {
    $conexao->beginTransaction();
    $busca = $conexao->prepare("SELECT situacao_aluno, anonimizado_em FROM tb_aluno WHERE id_aluno = ? FOR UPDATE");
    $busca->execute([$idAluno]);
    $aluno = $busca->fetch(PDO::FETCH_ASSOC);
    if ($aluno['anonimizado_em'] !== null) {
        $conexao->rollBack();
        enviarErro("Este aluno já foi anonimizado.", 409);
    }
    if ($aluno['situacao_aluno'] === 'ativo') {
        $conexao->rollBack();
        enviarErro("O aluno ainda está ativo na escola. Registre a saída (transferência ou conclusão) antes de anonimizar.", 409);
    }
    $resumo = anonimizarAluno($conexao, $idAluno, $idEscola, $idCoordenacao);
    $resumo['pedido_concluido'] = concluirPedidoDoTitular($conexao, $idPedido, $idEscola, $idCoordenacao, 'Aluno anonimizado.');
    $conexao->commit();
    enviarSucesso("Aluno anonimizado. Os números da escola continuam, sem os dados pessoais dele.", $resumo);
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao anonimizar o aluno.", 500, $erro);
}
