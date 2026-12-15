<?php
require_once __DIR__ . '/contatoResponsavel.php';

/**
 * Webhook do número de WhatsApp do BioFrequência (notificacao/whatsappWebhook.php).
 * O número não lê respostas; daqui só sai o descadastro: quem responde
 * SAIR (ou PARAR, STOP, CANCELAR) não recebe mais nada por ele.
 *
 *   WHATSAPP_WEBHOOK_VERIFY_TOKEN  o "Verify token" cadastrado no app da
 *                                  Meta (a Meta confere o endereço com ele)
 *   WHATSAPP_APP_SECRET            o "App secret" do app da Meta: cada aviso
 *                                  vem assinado com ele (X-Hub-Signature-256)
 */

const PALAVRAS_DE_DESCADASTRO = ['SAIR', 'PARAR', 'STOP', 'CANCELAR', 'DESCADASTRAR'];

/** A Meta assinou este corpo? "sha256=<HMAC-SHA256 do corpo com o App secret>". Função pura. */
function assinaturaDoWebhookValida(string $corpo, ?string $cabecalho, string $segredo): bool {
    $cabecalho = trim((string) $cabecalho);
    if ($segredo === '' || !str_starts_with(strtolower($cabecalho), 'sha256=')) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $corpo, $segredo), strtolower(substr($cabecalho, 7)));
}

/**
 * A confirmação do endereço (GET): devolve o hub.challenge quando o modo é
 * "subscribe" e o token bate; null, senão. O PHP troca o ponto por "_" nos
 * nomes ($_GET['hub_mode']). Função pura.
 */
function desafioDoWebhook(array $consulta, string $tokenEsperado): ?string {
    $token = (string) ($consulta['hub_verify_token'] ?? '');
    $desafio = $consulta['hub_challenge'] ?? null;
    if ($tokenEsperado === '' || ($consulta['hub_mode'] ?? '') !== 'subscribe' || !is_string($desafio) || $desafio === '') {
        return null;
    }
    return hash_equals($tokenEsperado, $token) ? $desafio : null;
}

/** "Sair", " sair! ", "PARAR." pedem descadastro; "quero sair da lista", não. Função pura. */
function pedidoDeDescadastro(string $texto): bool {
    $limpo = mb_strtoupper(trim((string) preg_replace('/[^\p{L}\s]+/u', '', $texto)), 'UTF-8');
    return in_array($limpo, PALAVRAS_DE_DESCADASTRO, true);
}

/**
 * Os telefones (só dígitos, como a Meta manda: 55 + DDD + número) que
 * pediram para sair neste aviso. Texto digitado ou botão de resposta
 * rápida. Função pura.
 *
 * @return list<string>
 */
function telefonesQuePediramParaSair(array $evento): array {
    $telefones = [];
    foreach ((array) ($evento['entry'] ?? []) as $entrada) {
        foreach ((array) ($entrada['changes'] ?? []) as $mudanca) {
            foreach ((array) ($mudanca['value']['messages'] ?? []) as $mensagem) {
                $texto = match ($mensagem['type'] ?? null) {
                    'text' => $mensagem['text']['body'] ?? null,
                    'button' => $mensagem['button']['text'] ?? null,
                    default => null,
                };
                $telefone = preg_replace('/\D/', '', (string) ($mensagem['from'] ?? '')) ?? '';
                if (is_string($texto) && $telefone !== '' && pedidoDeDescadastro($texto)) {
                    $telefones[] = $telefone;
                }
            }
        }
    }
    return array_values(array_unique($telefones));
}

/** Grava o descadastro (só o hash do telefone); repetido não muda nada. */
function registrarDescadastroDoWhatsapp(PDO $conexao, string $telefone): void {
    $conexao->prepare("INSERT INTO tb_descadastro_whatsapp (telefone_hash) VALUES (?) ON CONFLICT (telefone_hash) DO NOTHING")
        ->execute([hashDoTelefone($telefone)]);
}
