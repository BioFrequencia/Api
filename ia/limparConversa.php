<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/assistenteIa.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * "Limpar a conversa": apaga de verdade (DELETE) todas as perguntas e
 * respostas guardadas de quem está logado, nesta escola. Não mexe na
 * conversa de mais ninguém nem no limite de perguntas do dia.
 *
 *   {} -> { apagadas }
 */
$idCoordenacao = autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);

try {
    $apagadas = limparConversaDaContaIa($conexao, $conta['id_escola'], $idCoordenacao);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao limpar a conversa.", 500, $erro);
}
enviarSucesso("Conversa apagada.", ['apagadas' => $apagadas]);
