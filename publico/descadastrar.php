<?php
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/descadastroEmail.php';
require_once __DIR__ . '/../helpers/documentosLegais.php';

/**
 * Descadastro dos avisos por e-mail, sem login (link assinado no rodapé
 * de cada aviso e cabeçalho List-Unsubscribe; helpers/descadastroEmail.php).
 *
 *   GET  ?t=<token>   página com o botão "Não receber mais" (abrir o link
 *                     não descadastra: os antivírus de e-mail abrem links)
 *   POST ?t=<token>   descadastra: o botão da página ou o "um clique" do
 *                     programa de e-mail (corpo List-Unsubscribe=One-Click)
 *
 * Responde em HTML. Token alterado ou de outro servidor: 400.
 */
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");
header('Cache-Control: no-store');

$politica = urlDaPoliticaDePrivacidade();
$token = lerTokenDeDescadastro(is_string($_GET['t'] ?? null) ? $_GET['t'] : null, segredoDoDescadastro() ?? '');
if ($token === null) {
    http_response_code(400);
    echo paginaDoDescadastro('Link inválido', 'Este link de descadastro não é válido. Copie o endereço completo do e-mail ou peça à escola para não receber mais os avisos.', null, $politica);
    exit;
}

try {
    $busca = $conexao->prepare("SELECT nome_escola FROM tb_escola WHERE id_escola = ?");
    $busca->execute([$token['id_escola']]);
    $escola = $busca->fetchColumn();
    if ($escola === false) {
        http_response_code(404);
        echo paginaDoDescadastro('Escola não encontrada', 'A escola deste link não usa mais o BioFrequência.', null, $politica);
        exit;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $umClique = str_contains((string) file_get_contents('php://input'), 'List-Unsubscribe=One-Click');
        registrarDescadastroDeEmail($conexao, $token['id_escola'], $token['email_hash'], $umClique ? 'um-clique' : 'link');
        echo paginaDoDescadastro('Pronto', "Você não vai mais receber os avisos da $escola por e-mail pelo BioFrequência.\n"
            . 'Para voltar a receber, ou para pedir acesso, correção ou exclusão dos seus dados, fale com a escola.', null, $politica);
        exit;
    }

    echo paginaDoDescadastro('Não receber mais os avisos por e-mail', "Você recebe os avisos da $escola sobre a frequência escolar por e-mail, "
        . "pelo BioFrequência. Confirme abaixo para não receber mais.\nA escola continua podendo falar com você pelos outros contatos que ela tem.",
        'Não receber mais', $politica);
} catch (PDOException $erro) {
    error_log('[BioFrequenciaApi] Descadastro do e-mail: ' . $erro->getMessage());
    http_response_code(500);
    echo paginaDoDescadastro('Não deu certo agora', 'Tente de novo em alguns minutos ou peça à escola para não receber mais os avisos.', null, $politica);
}
