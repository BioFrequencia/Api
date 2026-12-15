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
 * Os pedidos dos titulares da escola (mais urgentes primeiro), com o
 * prazo de 15 dias. Só a gestão.
 *
 *   { situacao?: aberto|concluido|recusado }
 *   -> { prazo_dias, tipos: {tipo: rótulo}, pedidos: [{ id_pedido, tipo, titular, id_aluno, id_responsavel,
 *        nome_titular, solicitante, descricao, situacao, resposta, recebido_em, prazo_em,
 *        prazo: no_prazo|vence_hoje|atrasado|encerrado, registrado_por, concluido_em }] }
 */
$idCoordenacao = (int) autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$situacao = $dados['situacao'] ?? null;
if ($situacao !== null && !in_array($situacao, ['aberto', 'concluido', 'recusado'], true)) {
    enviarErro("Situação inválida.", 422);
}

try {
    $stmt = $conexao->prepare("
        SELECT p.id_pedido, p.tipo, p.titular, p.id_aluno, p.id_responsavel,
               COALESCE(a.nome_aluno, r.nome_responsavel) AS nome_titular, p.solicitante, p.descricao, p.situacao, p.resposta,
               p.recebido_em, p.prazo_em, c.nome_coordenacao AS registrado_por, p.concluido_em
        FROM tb_pedido_titular p
        LEFT JOIN tb_aluno a ON a.id_aluno = p.id_aluno
        LEFT JOIN tb_responsavel r ON r.id_responsavel = p.id_responsavel
        LEFT JOIN tb_coordenacao c ON c.id_coordenacao = p.registrado_por
        WHERE p.id_escola = ? AND (?::text IS NULL OR p.situacao = ?::text)
        ORDER BY (p.situacao = 'aberto') DESC, p.prazo_em, p.id_pedido DESC
        LIMIT 500
    ");
    $stmt->execute([$idEscola, $situacao, $situacao]);
    $hoje = hojeNaEscola();
    $pedidos = array_map(fn($linha) => [
        'id_pedido' => (int) $linha['id_pedido'],
        'id_aluno' => $linha['id_aluno'] !== null ? (int) $linha['id_aluno'] : null,
        'id_responsavel' => $linha['id_responsavel'] !== null ? (int) $linha['id_responsavel'] : null,
        'prazo' => situacaoDoPrazo($linha['prazo_em'], $linha['situacao'], $hoje),
    ] + $linha, $stmt->fetchAll(PDO::FETCH_ASSOC));
    enviarSucesso("Pedidos dos titulares.", ['prazo_dias' => PRAZO_DO_PEDIDO_DIAS, 'tipos' => TIPOS_DE_PEDIDO, 'pedidos' => $pedidos]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar os pedidos.", 500, $erro);
}
