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
 * Registra um pedido de um titular (aluno ou responsável), que chegou por
 * qualquer canal. O prazo de resposta é de 15 dias a partir do
 * recebimento (LGPD, art. 19, II). Só a gestão.
 *
 *   { tipo, titular: aluno|responsavel, id_aluno | id_responsavel, solicitante,
 *     descricao?, recebido_em? (AAAA-MM-DD, padrão hoje) }
 *   -> 201 { id_pedido, prazo_em }
 */
$idCoordenacao = (int) autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
[$pedido, $erro] = lerPedidoDoTitular($dados, hojeNaEscola());
if ($pedido === null) {
    enviarErro($erro, 422);
}
if ($pedido['id_aluno'] !== null) {
    exigirAlunoDaEscola($conexao, $pedido['id_aluno'], $idEscola);
} elseif (!responsavelVisivelNaEscola($conexao, $pedido['id_responsavel'], $idEscola)) {
    enviarErro("Responsável não encontrado.", 404);
}

try {
    $stmt = $conexao->prepare("
        INSERT INTO tb_pedido_titular (id_escola, tipo, titular, id_aluno, id_responsavel, solicitante, descricao, recebido_em, prazo_em, registrado_por)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        RETURNING id_pedido
    ");
    $stmt->execute([$idEscola, $pedido['tipo'], $pedido['titular'], $pedido['id_aluno'], $pedido['id_responsavel'], $pedido['solicitante'],
        $pedido['descricao'], $pedido['recebido_em'], $pedido['prazo_em'], $idCoordenacao]);
    enviarSucesso("Pedido registrado. O prazo de resposta é " . date('d/m/Y', strtotime($pedido['prazo_em'])) . ".",
        ['id_pedido' => (int) $stmt->fetchColumn(), 'prazo_em' => $pedido['prazo_em']], 201);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao registrar o pedido.", 500, $erro);
}
