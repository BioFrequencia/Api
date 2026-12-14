<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/lgpd.php';
require_once __DIR__ . '/../Authentication/Authentication.php';
require_once __DIR__ . '/../helpers/tempo.php';


/**
 * Por quanto tempo os dados da escola ficam guardados depois do
 * cancelamento, e o texto que explica isso à escola. Qualquer conta da
 * escola vê; a gestão muda em lgpd/salvarRetencao.php.
 *
 *   -> { retencao_meses, texto, exclusao_automatica: false, pode_editar }
 */
$idCoordenacao = (int) autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);

try {
    $meses = retencaoDaEscola($conexao, (int) $conta['id_escola']);
    enviarSucesso("Retenção dos dados.", [
        'retencao_meses' => $meses,
        'texto' => textoDaRetencao($meses),
        'exclusao_automatica' => false,
        'pode_editar' => $conta['papel'] === 'gestor',
    ]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar a retenção dos dados.", 500, $erro);
}
