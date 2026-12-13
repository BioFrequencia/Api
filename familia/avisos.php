<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../Authentication/familia.php';

/**
 * App BioFrequência Família: os avisos que a escola mandou a este
 * responsável (tb_notificacao), do mais recente ao mais antigo.
 *
 *   { id_aluno?, pagina?, por_pagina? }
 *
 * Só os que saíram de fato (status "Enviado"), para um cadastro da sessão
 * (o CPF e o e-mail do login), sobre um filho ainda vinculado a ele, numa
 * escola liberada para o app. A mesma mensagem mandada por e-mail e por WhatsApp aparece
 * uma vez só, com os canais em "canais". Sem contato, erro de envio nem
 * quem enviou (dados internos da escola).
 */
$sessao = autenticarFamilia();
$cadastros = exigirCadastrosDaFamilia($conexao, $sessao);

$dados = json_decode(file_get_contents("php://input"), true);
$dados = is_array($dados) ? $dados : [];
$idAluno = $dados['id_aluno'] ?? null;
if ($idAluno !== null && !inteiroValido($idAluno)) {
    enviarErro("Informe um aluno válido.", 422, null, ['campo' => 'id_aluno']);
}
$idAluno = $idAluno === null ? null : (int) $idAluno;
[$pagina, $porPagina, $deslocamento] = paginacaoDaFamilia($dados);
[$idsResponsaveis, $marcadores] = responsaveisDosCadastros($cadastros);

try {
    $avisos = "
        SELECT MIN(n.id_notificacao) AS id_aviso, n.id_aluno, a.nome_aluno, s.id_escola, e.nome_escola AS escola,
               MAX(n.assunto) AS assunto, n.mensagem, n.tipo_aviso,
               date_trunc('minute', COALESCE(n.data_envio_notificacao, n.criado_em)) AS momento,
               string_agg(DISTINCT n.canal, ',') AS canais
        FROM tb_notificacao n
        JOIN tb_responsavel r ON r.id_responsavel = n.id_responsavel
        JOIN tb_aluno_responsavel ar ON ar.id_responsavel = r.id_responsavel AND ar.id_aluno = n.id_aluno
        JOIN tb_aluno a ON a.id_aluno = n.id_aluno
        JOIN tb_sala s ON s.id_sala = a.id_sala AND s.id_escola = r.id_escola
        JOIN tb_escola e ON e.id_escola = s.id_escola
        WHERE r.id_responsavel IN ($marcadores) AND a.situacao_aluno = 'ativo'
          AND n.status_notificacao = 'Enviado' AND COALESCE(n.data_envio_notificacao, n.criado_em) IS NOT NULL
          AND (?::int IS NULL OR n.id_aluno = ?::int)
        GROUP BY n.id_aluno, a.nome_aluno, s.id_escola, e.nome_escola, n.mensagem, n.tipo_aviso,
                 date_trunc('minute', COALESCE(n.data_envio_notificacao, n.criado_em))
    ";
    $parametros = array_merge($idsResponsaveis, [$idAluno, $idAluno]);

    $stmt = $conexao->prepare("SELECT count(*) FROM ($avisos) x");
    $stmt->execute($parametros);
    $total = (int) $stmt->fetchColumn();

    $stmt = $conexao->prepare("SELECT * FROM ($avisos) x ORDER BY x.momento DESC, x.id_aviso DESC LIMIT ? OFFSET ?");
    $indice = 1;
    foreach ($parametros as $valor) {
        $stmt->bindValue($indice++, $valor);
    }
    $stmt->bindValue($indice++, $porPagina, PDO::PARAM_INT);
    $stmt->bindValue($indice, $deslocamento, PDO::PARAM_INT);
    $stmt->execute();
    $lista = array_map(fn(array $linha) => [
        "id_aviso"   => (int) $linha['id_aviso'],
        "id_aluno"   => (int) $linha['id_aluno'],
        "nome_aluno" => $linha['nome_aluno'],
        "escola"     => $linha['escola'],
        "assunto"    => $linha['assunto'],
        "mensagem"   => textoDoAvisoFamilia((string) $linha['mensagem']),
        "tipo_aviso" => $linha['tipo_aviso'],
        ...momentoParaFamilia((string) $linha['momento']),
        "canais"     => array_values(array_filter(explode(',', (string) $linha['canais']))),
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));

    enviarSucesso("Avisos carregados com sucesso.", [
        "avisos"          => $lista,
        "pagina_atual"    => $pagina,
        "total_paginas"   => (int) ceil($total / $porPagina),
        "total_registros" => $total,
    ]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar os avisos.", 500, $erro);
}
