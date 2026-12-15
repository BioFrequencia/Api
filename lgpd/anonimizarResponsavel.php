<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/lgpd.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Anonimiza um responsável, a pedido explícito da gestão (nunca
 * automático): sem nome, CPF, contato, gênero e vínculos; os textos dos
 * avisos apagados (helpers/lgpd.php). Não tem volta.
 *
 *   { id_responsavel, confirmacao: "ANONIMIZAR", id_pedido? }
 */
$idCoordenacao = (int) autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idResponsavel = $dados['id_responsavel'] ?? null;
$idPedido = $dados['id_pedido'] ?? null;
if (!inteiroValido($idResponsavel)) {
    enviarErro("Informe um responsável válido.", 422);
}
if (($dados['confirmacao'] ?? null) !== 'ANONIMIZAR') {
    enviarErro('Para anonimizar, confirme digitando ANONIMIZAR. Não tem volta.', 422, null, ['campo' => 'confirmacao']);
}
if ($idPedido !== null && !(is_int($idPedido) && $idPedido > 0)) {
    enviarErro("Pedido inválido.", 422);
}
$idResponsavel = (int) $idResponsavel;

try {
    $conexao->beginTransaction();
    $busca = $conexao->prepare("SELECT anonimizado_em FROM tb_responsavel WHERE id_responsavel = ? AND id_escola = ? FOR UPDATE");
    $busca->execute([$idResponsavel, $idEscola]);
    $responsavel = $busca->fetch(PDO::FETCH_ASSOC);
    if ($responsavel === false) {
        $conexao->rollBack();
        enviarErro("Responsável não encontrado.", 404);
    }
    if ($responsavel['anonimizado_em'] !== null) {
        $conexao->rollBack();
        enviarErro("Este responsável já foi anonimizado.", 409);
    }
    $resumo = anonimizarResponsavel($conexao, $idResponsavel, $idEscola, $idCoordenacao);
    $resumo['pedido_concluido'] = concluirPedidoDoTitular($conexao, $idPedido, $idEscola, $idCoordenacao, 'Responsável anonimizado.');
    $conexao->commit();
    enviarSucesso("Responsável anonimizado.", $resumo);
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao anonimizar o responsável.", 500, $erro);
}
