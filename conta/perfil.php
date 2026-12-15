<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/perfil.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/plano.php';
require_once __DIR__ . '/../helpers/documentosLegais.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Dados da conta: nome da coordenação, e-mail (o login) e nome da escola.
 *
 * plano: o resumo do plano da escola, para o site e os apps decidirem para
 * onde levar quem entrou e mostrarem o selo e os avisos sem outra chamada
 * (os detalhes em assinatura/situacao.php):
 *   { cobranca_ativa, plano_efetivo, situacao, ciclo, envio_automatico,
 *     software_desktop, assistente_ia, limite_contas,
 *     acesso: "liberado"|"bloqueado", motivo_acesso, mensagem_acesso,
 *     acesso_ate, em_teste, teste_ate, dias_restantes_teste,
 *     em_carencia, carencia_ate, link_pagamento, pode_gerenciar }
 * termos_ativos / aceites_pendentes: os documentos legais que faltam
 * aceitar (helpers/documentosLegais.php; vazio com TERMOS_ATIVOS desligado).
 * Com acesso "bloqueado", os outros endpoints da escola respondem 403
 * "assinatura_necessaria" (helpers/acesso.php); este continua aberto,
 * também para o software desktop fora do Pro (software_desktop false).
 */
$idCoordenacao = (int) autenticar();

try {
    $perfil = perfilDaCoordenacao($conexao, $idCoordenacao);
    if ($perfil === null) {
        enviarErro("Conta de coordenação não encontrada.", 404);
    }
    $gestao = $perfil['papel'] === 'gestor';
    $plano = planoDaEscola($conexao, escolaDaCoordenacao($conexao, $idCoordenacao), false, $gestao);
    $perfil['plano'] = [
        'cobranca_ativa' => $plano['cobranca_ativa'],
        'plano_efetivo' => $plano['plano_efetivo'],
        'situacao' => $plano['situacao'],
        'ciclo' => $plano['ciclo'],
        'envio_automatico' => $plano['recursos']['envio_automatico'],
        'software_desktop' => $plano['recursos']['software_desktop'],
        'assistente_ia' => $plano['recursos']['assistente_ia'],
        'limite_contas' => $plano['limite_contas'],
        'acesso' => $plano['acesso'],
        'motivo_acesso' => $plano['motivo_acesso'],
        'mensagem_acesso' => $plano['mensagem_acesso'],
        'acesso_ate' => $plano['acesso_ate'],
        'em_teste' => $plano['em_teste'],
        'teste_ate' => $plano['teste_ate'],
        'dias_restantes_teste' => $plano['dias_restantes_teste'],
        'em_carencia' => $plano['em_carencia'],
        'carencia_ate' => $plano['carencia_ate'],
        'link_pagamento' => $plano['link_pagamento'],
        'pode_gerenciar' => $gestao,
    ];
    $perfil['termos_ativos'] = termosAtivos();
    $perfil['aceites_pendentes'] = pendenciasDeAceite($conexao, $idCoordenacao, (string) $perfil['papel']);
    enviarSucesso("Dados da conta.", $perfil);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar a conta.", 500, $erro);
}
