<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/assinatura.php';
require_once __DIR__ . '/../helpers/lgpd.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A gestão cancela a assinatura: {} -> { ...a situação de assinatura/situacao.php }
 *
 * A assinatura é removida no Asaas (as mensalidades em aberto somem; as
 * pagas ficam) e a situação vira "cancelada". Nenhum dado da escola é
 * apagado: ela continua usando o sistema, com o envio manual do Básico
 * (o Pro já pago vale até o fim do período). Funciona com a cobrança
 * ligada ou desligada - quem assinou sempre consegue cancelar.
 *
 * retencao_meses / retencao: por quanto tempo os dados ficam guardados
 * (helpers/lgpd.php) - avisado aqui, no momento do cancelamento.
 *
 * Erros (dados.codigo): 403 somente_gestao, 409 sem_assinatura,
 * 409 operacao_em_andamento, 502 asaas_indisponivel, 503 cobranca_nao_configurada.
 */
$idCoordenacao = autenticar();
$conta = exigirGestaoParaAssinatura($conexao, $idCoordenacao);
exigirAsaasConfigurado();
$idEscola = $conta['id_escola'];

$assinatura = exigirAssinaturaTravada($conexao, $idEscola);
if (!temAssinaturaViva($assinatura)) {
    falharComAssinaturaTravada($conexao, $idEscola, 'A escola não tem assinatura para cancelar.', 409, ['codigo' => 'sem_assinatura']);
}

[$status, , $erro] = chamarAsaas('DELETE', '/subscriptions/' . rawurlencode($assinatura['asaas_assinatura_id']));
// 404: já tinha sido removida no Asaas (pelo painel, por exemplo).
if ($erro !== null && $status !== 404) {
    [$http, $codigo] = respostaDaFalhaAsaas($status);
    falharComAssinaturaTravada($conexao, $idEscola, $erro, $http, ['codigo' => $codigo]);
}

try {
    $conexao->prepare("
        UPDATE tb_assinatura
        SET situacao = CASE WHEN situacao = 'cortesia' THEN 'cortesia' ELSE 'cancelada' END,
            plano_pendente = NULL, cobranca_atual_id = NULL, link_pagamento = NULL, vencimento = NULL,
            processando_desde = NULL, atualizado_em = NOW(), atualizado_por = ?
        WHERE id_escola = ?
    ")->execute([(int) $idCoordenacao, $idEscola]);
    $situacao = planoDaEscola($conexao, $idEscola, true, true);
    $retencao = retencaoDaEscola($conexao, (int) $idEscola);
} catch (PDOException $erroBanco) {
    error_log("[BioFrequenciaApi] Assinatura da escola $idEscola cancelada no Asaas e não gravada.");
    falharComAssinaturaTravada($conexao, $idEscola, 'Erro no servidor ao gravar o cancelamento. Tente de novo.', 500, [], $erroBanco);
}
enviarSucesso('Assinatura cancelada. Nenhum dado da escola foi apagado.',
    $situacao + ['pode_gerenciar' => true, 'retencao_meses' => $retencao, 'retencao' => textoDaRetencao($retencao)]);
