<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/catalogoEscolas.php';
require_once __DIR__ . '/../helpers/assinatura.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Planos e pagamentos de todas as escolas, para a equipe do sistema:
 *
 *   { busca?, situacao?, pagina? }   25 por página; só as escolas que usam o
 *   sistema (com conta) ou que já têm assinatura
 *   -> { cobranca_ativa, configuracao_faltando: [...], totais: {situacao: n},
 *        bloqueadas_com_cobranca: n,
 *        escolas: [{ id_escola, nome_escola, municipio, contas_ativas, plano,
 *                    plano_pendente, situacao, acesso, motivo_acesso, acesso_ate,
 *                    teste_ate, plano_efetivo, envio_automatico,
 *                    em_carencia, vencimento, pago_ate, em_atraso_desde,
 *                    link_pagamento, asaas_cliente_id, asaas_assinatura_id,
 *                    pagador_nome, pagador_email, observacao, atualizado_em,
 *                    atualizado_por }],
 *        eventos_recentes: [{ id_evento, tipo, id_escola, recebido_em,
 *                             processado_em, erro }],
 *        pagina_atual, total_paginas, total_registros }
 *
 * acesso/motivo_acesso/acesso_ate/teste_ate e bloqueadas_com_cobranca dizem
 * como fica cada escola COM a cobrança ligada, mesmo antes de ligar: antes
 * de ligar, nenhuma escola que deve continuar usando pode estar
 * "bloqueado" (dê cortesia ou registre o pagamento).
 */
