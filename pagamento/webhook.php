<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/assinatura.php';

/**
 * Avisos (webhooks) do Asaas sobre as mensalidades. PÚBLICO (sem login): o
 * Asaas se identifica com o token do webhook no cabeçalho
 * asaas-access-token, que tem de bater com ASAAS_WEBHOOK_TOKEN (32+
 * caracteres). Sem a variável, responde 503 e não grava nada.
 *
 *   POST { id: "evt_...", event: "PAYMENT_RECEIVED", payment?: {...}, subscription?: {...} }
 *   -> 200 { id_evento, resultado: processado | repetido | sem_escola | erro }
 *
 * Com o token certo, a resposta é sempre 200 - inclusive para eventos que
 * o sistema não usa e para os que deram erro (ficam gravados com o erro em
 * tb_evento_pagamento): o Asaas pausa a fila depois de 15 falhas seguidas.
 * Cada evento é aplicado uma vez só, pelo id (helpers/assinatura.php).
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    enviarErro('Use POST.', 405);
}
$configurado = trim((string) getenv('ASAAS_WEBHOOK_TOKEN'));
if (strlen($configurado) < 32) {
    enviarErro('O aviso de pagamentos não está configurado neste servidor (ASAAS_WEBHOOK_TOKEN).', 503);
}
if (!hash_equals($configurado, (string) ($_SERVER['HTTP_ASAAS_ACCESS_TOKEN'] ?? ''))) {
    enviarErro('Token do aviso inválido.', 401);
}

$corpo = (string) file_get_contents('php://input');
$evento = json_decode($corpo, true);
if (!is_array($evento) || !is_string($evento['id'] ?? null) || trim($evento['id']) === '' || !is_string($evento['event'] ?? null)) {
    enviarErro('Aviso sem id ou sem o tipo do evento.', 400);
}

$resultado = registrarEventoAsaas($conexao, $evento, $corpo);
if ($resultado['alerta'] !== null) {
    alertarEquipeDoPagamento(...$resultado['alerta']);
}
enviarSucesso('Aviso recebido.', ['id_evento' => $evento['id'], 'resultado' => $resultado['resultado']]);
