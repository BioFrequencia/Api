<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/perfil.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/plano.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Dados da conta: nome da coordenação, e-mail (o login) e nome da escola.
 *
 * plano: o resumo do plano da escola, para o site mostrar o selo e o aviso
 * de pagamento sem outra chamada - { cobranca_ativa, plano_efetivo,
 * situacao, envio_automatico, em_carencia, link_pagamento } (os detalhes
 * em assinatura/situacao.php).
 */
$idCoordenacao = (int) autenticar();

try {
    $perfil = perfilDaCoordenacao($conexao, $idCoordenacao);
    if ($perfil === null) {
        enviarErro("Conta de coordenação não encontrada.", 404);
    }
    $plano = planoDaEscola($conexao, escolaDaCoordenacao($conexao, $idCoordenacao));
    $perfil['plano'] = [
        'cobranca_ativa' => $plano['cobranca_ativa'],
        'plano_efetivo' => $plano['plano_efetivo'],
        'situacao' => $plano['situacao'],
        'envio_automatico' => $plano['recursos']['envio_automatico'],
        'em_carencia' => $plano['em_carencia'],
        'link_pagamento' => $plano['link_pagamento'],
    ];
    enviarSucesso("Dados da conta.", $perfil);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar a conta.", 500, $erro);
}