$idCoordenacao = autenticar();
exigirAdministrador($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$busca = normalizarTextoBusca(is_string($dados['busca'] ?? null) ? $dados['busca'] : '');
$situacao = $dados['situacao'] ?? null;
if ($situacao !== null && $situacao !== '' && !in_array($situacao, SITUACOES_ASSINATURA, true)) {
    enviarErro("Situação inválida.", 422);
}
$pagina = max(1, (int) ($dados['pagina'] ?? 1));
$porPagina = 25;

$condicoes = ["(a.id_escola IS NOT NULL OR EXISTS (SELECT 1 FROM tb_coordenacao c WHERE c.id_escola = e.id_escola))"];
$parametros = [];
foreach ($busca === '' ? [] : array_slice(explode(' ', $busca), 0, 6) as $termo) {
    $condicoes[] = "(upper(e.nome_escola) LIKE ? OR COALESCE(e.municipio, '') LIKE ? OR e.codigo_cie::text = ?)";
    array_push($parametros, "%$termo%", "%$termo%", $termo);
}
if ($situacao !== null && $situacao !== '') {
    $condicoes[] = "COALESCE(a.situacao, 'sem_assinatura') = ?";
    $parametros[] = $situacao;
}
$onde = implode(' AND ', $condicoes);
$de = "FROM tb_escola e LEFT JOIN tb_assinatura a ON a.id_escola = e.id_escola
       LEFT JOIN tb_coordenacao p ON p.id_coordenacao = a.atualizado_por
       WHERE $onde";

try {
    $total = $conexao->prepare("SELECT COUNT(*) $de");
    $total->execute($parametros);
    $totalRegistros = (int) $total->fetchColumn();

    $stmt = $conexao->prepare("
        SELECT e.id_escola, e.nome_escola, e.municipio,
               (SELECT COUNT(*) FROM tb_coordenacao c WHERE c.id_escola = e.id_escola AND c.situacao = 'ativo') AS contas_ativas,
               " . sqlInicioDoTeste('e.id_escola') . " AS inicio_teste,
               a.plano, a.plano_pendente, a.ciclo, COALESCE(a.situacao, 'sem_assinatura') AS situacao,
               to_char(a.vencimento, 'YYYY-MM-DD') AS vencimento, to_char(a.pago_ate, 'YYYY-MM-DD') AS pago_ate,
               to_char(a.em_atraso_desde, 'YYYY-MM-DD') AS em_atraso_desde, a.link_pagamento,
               a.asaas_cliente_id, a.asaas_assinatura_id, a.pagador_nome, a.pagador_email, a.observacao,
               to_char(a.atualizado_em, 'YYYY-MM-DD HH24:MI:SS') AS atualizado_em, p.nome_coordenacao AS atualizado_por
        $de
        ORDER BY (a.situacao = 'em_atraso') DESC NULLS LAST, e.nome_escola
        LIMIT $porPagina OFFSET " . (($pagina - 1) * $porPagina)
    );
    $stmt->execute($parametros);
    $hoje = hojeNaEscola();
    $cobranca = cobrancaAtiva();
    $diasTeste = diasDeTeste();
    $escolas = array_map(function ($linha) use ($hoje, $cobranca, $diasTeste) {
        $linha['id_escola'] = (int) $linha['id_escola'];
        $linha['contas_ativas'] = (int) $linha['contas_ativas'];
        $assinatura = $linha['plano'] === null ? null : $linha;
        $direitos = direitosDaEscola($assinatura, $cobranca, $hoje);
        $acesso = acessoDaEscola($assinatura, true, $hoje, $linha['inicio_teste'], $diasTeste);
        unset($linha['inicio_teste']);
        return $linha + [
            'acesso' => $acesso['acesso'],
            'motivo_acesso' => $acesso['motivo_acesso'],
            'acesso_ate' => $acesso['acesso_ate'],
            'teste_ate' => $acesso['teste_ate'],
            'plano_efetivo' => $direitos['plano_efetivo'],
            'envio_automatico' => $direitos['recursos']['envio_automatico'],
            'em_carencia' => $direitos['em_carencia'] || $acesso['acesso_em_carencia'],
        ];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));

    $totais = array_fill_keys(SITUACOES_ASSINATURA, 0);
    $contagem = $conexao->query("
        SELECT COALESCE(a.situacao, 'sem_assinatura') AS situacao, COUNT(*) AS total
        FROM tb_escola e LEFT JOIN tb_assinatura a ON a.id_escola = e.id_escola
        WHERE a.id_escola IS NOT NULL OR EXISTS (SELECT 1 FROM tb_coordenacao c WHERE c.id_escola = e.id_escola)
        GROUP BY 1
    ");
    foreach ($contagem->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $totais[$linha['situacao']] = (int) $linha['total'];
    }
    $todas = $conexao->query("
        SELECT a.plano, a.situacao, to_char(a.vencimento, 'YYYY-MM-DD') AS vencimento, to_char(a.pago_ate, 'YYYY-MM-DD') AS pago_ate,
               to_char(a.em_atraso_desde, 'YYYY-MM-DD') AS em_atraso_desde, " . sqlInicioDoTeste('e.id_escola') . " AS inicio_teste
        FROM tb_escola e LEFT JOIN tb_assinatura a ON a.id_escola = e.id_escola
        WHERE a.id_escola IS NOT NULL OR EXISTS (SELECT 1 FROM tb_coordenacao c WHERE c.id_escola = e.id_escola)
    ");
    $bloqueadas = 0;
    foreach ($todas->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $acesso = acessoDaEscola($linha['plano'] === null ? null : $linha, true, $hoje, $linha['inicio_teste'], $diasTeste);
        $bloqueadas += $acesso['acesso'] === 'bloqueado' ? 1 : 0;
    }

    $eventos = $conexao->query("
        SELECT id_evento, tipo, id_escola, to_char(recebido_em, 'YYYY-MM-DD HH24:MI:SS') AS recebido_em,
               to_char(processado_em, 'YYYY-MM-DD HH24:MI:SS') AS processado_em, erro
        FROM tb_evento_pagamento ORDER BY recebido_em DESC LIMIT 20
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($eventos as &$evento) {
        $evento['id_escola'] = $evento['id_escola'] === null ? null : (int) $evento['id_escola'];
    }
    unset($evento);

    enviarSucesso("Assinaturas carregadas.", [
        "cobranca_ativa"        => $cobranca,
        "configuracao_faltando" => configuracaoAsaasFaltando(),
        "totais"                => $totais,
        "bloqueadas_com_cobranca" => $bloqueadas,
        "escolas"               => $escolas,
        "eventos_recentes"      => $eventos,
        "pagina_atual"          => $pagina,
        "total_paginas"         => (int) ceil($totalRegistros / $porPagina),
        "total_registros"       => $totalRegistros,
    ]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar as assinaturas.", 500, $erro);
}
