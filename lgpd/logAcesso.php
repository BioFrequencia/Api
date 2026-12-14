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
 * Quem da escola viu ou exportou dados pessoais (tb_log_acesso_dado):
 * CPF revelado, ficha do aluno aberta, exportações e anonimizações. Só a
 * gestão. Mais recentes primeiro, até 500.
 *
 *   { id_aluno? | id_responsavel? }
 *   -> { registros: [{ quando, quem, tipo_dado, tabela, id_registro, finalidade }] }
 */
$idCoordenacao = (int) autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$filtro = null;
foreach (['id_aluno' => 'tb_aluno', 'id_responsavel' => 'tb_responsavel'] as $campo => $tabela) {
    if (array_key_exists($campo, $dados)) {
        if (!inteiroValido($dados[$campo])) {
            enviarErro("Filtro inválido.", 422);
        }
        $filtro = [$tabela, (int) $dados[$campo]];
    }
}

try {
    $stmt = $conexao->prepare("
        SELECT l.criado_em AS quando, c.nome_coordenacao AS quem, l.tipo_dado, l.tabela, l.id_registro, l.finalidade
        FROM tb_log_acesso_dado l
        LEFT JOIN tb_coordenacao c ON c.id_coordenacao = l.id_coordenacao
        WHERE l.id_escola = ? AND (?::text IS NULL OR (l.tabela = ?::text AND l.id_registro = ?::int))
        ORDER BY l.criado_em DESC, l.id_log DESC
        LIMIT 500
    ");
    $stmt->execute([$idEscola, $filtro[0] ?? null, $filtro[0] ?? null, $filtro[1] ?? null]);
    $registros = array_map(fn($linha) => ['id_registro' => (int) $linha['id_registro']] + $linha, $stmt->fetchAll(PDO::FETCH_ASSOC));
    enviarSucesso("Registro de acesso a dados pessoais.", ['registros' => $registros]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar o registro de acesso.", 500, $erro);
}
