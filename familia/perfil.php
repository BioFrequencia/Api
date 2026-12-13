<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../Authentication/familia.php';

/**
 * App BioFrequência Família: quem está logado. O nome do cadastro mais
 * recente e as escolas liberadas para o app em que há um cadastro com o
 * CPF e o e-mail da sessão e um filho ativo. 403 "familia_indisponivel" sem nenhuma.
 */
$sessao = autenticarFamilia();
$cadastros = exigirCadastrosDaFamilia($conexao, $sessao);

enviarSucesso("Perfil carregado com sucesso.", [
    "nome"    => $cadastros[0]['nome_responsavel'],
    "escolas" => escolasParaFamilia($cadastros),
]);
