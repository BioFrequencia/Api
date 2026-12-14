<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/lgpd.php';
require_once __DIR__ . '/../Authentication/Authentication.php';
require_once __DIR__ . '/../helpers/tempo.php';


/**
 * Encerra um pedido aberto: atendido (concluido) ou recusado, com a
 * resposta dada ao titular. Só a gestão.
 *
 *   { id_pedido, situacao: concluido|recusado, resposta }
 */
$idCoordenacao = (int) autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idPedido = $dados['id_pedido'] ?? null;
$situacao = $dados['situacao'] ?? null;
$resposta = $dados['resposta'] ?? null;
if (!inteiroValido($idPedido)) {
    enviarErro("Informe um pedido válido.", 422);
}
if (!in_array($situacao, ['concluido', 'recusado'], true)) {
    enviarErro("Diga se o pedido foi atendido ou recusado.", 422);
}
if (!campoPreenchido($resposta) || mb_strlen(trim($resposta)) > 1000) {
    enviarErro("Escreva a resposta dada ao titular (até 1000 caracteres).", 422);
}

try {
    $stmt = $conexao->prepare("
        UPDATE tb_pedido_titular SET situacao = ?, resposta = ?, concluido_por = ?, concluido_em = NOW()
        WHERE id_pedido = ? AND id_escola = ? AND situacao = 'aberto'
    ");
    $stmt->execute([$situacao, trim($resposta), $idCoordenacao, (int) $idPedido, $idEscola]);
    if ($stmt->rowCount() !== 1) {
        enviarErro("Pedido não encontrado ou já encerrado.", 404);
    }
    enviarSucesso($situacao === 'concluido' ? "Pedido concluído." : "Pedido recusado.");
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao responder o pedido.", 500, $erro);
}
