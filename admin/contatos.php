<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/contatoComercial.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Mensagens do formulário de contato do site público (publico/contato.php),
 * para a equipe do sistema responder. Mais novas primeiro, 20 por página.
 *
 *   { pagina?: 1, so_novos?: false }
 *
 * "novos" é o total ainda não lido (com ou sem so_novos), para o contador
 * do menu; lido_por é o nome da conta que marcou como lida.
 */
$idCoordenacao = autenticar();
exigirAdministrador($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$pagina = max(1, (int) ($dados['pagina'] ?? 1));
$soNovos = ($dados['so_novos'] ?? false) === true;
$porPagina = CONTATOS_POR_PAGINA;

try {
    $onde = $soNovos ? 'ct.lido_em IS NULL' : 'TRUE';

    $contagem = $conexao->query("
        SELECT COUNT(*) FILTER (WHERE $onde) AS registros, COUNT(*) FILTER (WHERE lido_em IS NULL) AS novos
        FROM tb_contato_comercial ct
    ")->fetch(PDO::FETCH_ASSOC);
    $totalRegistros = (int) $contagem['registros'];

    $stmt = $conexao->query("
        SELECT ct.id_contato, ct.nome, ct.email, ct.telefone, ct.escola, ct.cargo, ct.mensagem,
               ct.criado_em, ct.lido_em, c.nome_coordenacao AS lido_por
        FROM tb_contato_comercial ct
        LEFT JOIN tb_coordenacao c ON c.id_coordenacao = ct.lido_por
        WHERE $onde
        ORDER BY ct.criado_em DESC, ct.id_contato DESC
        LIMIT $porPagina OFFSET " . (($pagina - 1) * $porPagina)
    );
    $contatos = array_map(function ($ct) {
        $ct['id_contato'] = (int) $ct['id_contato'];
        return $ct;
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));

    enviarSucesso("Contatos carregados.", [
        "contatos"        => $contatos,
        "pagina_atual"    => $pagina,
        "total_paginas"   => (int) ceil($totalRegistros / $porPagina),
        "total_registros" => $totalRegistros,
        "novos"           => (int) $contagem['novos'],
    ]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar os contatos.", 500, $erro);
}
