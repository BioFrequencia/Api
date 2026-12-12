<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/emailConta.php';
require_once __DIR__ . '/../helpers/assinatura.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A gestão assina um plano para a escola (mensalidade no Asaas):
 *
 *   { plano: "basico"|"pro", ciclo?: "mensal"|"anual", cpf_cnpj, nome, email }
 *   -> 201 { ...a situação de assinatura/situacao.php, com link_pagamento }
 *
 * cpf_cnpj/nome/email: de quem paga - o CNPJ da APM da escola (ou um CPF).
 * O cliente do Asaas é um por escola ("escola:<id>"): achado ou criado. A
 * assinatura é mensal (MONTHLY, padrão) ou anual (YEARLY), com o preço do
 * plano no ciclo, a forma de pagamento escolhida pela escola na página do
 * Asaas (Pix, boleto ou cartão) e o split do sócio. A primeira cobrança
 * vence em DIAS_ATE_PRIMEIRO_VENCIMENTO dias; o Pro passa a valer quando
 * ela for paga. Mudar de ciclo depois: cancelar e assinar de novo.
 *
 * Erros (dados.codigo): 403 somente_gestao, 409 cobranca_desligada,
 * 409 assinatura_existente (use trocarPlano.php), 409 operacao_em_andamento,
 * 422 (campo em dados.campo) ou asaas_recusou, 502 asaas_indisponivel,
 * 503 cobranca_nao_configurada.
 */
$idCoordenacao = autenticar();
$conta = exigirGestaoParaAssinatura($conexao, $idCoordenacao);
exigirCobrancaAtiva();
exigirAsaasConfigurado();
$dados = json_decode(file_get_contents("php://input"), true);
[$pedido, $erro, $campo] = lerPedidoDeAssinatura(is_array($dados) ? $dados : []);
if ($pedido === null) {
    enviarErro($erro, 422, null, ['campo' => $campo]);
}
$idEscola = $conta['id_escola'];

$assinatura = exigirAssinaturaTravada($conexao, $idEscola);
if (temAssinaturaViva($assinatura)) {
    falharComAssinaturaTravada($conexao, $idEscola, 'A escola já tem uma assinatura. Para mudar de plano, use "Trocar de plano".', 409, ['codigo' => 'assinatura_existente']);
}

[$idCliente, $erro, $status] = clienteAsaasDaEscola($idEscola, $pedido['cpf_cnpj'], $pedido['nome'], $pedido['email']);
if ($idCliente === null) {
    [$http, $codigo] = respostaDaFalhaAsaas($status);
    falharComAssinaturaTravada($conexao, $idEscola, $erro, $http, ['codigo' => $codigo]);
}
$primeiroVencimento = somarDias(hojeNaEscola(), DIAS_ATE_PRIMEIRO_VENCIMENTO);
$corpoAssinatura = corpoDaAssinaturaAsaas(
    $idCliente, $pedido['plano'], $primeiroVencimento, $idEscola, cobrancaSemSplit() ? null : trim((string) getenv('ASAAS_CARTEIRA_SOCIO')),
    cobrancaSemSplit() ? null : percentualDoSocio(getenv('ASAAS_PERCENTUAL_SOCIO') ?: null), urlDoSite(), $pedido['ciclo']
);
[$status, $criada, $erro] = chamarAsaas('POST', '/subscriptions', $corpoAssinatura);
if ($erro !== null && recusaPeloCallbackAsaas($status, $criada)) {
    // Sem o domínio do site cadastrado na conta do Asaas: assina sem a volta automática ao site.
    error_log('[BioFrequenciaApi] Asaas recusou o callback (domínio do site não cadastrado na conta): assinatura criada sem ele.');
    unset($corpoAssinatura['callback']);
    [$status, $criada, $erro] = chamarAsaas('POST', '/subscriptions', $corpoAssinatura);
}
$idAssinatura = is_string($criada['id'] ?? null) ? $criada['id'] : null;
if ($erro !== null || $idAssinatura === null) {
    [$http, $codigo] = respostaDaFalhaAsaas($status);
    falharComAssinaturaTravada($conexao, $idEscola, $erro ?? 'O Asaas não devolveu a assinatura criada. Tente de novo.', $http, ['codigo' => $codigo]);
}
// A primeira cobrança já existe (vence antes do prazo em que o Asaas gera as
// mensalidades); sem ela agora, o aviso PAYMENT_CREATED traz o link.
$aberta = cobrancaAbertaAsaas($idAssinatura);

try {
    $conexao->prepare("
        UPDATE tb_assinatura
        SET plano = ?, plano_pendente = NULL, ciclo = ?,
            situacao = CASE WHEN situacao = 'cortesia' THEN 'cortesia' ELSE 'aguardando_pagamento' END,
            asaas_cliente_id = ?, asaas_assinatura_id = ?, cobranca_atual_id = ?, link_pagamento = ?, vencimento = ?,
            em_atraso_desde = NULL, pagador_cpf_cnpj = ?, pagador_nome = ?, pagador_email = ?,
            processando_desde = NULL, atualizado_em = NOW(), atualizado_por = ?
        WHERE id_escola = ?
    ")->execute([
        $pedido['plano'], $pedido['ciclo'], $idCliente, $idAssinatura, $aberta['id'] ?? null, $aberta['invoiceUrl'] ?? null,
        $aberta['dueDate'] ?? $primeiroVencimento, $pedido['cpf_cnpj'], $pedido['nome'], $pedido['email'], (int) $idCoordenacao, $idEscola,
    ]);
    $situacao = planoDaEscola($conexao, $idEscola, true, true);
} catch (PDOException $erroBanco) {
    // A assinatura existe no Asaas mas não foi gravada: desfaz lá para não cobrar sem a escola ver.
    [, , $erroAoDesfazer] = chamarAsaas('DELETE', '/subscriptions/' . rawurlencode($idAssinatura));
    error_log("[BioFrequenciaApi] Assinatura $idAssinatura da escola $idEscola não gravada"
        . ($erroAoDesfazer === null ? ' (removida no Asaas).' : ' e NÃO removida no Asaas: remova no painel.'));
    falharComAssinaturaTravada($conexao, $idEscola, 'Erro no servidor ao gravar a assinatura. Nada foi cobrado; tente de novo.', 500, [], $erroBanco);
}
enviarSucesso(
    $situacao['link_pagamento'] !== null
        ? 'Assinatura criada! Abra o link para pagar a primeira ' . CICLOS[$pedido['ciclo']]['cobranca'] . ' por Pix, boleto ou cartão.'
        : 'Assinatura criada! O link para pagar a primeira ' . CICLOS[$pedido['ciclo']]['cobranca'] . ' aparece aqui em instantes.',
    $situacao + ['pode_gerenciar' => true],
    201
);
