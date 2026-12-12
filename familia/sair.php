<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../Authentication/familia.php';

/**
 * App BioFrequência Família: sair. Encerra a sessão deste token, que deixa
 * de valer na hora (o mesmo vale para qualquer sessão encerrada no banco).
 */
$sessao = autenticarFamilia();

try {
    encerrarSessaoFamilia($conexao, $sessao['id_sessao']);
    enviarSucesso("Sessão encerrada.");
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao encerrar a sessão.", 500, $erro);
}
