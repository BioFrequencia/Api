<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../Authentication/familia.php';

/**
 * App BioFrequência Família: os registros de UM filho num período.
 *
 *   { id_aluno, periodo?: { inicio?, fim? }, tipo?, pagina?, por_pagina? }
 *
 * periodo em AAAA-MM-DD no calendário da escola (padrão: os últimos 30
 * dias; no máximo 366). tipo: "presenca" (entrada registrada na escola),
 * "entrada_atrasada" ou "saida_antecipada". Do mais recente ao mais
 * antigo, 20 por página (no máximo 100). Os registros cancelados pela
 * escola não aparecem. As faltas não são registradas pelo BioFrequência
 * (ficam na Sala do Futuro).
 *
 * Fica de fora o que é interno da escola: quem registrou, a observação e
 * a biometria. 404 para aluno que não é filho dos cadastros da sessão numa escola
 * liberada (a mesma resposta para aluno inexistente).
 */
$sessao = autenticarFamilia();
$cadastros = exigirCadastrosDaFamilia($conexao, $sessao);

$dados = json_decode(file_get_contents("php://input"), true);
$dados = is_array($dados) ? $dados : [];
$idAluno = $dados['id_aluno'] ?? null;
$tipo = $dados['tipo'] ?? null;
if (!inteiroValido($idAluno)) {
    enviarErro("Informe um aluno válido.", 422, null, ['campo' => 'id_aluno']);
}
if ($tipo !== null && !in_array($tipo, TIPOS_REGISTRO_FAMILIA, true)) {
    enviarErro("Tipo inválido (use presenca, entrada_atrasada ou saida_antecipada).", 422, null, ['campo' => 'tipo']);
}
[$inicio, $fim, $erroPeriodo] = periodoDosRegistrosFamilia($dados['periodo'] ?? null, hojeNaEscola());
if ($erroPeriodo !== null) {
    enviarErro($erroPeriodo, 422, null, ['campo' => 'periodo']);
}
[$pagina, $porPagina, $deslocamento] = paginacaoDaFamilia($dados);
$limiteInicio = localParaUtc($inicio);
$limiteFim = localParaUtc((new DateTimeImmutable($fim))->modify('+1 day')->format('Y-m-d'));

try {
    $aluno = alunosDaFamilia($conexao, $cadastros, (int) $idAluno)[0] ?? null;
    if ($aluno === null) {
        enviarErro("Aluno não encontrado.", 404);
    }

    $registros = "
        SELECT 'entrada_atrasada' AS tipo, t.id_atraso AS id, t.dta_atraso AS momento, t.motivo_atraso AS motivo,
               t.justificado_atraso AS justificado, NULL::text AS retirado_por, NULL::text AS metodo
        FROM tb_atraso t
        WHERE t.id_aluno = ? AND t.cancelado_em IS NULL AND t.dta_atraso >= ? AND t.dta_atraso < ?
        UNION ALL
        SELECT 'saida_antecipada', r.id_saida, r.dta_saida, r.motivo_saida, r.justificado_saida, r.retirado_por, NULL::text
        FROM tb_saida_antecipada r
        WHERE r.id_aluno = ? AND r.cancelado_em IS NULL AND r.dta_saida >= ? AND r.dta_saida < ?
        UNION ALL
        SELECT 'presenca', p.id_presenca, p.registrada_em, NULL::text, NULL::boolean, NULL::text, p.metodo
        FROM tb_presenca p
        WHERE p.id_aluno = ? AND p.cancelado_em IS NULL AND p.dia_letivo BETWEEN ?::date AND ?::date
    ";
    $parametros = [
        $aluno['id_aluno'], $limiteInicio, $limiteFim,
        $aluno['id_aluno'], $limiteInicio, $limiteFim,
        $aluno['id_aluno'], $inicio, $fim,
    ];

    $stmt = $conexao->prepare("SELECT tipo, count(*) AS total FROM ($registros) x GROUP BY tipo");
    $stmt->execute($parametros);
    $resumo = array_fill_keys(TIPOS_REGISTRO_FAMILIA, 0);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $resumo[$linha['tipo']] = (int) $linha['total'];
    }
    $total = $tipo === null ? array_sum($resumo) : $resumo[$tipo];

    $stmt = $conexao->prepare("
        SELECT * FROM ($registros) x
        WHERE (?::text IS NULL OR x.tipo = ?::text)
        ORDER BY x.momento DESC, x.tipo, x.id DESC
        LIMIT ? OFFSET ?
    ");
    $indice = 1;
    foreach (array_merge($parametros, [$tipo, $tipo]) as $valor) {
        $stmt->bindValue($indice++, $valor);
    }
    $stmt->bindValue($indice++, $porPagina, PDO::PARAM_INT);
    $stmt->bindValue($indice, $deslocamento, PDO::PARAM_INT);
    $stmt->execute();
    $lista = array_map(fn(array $linha) => [
        "tipo"         => $linha['tipo'],
        "id"           => (int) $linha['id'],
        ...momentoParaFamilia((string) $linha['momento']),
        "motivo"       => $linha['motivo'],
        "justificado"  => $linha['justificado'] === null ? null : valorBooleano($linha['justificado']),
        "retirado_por" => $linha['retirado_por'],
        "metodo"       => $linha['metodo'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));

    enviarSucesso("Registros carregados com sucesso.", [
        "aluno"           => [
            "id_aluno"   => $aluno['id_aluno'],
            "nome_aluno" => $aluno['nome_aluno'],
            "turma"      => $aluno['turma'],
            "escola"     => $aluno['escola'],
        ],
        "periodo"         => ["inicio" => $inicio, "fim" => $fim],
        "resumo"          => $resumo,
        "registros"       => $lista,
        "pagina_atual"    => $pagina,
        "total_paginas"   => (int) ceil($total / $porPagina),
        "total_registros" => $total,
    ]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar os registros.", 500, $erro);
}
