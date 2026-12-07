<?php
require_once __DIR__ . '/notificacao.php';
require_once __DIR__ . '/provedores.php';

/**
 * Envio de mensagens aos responsáveis: WhatsApp e e-mail. Quem decide
 * QUANDO avisar é helpers/avisos.php; aqui fica só COMO a mensagem sai.
 *
 * O envio só sai sozinho com provedor configurado por variável de
 * ambiente (nenhum token fica no código):
 *
 *   WHATSAPP_API_URL, WHATSAPP_TOKEN   API do WhatsApp (formato da Meta
 *                                      Cloud API)
 *   WHATSAPP_TEMPLATE                  opcional: modelo aprovado pela Meta,
 *                                      com uma variável ({{1}}) que recebe
 *                                      a mensagem - fora da janela de 24 h
 *                                      a Meta só entrega modelos
 *   WHATSAPP_TEMPLATE_IDIOMA           idioma do modelo (padrão pt_BR)
 *   EMAIL_*, SMTP_REMETENTE            e-mail (ver helpers/provedores.php)
 *
 * Sem provedor - o estado de um TCC sem conta paga - a mensagem fica na
 * fila de Notificações com um link wa.me pronto, que a coordenação clica e
 * manda pelo WhatsApp dela; o e-mail pendente ganha um link mailto: com o
 * assunto e o texto prontos. Funciona sem credencial nenhuma e não finge
 * um envio que não aconteceu. É também o caminho do plano Básico
 * (helpers/plano.php).
 *
 * Resultado gravado por mensagem: 'Enviado' (provedor aceitou),
 * 'Pendente' (sem provedor: fila manual) ou 'Erro' (havia provedor e o
 * envio falhou - fica registrado para a coordenação ver e tratar).
 */

function telefoneParaWhatsapp(?string $telefone): ?string {
    if ($telefone === null) {
        return null;
    }
    $digitos = preg_replace('/\D/', '', $telefone);
    if (strlen($digitos) < 10) {
        return null;
    }
    // Acrescenta o código do Brasil quando o número veio só com DDD.
    return strlen($digitos) <= 11 ? '55' . $digitos : $digitos;
}

function linkWhatsapp(string $telefoneInternacional, string $mensagem): string {
    return 'https://wa.me/' . $telefoneInternacional . '?text=' . rawurlencode($mensagem);
}

/**
 * "mailto:" com o assunto e o texto prontos: a coordenação clica e manda
 * pelo e-mail dela (e-mail pendente, sem envio automático). Quebras de
 * linha como %0D%0A (RFC 6068). Função pura.
 */
function linkEmail(string $email, string $assunto, string $mensagem): string {
    $corpo = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $mensagem));
    return 'mailto:' . str_replace('%40', '@', rawurlencode(trim($email)))
        . '?subject=' . rawurlencode($assunto) . '&body=' . rawurlencode($corpo);
}

/**
 * O link para a coordenação mandar por fora uma mensagem que não saiu
 * sozinha (pendente ou com erro): wa.me no WhatsApp, mailto: no e-mail.
 * null quando já foi enviada ou falta o contato. Função pura.
 */
function linkManualDaNotificacao(string $canal, string $status, string $mensagem, ?string $telefone, ?string $email, ?string $assunto): ?string {
    if ($status === 'enviada') {
        return null;
    }
    $texto = textoDaMensagemGravada($mensagem);
    if ($canal === 'email') {
        $email = trim((string) $email);
        $assunto = trim((string) $assunto);
        return $email === '' ? null : linkEmail($email, $assunto === '' ? 'Aviso da escola' : $assunto, $texto);
    }
    if (str_starts_with($mensagem, 'https://wa.me/')) {
        return $mensagem;
    }
    $numero = telefoneParaWhatsapp($telefone);
    return $numero === null ? null : linkWhatsapp($numero, $texto);
}

