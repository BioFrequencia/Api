<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/assistenteIa.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A conversa de quem está logado com o assistente, só desta escola e dos
 * últimos 30 dias (as mais antigas são apagadas aqui mesmo):
 *
 *   {} -> { itens: [{ id, pergunta, resposta, periodo: {inicio, fim}, id_turma, turma,
 *                     criado_em, expira_em }], guardada, dias }
 *
 * Funciona em qualquer plano: quem mudou para o Básico ainda vê e limpa a
 * conversa. Sem BIOMETRIA_CHAVE nada é guardado (guardada false).
 */
$idCoordenacao = autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);

$chave = chaveDaConversaIa(chaveBiometria());
if ($chave === null) {
    enviarSucesso("A conversa não é guardada neste servidor.", ['itens' => [], 'guardada' => false, 'dias' => IA_CONVERSA_DIAS]);
}
try {
    $itens = conversaDaContaIa($conexao, $chave, $conta['id_escola'], $idCoordenacao);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar a conversa.", 500, $erro);
}
enviarSucesso("Conversa com o assistente.", ['itens' => $itens, 'guardada' => true, 'dias' => IA_CONVERSA_DIAS]);
