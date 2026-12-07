<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/assinatura.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A equipe do sistema ajusta o plano de uma escola à mão:
 *
 *   { id_escola, situacao, plano?: "basico"|"pro", pago_ate?: "AAAA-MM-DD", observacao? }
 *   -> { ...a situação da escola (como assinatura/situacao.php), aviso: ?string }
 *
 *  - "cortesia": Pro sem cobrança (escolas parceiras, ou as que já usavam o
 *    sistema antes de a cobrança ser ligada). O plano vira Pro.
 *  - "ativa" com pago_ate: pagamento feito fora do Asaas (nota fiscal,
 *    empenho). O plano é obrigatório; vale até pago_ate (mais a carência).
 *  - qualquer outra situação, para corrigir um engano.
 *
 * Nada é mudado no Asaas: uma assinatura viva lá continua cobrando e
 * mandando avisos - a resposta lembra disso em "aviso". Fica registrado
 * quem mudou (atualizado_por) e quando.
 */
$idCoordenacao = autenticar();
exigirAdministrador($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
if (!inteiroValido($dados['id_escola'] ?? null)) {
    enviarErro("Informe a escola.", 422);
}
$idEscola = (int) $dados['id_escola'];
$situacao = $dados['situacao'] ?? null;
if (!in_array($situacao, SITUACOES_ASSINATURA, true)) {
    enviarErro("Situação inválida: use " . implode(', ', SITUACOES_ASSINATURA) . ".", 422);
}
$plano = $dados['plano'] ?? null;
if ($plano !== null && (!is_string($plano) || !isset(PLANOS[$plano]))) {
    enviarErro("Plano inválido: use basico ou pro.", 422);
}
$pagoAte = $dados['pago_ate'] ?? null;
if ($pagoAte !== null && !dataIsoValida($pagoAte)) {
    enviarErro("Data inválida em pago_ate (use AAAA-MM-DD).", 422);
}
if ($situacao === 'ativa' && ($plano === null || $pagoAte === null)) {
    enviarErro("Para marcar como paga, informe o plano e até quando está pago (pago_ate).", 422);
}
$observacao = $dados['observacao'] ?? null;
if ($observacao !== null && (!is_string($observacao) || mb_strlen(trim($observacao)) > 300)) {
    enviarErro("A observação tem no máximo 300 caracteres.", 422);
}
if ($situacao === 'cortesia') {
    $plano = 'pro';
}

try {
    $existe = $conexao->prepare("SELECT 1 FROM tb_escola WHERE id_escola = ?");
    $existe->execute([$idEscola]);
    if (!$existe->fetchColumn()) {
        enviarErro("Escola não encontrada.", 404);
    }
    $conexao->prepare("
        INSERT INTO tb_assinatura (id_escola, plano, situacao, pago_ate, observacao, atualizado_por)
        VALUES (?, COALESCE(CAST(? AS text), 'basico'), ?, CAST(? AS date), ?, ?)
        ON CONFLICT (id_escola) DO UPDATE SET
            plano = COALESCE(CAST(? AS text), tb_assinatura.plano),
            situacao = EXCLUDED.situacao,
            plano_pendente = CASE WHEN CAST(? AS text) IS NULL THEN tb_assinatura.plano_pendente ELSE NULL END,
            pago_ate = COALESCE(EXCLUDED.pago_ate, tb_assinatura.pago_ate),
            em_atraso_desde = CASE WHEN EXCLUDED.situacao = 'em_atraso' THEN tb_assinatura.em_atraso_desde ELSE NULL END,
            observacao = COALESCE(EXCLUDED.observacao, tb_assinatura.observacao),
            atualizado_em = NOW(), atualizado_por = EXCLUDED.atualizado_por
    ")->execute([
        $idEscola, $plano, $situacao, $pagoAte, $observacao === null ? null : trim($observacao), (int) $idCoordenacao,
        $plano, $plano,
    ]);
    $assinatura = linhaDaAssinatura($conexao, $idEscola);
    $teste = testeDaEscola($conexao, $idEscola);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao atualizar o plano da escola.", 500, $erro);
}

$aviso = null;
if (($assinatura['asaas_assinatura_id'] ?? null) !== null && in_array($situacao, ['cortesia', 'cancelada', 'sem_assinatura'], true)) {
    $aviso = 'A escola tem uma assinatura no Asaas (' . $assinatura['asaas_assinatura_id'] . '). Se ela não deve mais ser cobrada, cancele também no painel do Asaas.';
}
enviarSucesso("Plano da escola atualizado.", resumoDaAssinatura($assinatura, cobrancaAtiva(), hojeNaEscola(), true, $teste, true) + [
    'id_escola' => $idEscola,
    'observacao' => $assinatura['observacao'],
    'aviso' => $aviso,
]);
