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
 * A gestão troca a forma de cobrança: { ciclo: "mensal"|"anual" }
 *   -> { ...a situação de assinatura/situacao.php }
 *
 * PUT /subscriptions/{id} no Asaas com o ciclo e o valor do plano no ciclo
 * novo (corpoDaTrocaDeCicloAsaas). Vale a partir da próxima cobrança: o
 * período já pago continua como está e não há cobrança proporcional. Com
 * uma troca de plano pendente, o valor novo já é o do plano pedido.
 *
 * Erros (dados.codigo): 403 somente_gestao, 409 cobranca_desligada,
 * 409 sem_assinatura, 409 mesmo_ciclo, 409 pagamento_em_atraso,
 * 409 operacao_em_andamento, 422 asaas_recusou, 502 asaas_indisponivel,
 * 503 cobranca_nao_configurada.
 */
$idCoordenacao = autenticar();
$conta = exigirGestaoParaAssinatura($conexao, $idCoordenacao);
exigirCobrancaAtiva();
exigirAsaasConfigurado();
$dados = json_decode(file_get_contents("php://input"), true);
$ciclo = is_array($dados) ? ($dados['ciclo'] ?? null) : null;
if (!is_string($ciclo) || !isset(CICLOS[$ciclo])) {
    enviarErro('Escolha a forma de cobrança: mensal ou anual.', 422, null, ['campo' => 'ciclo']);
}
$idEscola = $conta['id_escola'];

$assinatura = exigirAssinaturaTravada($conexao, $idEscola);
if (!temAssinaturaViva($assinatura) || $assinatura['situacao'] === 'cortesia') {
    falharComAssinaturaTravada($conexao, $idEscola, 'A escola ainda não tem assinatura. Escolha um plano para assinar.', 409, ['codigo' => 'sem_assinatura']);
}
if (($assinatura['ciclo'] ?? 'mensal') === $ciclo) {
    falharComAssinaturaTravada($conexao, $idEscola, 'A assinatura já é ' . mb_strtolower(CICLOS[$ciclo]['nome']) . '.', 409, ['codigo' => 'mesmo_ciclo']);
}
if ($assinatura['situacao'] === 'em_atraso') {
    falharComAssinaturaTravada($conexao, $idEscola, 'Há uma cobrança em atraso. Pague-a antes de mudar a forma de cobrança.', 409,
        ['codigo' => 'pagamento_em_atraso']);
}
$plano = $assinatura['plano_pendente'] ?? $assinatura['plano'];

[$status, , $erro] = chamarAsaas('PUT', '/subscriptions/' . rawurlencode($assinatura['asaas_assinatura_id']), corpoDaTrocaDeCicloAsaas($plano, $ciclo));
if ($erro !== null) {
    [$http, $codigo] = respostaDaFalhaAsaas($status);
    falharComAssinaturaTravada($conexao, $idEscola, $erro, $http, ['codigo' => $codigo]);
}

try {
    $conexao->prepare("
        UPDATE tb_assinatura SET ciclo = ?, processando_desde = NULL, atualizado_em = NOW(), atualizado_por = ?
        WHERE id_escola = ?
    ")->execute([$ciclo, (int) $idCoordenacao, $idEscola]);
    $situacao = planoDaEscola($conexao, $idEscola, true, true);
} catch (PDOException $erroBanco) {
    error_log("[BioFrequenciaApi] Troca para o ciclo $ciclo feita no Asaas e não gravada (escola $idEscola).");
    falharComAssinaturaTravada($conexao, $idEscola, 'Erro no servidor ao gravar a forma de cobrança. Tente de novo.', 500, [], $erroBanco);
}

$preco = precoBr(precoDoPlano($plano, $ciclo)) . CICLOS[$ciclo]['sufixo'];
$quando = $assinatura['situacao'] === 'aguardando_pagamento'
    ? 'A cobrança em aberto passa a ser de'
    : 'A partir da próxima cobrança' . ($situacao['pago_ate'] !== null ? ' (depois de ' . dataBr($situacao['pago_ate']) . ')' : '') . ', a escola paga';
enviarSucesso('Forma de cobrança trocada para ' . mb_strtolower(CICLOS[$ciclo]['nome']) . ". $quando $preco, sem cobrança proporcional.",
    $situacao + ['pode_gerenciar' => true]);
