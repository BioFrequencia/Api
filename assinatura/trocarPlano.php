<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/calendario.php';
require_once __DIR__ . '/../helpers/assinatura.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A gestão troca o plano da assinatura: { plano: "basico"|"pro" }
 *   -> { ...a situação de assinatura/situacao.php }
 *
 * O valor novo vale para as mensalidades em aberto e as próximas
 * (updatePendingPayments); não há cobrança proporcional.
 *  - Básico -> Pro: o Pro começa quando a mensalidade com o valor do Pro
 *    for paga (plano_pendente "pro" até lá).
 *  - Pro -> Básico: o Pro continua até o fim do período já pago; a próxima
 *    mensalidade já vem com o valor do Básico (plano_pendente "basico").
 *  - Antes do primeiro pagamento: troca na hora.
 *  - Pedir de volta o plano em vigor desfaz a troca pendente.
 *
 * Erros (dados.codigo): 403 somente_gestao, 409 cobranca_desligada,
 * 409 sem_assinatura, 409 mesmo_plano, 409 operacao_em_andamento,
 * 422 asaas_recusou, 502 asaas_indisponivel, 503 cobranca_nao_configurada.
 */
$idCoordenacao = autenticar();
$conta = exigirGestaoParaAssinatura($conexao, $idCoordenacao);
exigirCobrancaAtiva();
exigirAsaasConfigurado();
$dados = json_decode(file_get_contents("php://input"), true);
$plano = is_array($dados) ? ($dados['plano'] ?? null) : null;
if (!is_string($plano) || !isset(PLANOS[$plano])) {
    enviarErro('Escolha o plano: Básico ou Pro.', 422, null, ['campo' => 'plano']);
}
$idEscola = $conta['id_escola'];

$assinatura = exigirAssinaturaTravada($conexao, $idEscola);
if (!temAssinaturaViva($assinatura)) {
    falharComAssinaturaTravada($conexao, $idEscola, 'A escola ainda não tem assinatura. Escolha um plano para assinar.', 409, ['codigo' => 'sem_assinatura']);
}
$pendente = $assinatura['plano_pendente'];
$antesDoPrimeiroPagamento = $assinatura['situacao'] === 'aguardando_pagamento';
if ($plano === ($pendente ?? $assinatura['plano'])) {
    falharComAssinaturaTravada($conexao, $idEscola, 'A escola já está nesse plano.', 409, ['codigo' => 'mesmo_plano']);
}

[$status, , $erro] = chamarAsaas('PUT', '/subscriptions/' . rawurlencode($assinatura['asaas_assinatura_id']), corpoDaTrocaDePlanoAsaas($plano));
if ($erro !== null) {
    [$http, $codigo] = respostaDaFalhaAsaas($status);
    falharComAssinaturaTravada($conexao, $idEscola, $erro, $http, ['codigo' => $codigo]);
}

[$planoEmVigor, $planoPendente] = match (true) {
    $antesDoPrimeiroPagamento => [$plano, null],
    $plano === $assinatura['plano'] => [$plano, null],
    default => [$assinatura['plano'], $plano],
};
try {
    $conexao->prepare("
        UPDATE tb_assinatura SET plano = ?, plano_pendente = ?, processando_desde = NULL, atualizado_em = NOW(), atualizado_por = ?
        WHERE id_escola = ?
    ")->execute([$planoEmVigor, $planoPendente, (int) $idCoordenacao, $idEscola]);
    $situacao = planoDaEscola($conexao, $idEscola, true, true);
} catch (PDOException $erroBanco) {
    error_log("[BioFrequenciaApi] Troca para $plano feita no Asaas e não gravada (escola $idEscola).");
    falharComAssinaturaTravada($conexao, $idEscola, 'Erro no servidor ao gravar a troca de plano. Tente de novo.', 500, [], $erroBanco);
}

$preco = precoBr(PLANOS[$plano]['preco']);
$mensagem = match (true) {
    $planoPendente === null && $antesDoPrimeiroPagamento => "Plano trocado para o " . PLANOS[$plano]['nome'] . ": a mensalidade passa a ser $preco.",
    $planoPendente === null => 'Troca de plano desfeita: a escola continua no ' . PLANOS[$plano]['nome'] . '.',
    $plano === 'pro' => "Pedido registrado: o Pro começa a valer quando a mensalidade de $preco for paga.",
    default => 'Pedido registrado: o Pro continua até ' . ($situacao['pago_ate'] !== null ? dataBr($situacao['pago_ate']) : 'o fim do período pago')
        . " e a próxima mensalidade já vem com o valor do Básico ($preco).",
};
enviarSucesso($mensagem, $situacao + ['pode_gerenciar' => true]);
