<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/notificacao.php';
require_once __DIR__ . '/../helpers/contatoResponsavel.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Fila de notificações da escola de quem está logado. Antes listava as
 * notificações de todas as escolas - com nome, telefone e email dos
 * responsáveis.
 *
 * status (opcional): "pendente" | "enviada" | "erro". O banco guarda
 * 'Pendente'/'Enviado'/'Erro' (ver helpers/notificacao.php); a resposta
 * continua no formato que o site e o desktop já usam.
 *
 * origem (opcional): "manual" (enviadas pela coordenação) | "automatico".
 * É também o histórico: cada mensagem diz quem enviou (enviado_por; vazio
 * = aviso automático), quando foi criada (criado_em) e quando o provedor
 * aceitou (data_envio_notificacao).
 *
 * Desde a migração 012: erro_envio (por que o provedor recusou - sem o
 * contato nem o texto) e forma_envio, que separa "o sistema enviou"
 * ('sistema') de "a coordenação avisou por fora e marcou como enviada"
 * ('manual', com confirmado_por e confirmado_em). Antes as duas viravam
 * "enviada" e a tela não tinha como saber qual foi.
 *
 * Desde a migração 015: remetente_envio (por onde saiu: o e-mail dos avisos
 * ou "sistema" no WhatsApp do BioFrequência).
 *
 * Desde a migração 026: envio_manual_por e envio_manual_em - quem da escola
 * clicou "Enviar" (ou "Tentar de novo") e quando (notificacao/reenviar.php).
 * mensagem: sempre o texto (avisos antigos gravados como link wa.me saem
 * como o texto do link).
 *
 * Desde a migração 018 o responsável é o cadastro desta escola: nunca sai
 * aqui o de outra. O que ficou sem aluno não tem mais telefone nem e-mail
 * (liberarContatoSemVinculo): vem vazio.
 */
$idCoordenacao = autenticar();

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$status = $dados["status"] ?? null;
$origem = $dados["origem"] ?? null;
if ($origem !== null && $origem !== '' && !in_array($origem, ['manual', 'automatico'], true)) {
    enviarErro("Origem inválida (use manual ou automatico).", 422);
}
$pagina = max(1, (int) ($dados["pagina"] ?? 1));
$porPagina = max(1, min(100, (int) ($dados["por_pagina"] ?? 20)));
$offset = ($pagina - 1) * $porPagina;

$statusBanco = null;
if (campoPreenchido($status)) {
    $statusBanco = statusNotificacaoParaBanco($status);
    if ($statusBanco === null) {
        enviarErro("Situação inválida (use pendente, enviada ou erro).", 422);
    }
}

$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);

try {
    $where = "WHERE s.id_escola = ?";
    $params = [$idEscola];
    if ($statusBanco !== null) {
        $where .= " AND n.status_notificacao = ?";
        $params[] = $statusBanco;
    }
    if ($origem === 'manual') {
        $where .= " AND n.id_coordenacao IS NOT NULL";
    } elseif ($origem === 'automatico') {
        $where .= " AND n.id_coordenacao IS NULL";
    }
    $de = "
        FROM tb_notificacao n
        JOIN tb_aluno al ON al.id_aluno = n.id_aluno
        JOIN tb_sala  s  ON s.id_sala   = al.id_sala
        LEFT JOIN tb_responsavel r ON r.id_responsavel = n.id_responsavel AND r.id_escola = s.id_escola
        LEFT JOIN tb_coordenacao c ON c.id_coordenacao = n.id_coordenacao
        LEFT JOIN tb_coordenacao cf ON cf.id_coordenacao = n.confirmado_por
        LEFT JOIN tb_coordenacao cm ON cm.id_coordenacao = n.envio_manual_por
        $where
    ";

    $stmtTotal = $conexao->prepare("SELECT COUNT(*) $de");
    $stmtTotal->execute($params);
    $total = (int) $stmtTotal->fetchColumn();

    $stmt = $conexao->prepare("
        SELECT n.id_notificacao, n.id_aluno, al.nome_aluno, n.id_responsavel, COALESCE(r.nome_responsavel, '') AS nome_responsavel,
               COALESCE(r.telefone_responsavel, '') AS telefone_responsavel, r.email_responsavel, n.mensagem, n.status_notificacao,
               n.data_envio_notificacao, n.canal, n.nivel_alerta, n.tipo_aviso,
               n.criado_em, n.assunto, n.id_coordenacao, c.nome_coordenacao AS enviado_por,
               n.erro_envio, n.confirmado_em, cf.nome_coordenacao AS confirmado_por, n.remetente_envio,
               cm.nome_coordenacao AS envio_manual_por, n.envio_manual_em
        $de
        ORDER BY COALESCE(n.criado_em, n.data_envio_notificacao) DESC NULLS LAST, n.id_notificacao DESC
        LIMIT ? OFFSET ?
    ");
    $indice = 1;
    foreach ($params as $valor) {
        $stmt->bindValue($indice++, $valor);
    }
    $stmt->bindValue($indice++, $porPagina, PDO::PARAM_INT);
    $stmt->bindValue($indice++, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $notificacoes = array_map(function ($n) {
        $n['status_notificacao'] = statusNotificacaoParaApi($n['status_notificacao']);
        $n['nivel_alerta'] = $n['nivel_alerta'] !== null ? (int) $n['nivel_alerta'] : null;
        $n['id_coordenacao'] = $n['id_coordenacao'] !== null ? (int) $n['id_coordenacao'] : null;
        $n['forma_envio'] = $n['status_notificacao'] !== 'enviada' ? null : ($n['confirmado_em'] !== null ? 'manual' : 'sistema');
        $n['mensagem'] = textoDaMensagemGravada((string) $n['mensagem']);
        return $n;
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));

    enviarSucesso("Notificações carregadas com sucesso.", [
        "notificacoes"    => $notificacoes,
        "pagina_atual"    => $pagina,
        "total_paginas"   => (int) ceil($total / $porPagina),
        "total_registros" => $total,
    ]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar as notificações.", 500, $erro);
}
