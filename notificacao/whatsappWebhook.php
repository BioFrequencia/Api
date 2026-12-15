<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/whatsappWebhook.php';

/**
 * Webhook do número de WhatsApp do BioFrequência. PÚBLICO (sem login),
 * chamado só pela Meta:
 *
 *   GET  ?hub.mode=subscribe&hub.verify_token=...&hub.challenge=...
 *        -> o challenge em texto (confirmação do endereço no app da Meta)
 *   POST aviso de mensagem recebida, assinado em X-Hub-Signature-256
 *        -> 200 { descadastrados }
 *
 * Sem WHATSAPP_WEBHOOK_VERIFY_TOKEN e WHATSAPP_APP_SECRET, responde 503 e
 * não grava nada. Assinatura errada: 401. Com a assinatura certa, sempre
 * 200 (a Meta repete o aviso que não recebe 200). Nada da mensagem é
 * guardado: só o hash do telefone de quem respondeu SAIR.
 */
$token = trim((string) getenv('WHATSAPP_WEBHOOK_VERIFY_TOKEN'));
$segredo = trim((string) getenv('WHATSAPP_APP_SECRET'));
if ($token === '' || $segredo === '') {
    enviarErro('O webhook do WhatsApp não está configurado neste servidor.', 503);
}

$metodo = $_SERVER['REQUEST_METHOD'] ?? '';
if ($metodo === 'GET') {
    $desafio = desafioDoWebhook($_GET, $token);
    if ($desafio === null) {
        enviarErro('Verificação do webhook recusada.', 403);
    }
    header('Content-Type: text/plain; charset=utf-8');
    echo $desafio;
    exit;
}
if ($metodo !== 'POST') {
    enviarErro('Use GET ou POST.', 405);
}

$corpo = (string) file_get_contents('php://input');
if (!assinaturaDoWebhookValida($corpo, $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null, $segredo)) {
    enviarErro('Assinatura do webhook inválida.', 401);
}
$evento = json_decode($corpo, true);
$telefones = is_array($evento) ? telefonesQuePediramParaSair($evento) : [];
try {
    foreach ($telefones as $telefone) {
        registrarDescadastroDoWhatsapp($conexao, $telefone);
    }
} catch (PDOException $erro) {
    // A Meta repete o aviso sem 200: aqui o erro vai para o log e ela tenta de novo.
    enviarErro('Erro no servidor ao registrar o descadastro.', 500, $erro);
}
enviarSucesso('Aviso recebido.', ['descadastrados' => count($telefones)]);
