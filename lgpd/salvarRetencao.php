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
 * Muda por quanto tempo os dados ficam guardados depois do cancelamento
 * (1 a 120 meses). Nada é apagado automaticamente. Só a gestão.
 *
 *   { retencao_meses } -> { retencao_meses, texto }
 */
$idCoordenacao = (int) autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$meses = $dados['retencao_meses'] ?? null;
if (!is_int($meses) || $meses < 1 || $meses > 120) {
    enviarErro("Escolha de 1 a 120 meses.", 422, null, ['campo' => 'retencao_meses']);
}

try {
    $conexao->prepare("
        INSERT INTO tb_configuracao_escola (id_escola, retencao_meses, atualizado_por) VALUES (?, ?, ?)
        ON CONFLICT (id_escola) DO UPDATE SET retencao_meses = EXCLUDED.retencao_meses,
            atualizado_por = EXCLUDED.atualizado_por, atualizado_em = NOW()
    ")->execute([$idEscola, $meses, $idCoordenacao]);
    enviarSucesso("Retenção dos dados salva.", ['retencao_meses' => $meses, 'texto' => textoDaRetencao($meses)]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao salvar a retenção dos dados.", 500, $erro);
}
