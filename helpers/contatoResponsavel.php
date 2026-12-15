<?php
require_once __DIR__ . '/notificacao.php';
require_once __DIR__ . '/provedores.php';
require_once __DIR__ . '/validacao.php';
require_once __DIR__ . '/documentosLegais.php';

/**
 * Envio de mensagens aos responsáveis: WhatsApp e e-mail. Quem decide
 * QUANDO avisar é helpers/avisos.php; aqui fica só COMO a mensagem sai.
 *
 * Todos os avisos saem pelos canais do BioFrequência, configurados só no
 * servidor (nenhuma escola cadastra chave, token ou número):
 *
 *   WHATSAPP_API_URL, WHATSAPP_TOKEN   o número de WhatsApp do
 *                                      BioFrequência (Meta Cloud API; o ID
 *                                      do número vai no endereço)
 *   WHATSAPP_TEMPLATE                  modelo aprovado pela Meta, com uma
 *                                      variável ({{1}}) que recebe a
 *                                      mensagem - fora da janela de 24 h a
 *                                      Meta só entrega modelos
 *   WHATSAPP_TEMPLATE_IDIOMA           idioma do modelo (padrão pt_BR)
 *   EMAIL_AVISOS_*                     a conta de e-mail dos avisos (ver
 *                                      provedorHttpDeEmail); a da conta e do
 *                                      sistema é a EMAIL_*
 *
 * A equipe da escola nunca entra nessas contas (veria as mensagens das
 * outras escolas). Cada mensagem leva o nome da escola ("<Escola> via
 * BioFrequência"); no e-mail, a resposta vai para o e-mail da escola. O
 * número do BioFrequência não lê respostas: o texto pede para falar direto
 * com a escola, e o "SAIR" é tratado sozinho (notificacao/whatsappWebhook.php).
 *
 * Sem o canal configurado, nada é fingido: a mensagem fica pendente e a
 * tela diz que o canal ainda não está disponível.
 *
 * Resultado gravado por mensagem: 'Enviado' (provedor aceitou),
 * 'Pendente' (esperando o "Enviar" da escola, ou canal indisponível) ou
 * 'Erro' (o envio falhou - fica registrado para a escola ver e tratar).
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

/**
 * O texto de uma mensagem gravada. Antes da migração 026, o WhatsApp sem
 * envio automático ficava gravado como um link wa.me (com o texto dentro):
 * o "Enviar" manda o texto, não o link.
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
        return [ENVIO_SEM_PROVEDOR, null]; // canal ainda não disponível: fica pendente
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

/** O WhatsApp do BioFrequência está configurado no servidor? */
function whatsappConfigurado(): bool {
    return trim((string) getenv('WHATSAPP_API_URL')) !== '' && trim((string) getenv('WHATSAPP_TOKEN')) !== '';
}

/** "Aviso da E.E. Exemplo: João da Silva" (o nome do aluno sai da caixa alta). Função pura. */
function assuntoDoAviso(string $escola, string $aluno): string {
    return mb_substr('Aviso da ' . trim($escola) . ': ' . nomeParaExibicao($aluno), 0, 150);
}

/** "E.E. Exemplo via BioFrequência": o nome no remetente e nos rodapés. Função pura. */
function escolaViaBioFrequencia(string $escola): string {
    return trim($escola) . ' via BioFrequência';
}

/**
 * O fim de toda mensagem de WhatsApp: de quem é, que o número não lê
 * respostas, a política de privacidade e como parar de receber.
 */
function rodapeDoWhatsapp(string $escola): string {
    return 'Enviado por ' . escolaViaBioFrequencia($escola)
        . '. Este número não recebe respostas: para falar com a escola (ou pedir a exclusão dos seus dados), use o contato dela. '
        . 'Privacidade: ' . urlDaPoliticaDePrivacidade() . '. '
        . 'Para não receber mais mensagens por aqui, responda SAIR.';
}

function comRodapeDoWhatsapp(string $mensagem, string $escola): string {
    return rtrim($mensagem) . "\n\n" . rodapeDoWhatsapp($escola);
}

/**
 * O fim de todo e-mail de aviso: de quem é, como falar com a escola, por
 * que a pessoa recebe, quem é a controladora dos dados, a política de
 * privacidade, como pedir a exclusão e como parar de receber ($linkDescadastro;
 * sem ele, pedir à escola).
 */
function rodapeDoEmail(string $escola, bool $temEmailParaResposta, ?string $linkDescadastro = null): string {
    $escola = trim($escola);
    return 'Enviado por ' . escolaViaBioFrequencia($escola) . ".\n" . ($temEmailParaResposta
        ? 'Para falar com a escola, é só responder este e-mail.'
        : 'Este endereço não recebe respostas: para falar com a escola, use o contato dela.')
        . "\n\nVocê recebe este e-mail porque está cadastrado(a) como responsável por um(a) aluno(a) da $escola, "
        . 'que usa o BioFrequência para avisar as famílias sobre a frequência escolar. A escola é a controladora '
        . "dos seus dados pessoais; o BioFrequência os trata em nome dela.\n"
        . 'Política de privacidade: ' . urlDaPoliticaDePrivacidade() . "\n"
        . "Para pedir acesso, correção ou exclusão dos seus dados, fale com a escola.\n"
        . ($linkDescadastro !== null
            ? 'Para não receber mais e-mails da escola por aqui: ' . $linkDescadastro
            : 'Para não receber mais estes e-mails, peça à escola.');
}