/**
 * O texto de uma mensagem gravada. Sem provedor, o WhatsApp fica gravado
 * como o link wa.me (com o texto dentro) - e, antes da migração 011, também
 * quando o provedor falhava: "Tentar de novo" manda o texto, não o link.
 */
function textoDaMensagemGravada(string $mensagem): string {
    if (!str_starts_with($mensagem, 'https://wa.me/')) {
        return $mensagem;
    }
    $consulta = parse_url($mensagem, PHP_URL_QUERY);
    if (!is_string($consulta)) {
        return $mensagem;
    }
    parse_str($consulta, $parametros);
    $texto = $parametros['text'] ?? null;
    return is_string($texto) && trim($texto) !== '' ? $texto : $mensagem;
}

/**
 * @return array{0: string, 1: ?string} [ENVIO_*, motivo da falha]
 *   Sem provedor: fica na fila. $responderPara: o e-mail de contato da escola.
 */
function enviarEmailResponsavel(string $destino, string $assunto, string $mensagem, ?string $chave = null, ?string $responderPara = null): array {
    return enviarEmailDetalhado($destino, $assunto, $mensagem, null, $chave, $responderPara);
}

/**
 * Corpo da mensagem no formato da Meta Cloud API: texto livre ou, com um
 * modelo aprovado ($modelo, ou WHATSAPP_TEMPLATE no canal do sistema), o
 * modelo com a mensagem na variável {{1}}. A Meta recusa variável de
 * modelo com quebra de linha, tabulação ou mais de 4 espaços seguidos
 * (erro 132018); lá o texto vai numa linha só. O texto livre continua com
 * as quebras de linha.
 */
function corpoWhatsapp(string $telefone, string $mensagem, ?string $modelo = null, ?string $idioma = null): array {
    $modelo = $modelo ?? (getenv('WHATSAPP_TEMPLATE') ?: null);
    if ($modelo) {
        return [
            'messaging_product' => 'whatsapp',
            'to' => $telefone,
            'type' => 'template',
            'template' => [
                'name' => $modelo,
                'language' => ['code' => $idioma ?? (getenv('WHATSAPP_TEMPLATE_IDIOMA') ?: 'pt_BR')],
                'components' => [[
                    'type' => 'body',
                    'parameters' => [['type' => 'text', 'text' => textoParaVariavelDoModelo($mensagem)]],
                ]],
            ],
        ];
    }
    return [
        'messaging_product' => 'whatsapp',
        'to' => $telefone,
        'type' => 'text',
        'text' => ['body' => $mensagem],
    ];
}

/** "Olá.\n\nAté\tlogo." -> "Olá. Até logo.": uma linha, sem tabulação nem espaços repetidos. */
function textoParaVariavelDoModelo(string $mensagem): string {
    $partes = [];
    foreach (preg_split('/\R/u', $mensagem) ?: [$mensagem] as $linha) {
        $linha = trim(preg_replace('/[\t ]+/u', ' ', $linha) ?? str_replace("\t", ' ', $linha));
        if ($linha !== '') {
            $partes[] = $linha;
        }
    }
    return implode(' ', $partes);
}

/** @return array{0: string, 1: ?string} [ENVIO_*, motivo da falha] */
function enviarWhatsappResponsavel(string $telefone, string $mensagem): array {
    $url = getenv('WHATSAPP_API_URL');
    $token = getenv('WHATSAPP_TOKEN');
    if (!$url || !$token) {
        return [ENVIO_SEM_PROVEDOR, null]; // sem provedor: fica na fila com o link wa.me
    }
    return postarNoProvedor($url, $token, corpoWhatsapp($telefone, $mensagem), 'WhatsApp');
}

function statusPorResultadoEnvio(string $resultado): string {
    return match ($resultado) {
        ENVIO_OK     => NOTIFICACAO_ENVIADA,
        ENVIO_FALHOU => NOTIFICACAO_ERRO,
        default      => NOTIFICACAO_PENDENTE,
    };
}
