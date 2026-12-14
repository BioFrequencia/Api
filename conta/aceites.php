<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/documentosLegais.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * "Meus aceites": os documentos que esta conta aceitou (mais recente
 * primeiro), as versões atuais e o que falta aceitar.
 *
 *   -> { termos_ativos, documentos: [{ documento, titulo, versao, resumo }],
 *        aceites: [{ documento, titulo, versao, hash_sha256, aceito_em (UTC, ISO 8601), ip }],
 *        aceites_pendentes }
 */
$idCoordenacao = (int) autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);
$papel = (string) $conta['papel'];

try {
    $stmt = $conexao->prepare("
        SELECT documento, versao, hash_sha256,
               to_char(aceito_em AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS aceito_em, ip
        FROM tb_aceite_documento
        WHERE id_coordenacao = ?
        ORDER BY aceito_em DESC, id_aceite DESC
        LIMIT 200
    ");
    $stmt->execute([$idCoordenacao]);
    $aceites = array_map(fn($linha) => [
        'documento' => $linha['documento'],
        'titulo' => DOCUMENTOS_LEGAIS[$linha['documento']]['titulo'] ?? $linha['documento'],
        'versao' => $linha['versao'],
        'hash_sha256' => $linha['hash_sha256'],
        'aceito_em' => $linha['aceito_em'],
        'ip' => $linha['ip'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));

    $documentos = [];
    foreach (documentosDoPapel($papel) as $documento => $atual) {
        $documentos[] = ['documento' => $documento, 'titulo' => $atual['titulo'], 'versao' => $atual['versao'], 'resumo' => $atual['resumo']];
    }

    enviarSucesso("Seus aceites.", [
        'termos_ativos' => termosAtivos(),
        'documentos' => $documentos,
        'aceites' => $aceites,
        'aceites_pendentes' => pendenciasDeAceite($conexao, $idCoordenacao, $papel),
    ]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar os aceites.", 500, $erro);
}