const COR_PADRAO_DO_EMAIL = '#452ff6';

/**
 * O e-mail de um aviso, em texto e em HTML: o nome da escola no cabeçalho
 * (na cor dela, se tiver), a mensagem e o rodapé "Enviado por <Escola> via
 * BioFrequência". $temEmailParaResposta: a escola cadastrou o e-mail para
 * respostas (vai como Reply-To). $linkDescadastro: ver rodapeDoEmail. Os
 * endereços do rodapé viram links no HTML.
 *
 * @return array{texto: string, html: string}
 */
function emailDoAviso(string $escola, string $mensagem, bool $temEmailParaResposta, ?string $cor = null, ?string $linkDescadastro = null): array {
    $cor = $cor !== null && preg_match('/^#[0-9a-f]{6}$/i', $cor) ? $cor : COR_PADRAO_DO_EMAIL;
    $rodape = rodapeDoEmail($escola, $temEmailParaResposta, $linkDescadastro);
    $e = fn(string $valor) => htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');
    $paragrafos = array_values(array_filter(array_map('trim', preg_split('/\R{2,}/u', trim($mensagem)) ?: [$mensagem]), fn($p) => $p !== ''));
    $corpo = '';
    foreach ($paragrafos as $paragrafo) {
        $corpo .= '<p style="margin:0 0 16px">' . nl2br($e($paragrafo), false) . '</p>';
    }
    $html = '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<title>' . $e($escola) . '</title></head>'
        . '<body style="margin:0;padding:24px 12px;background:#f4f4f7;font-family:Arial,Helvetica,sans-serif;color:#211f2b">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;overflow:hidden">'
        . '<tr><td style="background:' . $cor . ';padding:20px 24px;color:#ffffff;font-size:18px;font-weight:bold">' . $e($escola) . '</td></tr>'
        . '<tr><td style="padding:24px;font-size:15px;line-height:1.6">' . $corpo . '</td></tr>'
        . '<tr><td style="padding:16px 24px;border-top:1px solid #e6e6ec;color:#5f6368;font-size:13px;line-height:1.5">'
        . preg_replace('#https?://[^\s<]+#', '<a href="$0" style="color:#5f6368">$0</a>', nl2br($e($rodape), false)) . '</td></tr>'
        . '</table></body></html>';
    return ['texto' => rtrim($mensagem) . "\n\n--\n$rodape", 'html' => $html];
}

/** SHA-256 dos dígitos do telefone (com o 55): o descadastro não guarda o número. Função pura. */
function hashDoTelefone(string $telefone): string {
    return hash('sha256', preg_replace('/\D/', '', $telefone) ?? '');
}

/**
 * Hashes das duas grafias de um celular brasileiro: a Meta pode mandar o
 * wa_id sem o nono dígito (55 + DDD + 8) e o cadastro tem com ele, ou o
 * contrário. O descadastro vale para qualquer uma. Função pura.
 */
function hashesDoTelefone(string $telefone): array {
    $digitos = preg_replace('/\D/', '', $telefone) ?? '';
    $variantes = [$digitos];
    if (strlen($digitos) === 13 && str_starts_with($digitos, '55') && $digitos[4] === '9') {
        $variantes[] = substr($digitos, 0, 4) . substr($digitos, 5);
    } elseif (strlen($digitos) === 12 && str_starts_with($digitos, '55') && $digitos[4] >= '6') {
        $variantes[] = substr($digitos, 0, 4) . '9' . substr($digitos, 4);
    }
    return array_map(fn(string $v): string => hash('sha256', $v), $variantes);
}

/**
 * O telefone respondeu SAIR ao número do BioFrequência? Sem banco (ou sem
 * a migração 026), vale que não: o envio segue como antes.
 */
function whatsappDescadastrado(string $telefoneInternacional): bool {
    $conexao = $GLOBALS['conexao'] ?? null;
    if (!$conexao instanceof PDO) {
        return false;
    }
    try {
        $hashes = hashesDoTelefone($telefoneInternacional);
        $busca = $conexao->prepare("SELECT 1 FROM tb_descadastro_whatsapp WHERE telefone_hash IN ("
            . implode(',', array_fill(0, count($hashes), '?')) . ")");
        $busca->execute($hashes);
        return $busca->fetchColumn() !== false;
    } catch (PDOException $erro) {
        error_log('[BioFrequenciaApi] Descadastro do WhatsApp não lido: ' . $erro->getMessage());
        return false;
    }
}
