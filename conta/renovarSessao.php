<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../Authentication/Authentication.php';
require_once __DIR__ . '/../Authentication/tokenLogin.php';

/**
 * Renova a sessão "lembrar" (Lembrar de mim no site, Manter conectado no
 * tablet): mais 30 dias a partir de agora e um token novo, para a mesma
 * sessão. Assim o tablet da entrada não pede a senha no meio da chegada
 * dos alunos, e só sai da conta se ficar 30 dias sem uso.
 *
 *   {} -> { token, expira_em }
 *
 * Continua tudo sob controle da escola: a sessão encerrada em
 * Dispositivos conectados (ou pela troca de senha, ou com a conta
 * desativada) não renova - o autenticar() já recusa com 401. Sessão sem
 * "lembrar" (2 horas no site, 12 no app) não renova: 409.
 */
$idCoordenacao = (int) autenticar();
$idSessao = sessaoAtual();
if ($idSessao === null) {
    enviarErro("Este acesso é antigo e não pode ser renovado. Entre de novo.", 409);
}

try {
    $stmt = $conexao->prepare("
        UPDATE tb_sessao SET expira_em = NOW() + make_interval(secs => ?), ultimo_acesso = NOW()
        WHERE id_sessao = ? AND id_coordenacao = ? AND encerrada_em IS NULL AND expira_em > NOW() AND lembrar
    ");
    $stmt->execute([DURACAO_SESSAO_LEMBRAR, $idSessao, $idCoordenacao]);
    $renovada = $stmt->rowCount() > 0;
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao renovar a sessão.", 500, $erro);
}
if (!$renovada) {
    enviarErro("Esta sessão não fica conectada: entre de novo quando ela terminar.", 409);
}
enviarSucesso("Sessão renovada.", [
    'token' => criarToken($idCoordenacao, DURACAO_SESSAO_LEMBRAR, $idSessao),
    'expira_em' => time() + DURACAO_SESSAO_LEMBRAR,
]);
