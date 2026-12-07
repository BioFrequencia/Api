<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/assinatura.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * O plano da escola de quem está logado (qualquer conta da escola vê):
 *
 *   {} -> { cobranca_ativa, plano, plano_pendente, situacao, plano_efetivo,
 *           recursos: { envio_automatico }, em_carencia, carencia_ate,
 *           motivo_envio_manual: ?{codigo, texto}, link_pagamento, vencimento,
 *           pago_ate, em_atraso_desde, carencia_dias,
 *           planos: [{plano, nome, preco, preco_texto, descricao, recursos}],
 *           pode_gerenciar, pagador?: {nome, cpf_cnpj (mascarado), email} }
 *
 * cobranca_ativa false: nada a pagar e tudo liberado (como antes dos planos);
 * a tela não deve pedir pagamento. pagador só vai para a gestão.
 */
$idCoordenacao = autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);
$gestao = $conta['papel'] === 'gestor';

try {
    $assinatura = linhaDaAssinatura($conexao, $conta['id_escola']);
    if ($assinatura !== null && cobrancaAtiva()) {
        $assinatura = atualizarCobrancaAberta($conexao, $assinatura);
    }
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar o plano da escola.", 500, $erro);
}
enviarSucesso("Plano da escola carregado.",
    resumoDaAssinatura($assinatura, cobrancaAtiva(), hojeNaEscola(), $gestao) + ['pode_gerenciar' => $gestao]);
