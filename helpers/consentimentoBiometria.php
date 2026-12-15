<?php
/**
 * Histórico do consentimento da biometria (tb_evento_consentimento_biometria,
 * migração 028, só inclusões). tb_consentimento_biometria continua sendo o
 * estado atual, que o app do tablet e o cadastro da biometria leem.
 */

const METODOS_DE_CONSENTIMENTO = ['termo_assinado', 'presencial', 'digital', 'outro'];

/**
 * Lê os detalhes opcionais do consentimento: { metodo?, versao_termo?, evidencia? }.
 * Função pura.
 *
 * @return array{0: ?array{metodo: ?string, versao_termo: ?string, evidencia: ?string}, 1: ?string}
 */
function lerDetalhesDoConsentimento(array $dados): array {
    $metodo = $dados['metodo'] ?? null;
    if ($metodo !== null && !in_array($metodo, METODOS_DE_CONSENTIMENTO, true)) {
        return [null, 'Informe como o consentimento foi colhido: termo assinado, presencial, digital ou outro.'];
    }
    $textos = [];
    foreach (['versao_termo' => 40, 'evidencia' => 300] as $campo => $limite) {
        $valor = $dados[$campo] ?? null;
        if ($valor !== null && (!is_string($valor) || mb_strlen(trim($valor)) > $limite)) {
            return [null, $campo === 'evidencia'
                ? 'A descrição da evidência pode ter até 300 caracteres.'
                : 'A versão do termo pode ter até 40 caracteres.'];
        }
        $textos[$campo] = is_string($valor) && trim($valor) !== '' ? trim($valor) : null;
    }
    return [['metodo' => $metodo] + $textos, null];
}

function registrarEventoDeConsentimento(
    PDO $conexao, int $idAluno, int $idEscola, string $acao, ?string $nomeResponsavel, ?int $idResponsavel,
    array $detalhes, string $origem, ?int $idCoordenacao
): void {
    $conexao->prepare("
        INSERT INTO tb_evento_consentimento_biometria
            (id_aluno, id_escola, acao, nome_responsavel, id_responsavel, metodo, versao_termo, evidencia, origem, id_coordenacao)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([
        $idAluno, $idEscola, $acao, $nomeResponsavel, $idResponsavel,
        $detalhes['metodo'] ?? null, $detalhes['versao_termo'] ?? null, $detalhes['evidencia'] ?? null, $origem, $idCoordenacao,
    ]);
}

/** Os eventos do aluno, do mais antigo ao mais recente. */
function historicoDoConsentimento(PDO $conexao, int $idAluno, int $idEscola): array {
    $stmt = $conexao->prepare("
        SELECT e.acao, e.nome_responsavel, e.id_responsavel, e.metodo, e.versao_termo, e.evidencia, e.origem,
               e.criado_em, c.nome_coordenacao AS registrado_por
        FROM tb_evento_consentimento_biometria e
        LEFT JOIN tb_coordenacao c ON c.id_coordenacao = e.id_coordenacao
        WHERE e.id_aluno = ? AND e.id_escola = ?
        ORDER BY e.criado_em, e.id_evento
    ");
    $stmt->execute([$idAluno, $idEscola]);
    return array_map(fn($linha) => ['id_responsavel' => $linha['id_responsavel'] !== null ? (int) $linha['id_responsavel'] : null] + $linha,
        $stmt->fetchAll(PDO::FETCH_ASSOC));
}
