<?php
/**
 * Descadastro dos avisos por e-mail (tb_descadastro_email, migração 028).
 *
 * Todo aviso por e-mail leva um link assinado (publico/descadastrar.php) e
 * o cabeçalho List-Unsubscribe (o botão "cancelar inscrição" do Gmail e
 * de outros programas, um clique - RFC 8058). Quem usa deixa de receber
 * os e-mails daquela escola pelo BioFrequência; o banco guarda só o
 * SHA-256 do endereço. Cada envio confere o descadastro antes de sair.
 *
 * O link aponta para a própria API: API_URL_PUBLICA (ou, no Render, o
 * RENDER_EXTERNAL_URL que ele mesmo define). Sem nenhum dos dois, o
 * e-mail não traz link e o rodapé diz para pedir à escola.
 */

/** SHA-256 do e-mail em minúsculas, sem espaços. Função pura. */
function hashDoEmailDeAviso(string $email): string {
    return hash('sha256', mb_strtolower(trim($email)));
}

function base64Url(string $binario): string {
    return rtrim(strtr(base64_encode($binario), '+/', '-_'), '=');
}

/** "<id_escola>.<hash do e-mail>.<assinatura>", tudo em base64url. Função pura. */
function tokenDeDescadastro(int $idEscola, string $email, string $segredo): string {
    $hash = hashDoEmailDeAviso($email);
    $assinatura = substr(hash_hmac('sha256', "descadastro-email|$idEscola|$hash", $segredo, true), 0, 16);
    return $idEscola . '.' . base64Url(hex2bin($hash)) . '.' . base64Url($assinatura);
}

/**
 * O token confere com o segredo? Devolve a escola e o hash do e-mail, ou
 * null (alterado, truncado, de outro servidor). Função pura.
 *
 * @return ?array{id_escola: int, email_hash: string}
 */
function lerTokenDeDescadastro(?string $token, string $segredo): ?array {
    if (!is_string($token) || $segredo === '' || preg_match('/^([1-9][0-9]{0,9})\.([A-Za-z0-9_-]{43})\.([A-Za-z0-9_-]{22})$/', $token, $m) !== 1) {
        return null;
    }
    $hash = base64_decode(strtr($m[2], '-_', '+/'), true);
    if ($hash === false || strlen($hash) !== 32) {
        return null;
    }
    $hash = bin2hex($hash);
    $esperada = base64Url(substr(hash_hmac('sha256', "descadastro-email|{$m[1]}|$hash", $segredo, true), 0, 16));
    return hash_equals($esperada, $m[3]) ? ['id_escola' => (int) $m[1], 'email_hash' => $hash] : null;
}

/** O segredo dos links (derivado da chave do JWT, que não sai do servidor); null sem chave. */
function segredoDoDescadastro(): ?string {
    $chave = defined('JWT_SECRET_KEY') ? (string) JWT_SECRET_KEY : (string) getenv('JWT_SECRET_KEY');
    return $chave !== '' ? hash_hmac('sha256', 'descadastro-email', $chave) : null;
}

/** O endereço público desta API (API_URL_PUBLICA ou RENDER_EXTERNAL_URL); null se não configurado. */
function urlPublicaDaApi(): ?string {
    foreach (['API_URL_PUBLICA', 'RENDER_EXTERNAL_URL'] as $variavel) {
        $url = trim((string) getenv($variavel));
        if (preg_match('#^https?://[^\s/]+#i', $url) === 1) {
            return rtrim($url, '/');
        }
    }
    return null;
}

/** O link de descadastro deste e-mail nesta escola; null sem endereço público ou sem chave. */
function linkDeDescadastro(int $idEscola, string $email): ?string {
    $base = urlPublicaDaApi();
    $segredo = segredoDoDescadastro();
    if ($base === null || $segredo === null) {
        return null;
    }
    return $base . '/publico/descadastrar.php?t=' . tokenDeDescadastro($idEscola, $email, $segredo);
}

/** Os cabeçalhos List-Unsubscribe (um clique, RFC 8058). Função pura. */
function cabecalhosDeDescadastro(string $link): array {
    return ['List-Unsubscribe' => "<$link>", 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
}

/**
 * Este e-mail pediu para não receber mais os avisos desta escola? Sem
 * banco (ou sem a migração 028), vale que não.
 */
function emailDescadastrado(int $idEscola, string $email): bool {
    $conexao = $GLOBALS['conexao'] ?? null;
    if (!$conexao instanceof PDO) {
        return false;
    }
    try {
        $busca = $conexao->prepare("SELECT 1 FROM tb_descadastro_email WHERE id_escola = ? AND email_hash = ?");
        $busca->execute([$idEscola, hashDoEmailDeAviso($email)]);
        return $busca->fetchColumn() !== false;
    } catch (PDOException $erro) {
        error_log('[BioFrequenciaApi] Descadastro do e-mail não lido: ' . $erro->getMessage());
        return false;
    }
}

/** Grava o descadastro; repetido não muda nada. $origem: "link" ou "um-clique". */
function registrarDescadastroDeEmail(PDO $conexao, int $idEscola, string $emailHash, string $origem): void {
    $conexao->prepare("
        INSERT INTO tb_descadastro_email (id_escola, email_hash, origem) VALUES (?, ?, ?)
        ON CONFLICT (id_escola, email_hash) DO NOTHING
    ")->execute([$idEscola, $emailHash, $origem]);
}

/**
 * A página (HTML simples, sem script) que o link do e-mail abre: o texto
 * e, com $botao, o formulário que confirma o descadastro. Função pura.
 */
function paginaDoDescadastro(string $titulo, string $texto, ?string $botao = null, ?string $politica = null): string {
    $e = fn(string $valor) => htmlspecialchars($valor, ENT_QUOTES, 'UTF-8');
    $formulario = $botao === null ? '' : '<form method="post"><button type="submit">' . $e($botao) . '</button></form>';
    $linkPolitica = $politica === null ? '' : '<p><a href="' . $e($politica) . '">Política de privacidade</a></p>';
    return '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $e($titulo) . ' - BioFrequência</title><style>'
        . 'body{margin:0;padding:32px 16px;background:#f4f4f7;font-family:Arial,Helvetica,sans-serif;color:#211f2b;line-height:1.6}'
        . 'main{max-width:520px;margin:0 auto;background:#fff;border-radius:12px;padding:24px}h1{font-size:1.4rem;margin:0 0 12px}'
        . 'button{font:inherit;font-weight:bold;color:#fff;background:#452ff6;border:0;border-radius:8px;padding:12px 20px;cursor:pointer}'
        . 'button:focus-visible,a:focus-visible{outline:3px solid #211f2b;outline-offset:2px}a{color:#3420c4}'
        . '</style></head><body><main><h1>' . $e($titulo) . '</h1><p>' . nl2br($e($texto), false) . '</p>'
        . $formulario . $linkPolitica . '</main></body></html>';
}
