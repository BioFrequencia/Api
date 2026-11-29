<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A equipe do sistema marca uma mensagem do site como lida, ou volta para
 * não lida.
 *
 *   { id_contato, lido: true | false }
 *
 * Marcar de novo uma já lida mantém quem leu primeiro e quando.
 */
$idCoordenacao = autenticar();
$conta = exigirAdministrador($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
if (!inteiroValido($dados['id_contato'] ?? null)) {
    enviarErro("Informe o contato.", 422);
}
$lido = $dados['lido'] ?? null;
if (!is_bool($lido)) {
    enviarErro("Informe se a mensagem foi lida (lido: true ou false).", 422);
}

try {
    if ($lido) {
        $stmt = $conexao->prepare("
            UPDATE tb_contato_comercial
            SET lido_por = CASE WHEN lido_em IS NULL THEN ? ELSE lido_por END,
                lido_em = COALESCE(lido_em, NOW())
            WHERE id_contato = ?
            RETURNING id_contato, lido_em
        ");
        $stmt->execute([(int) $conta['id_coordenacao'], (int) $dados['id_contato']]);
    } else {
        $stmt = $conexao->prepare("
            UPDATE tb_contato_comercial SET lido_em = NULL, lido_por = NULL
            WHERE id_contato = ?
            RETURNING id_contato, lido_em
        ");
        $stmt->execute([(int) $dados['id_contato']]);
    }
    $linha = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$linha) {
        enviarErro("Contato não encontrado.", 404);
    }
    enviarSucesso($lido ? "Mensagem marcada como lida." : "Mensagem marcada como não lida.", [
        "id_contato" => (int) $linha['id_contato'],
        "lido_em"    => $linha['lido_em'],
    ]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao marcar a mensagem.", 500, $erro);
}
