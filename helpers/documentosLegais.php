<?php
/**
 * Termos de uso, política de privacidade e acordo de tratamento de dados:
 * a versão atual de cada um e os aceites (tb_aceite_documento, migração
 * 028, só inclusões).
 *
 * O texto fica no site (lib/documentosLegais.ts); o site manda o SHA-256
 * do texto que mostrou e ele fica gravado como prova do que foi aceito.
 * Quando "hash" abaixo está preenchido, só o texto com esse hash é aceito.
 * Uma versão nova (com "resumo" do que mudou) pede um aceite novo.
 *
 * Os documentos ainda são RASCUNHOS: enquanto TERMOS_ATIVOS não estiver
 * ligado no servidor, ninguém tem aceite pendente (o site não bloqueia
 * nada), mas aceitar e ver "Meus aceites" já funcionam.
 */

const DOCUMENTOS_LEGAIS = [
    'termos-de-uso' => [
        'titulo' => 'Termos de Uso',
        'versao' => '2026-12-rascunho-1',
        'hash' => null,
        'resumo' => 'Primeira versão dos Termos de Uso do BioFrequência.',
        'gestao' => false,
    ],
    'politica-de-privacidade' => [
        'titulo' => 'Política de Privacidade',
        'versao' => '2026-12-rascunho-1',
        'hash' => null,
        'resumo' => 'Primeira versão da Política de Privacidade do BioFrequência.',
        'gestao' => false,
    ],
    // O contrato entre a escola (controladora) e o BioFrequência (operador): só a gestão aceita.
    'acordo-tratamento-dados' => [
        'titulo' => 'Acordo de Tratamento de Dados',
        'versao' => '2026-12-rascunho-1',
        'hash' => null,
        'resumo' => 'Primeira versão do Acordo de Tratamento de Dados entre a escola e o BioFrequência.',
        'gestao' => true,
    ],
];

/** O bloqueio por aceite pendente está ligado (TERMOS_ATIVOS=1)? */
function termosAtivos(): bool {
    return in_array(strtolower(trim((string) getenv('TERMOS_ATIVOS'))), ['1', 'true', 'sim'], true);
}

/** Os documentos que esta conta aceita: todos aceitam os dois primeiros; a gestão, também o acordo. Função pura. */
function documentosDoPapel(string $papel): array {
    return array_filter(DOCUMENTOS_LEGAIS, fn($documento) => !$documento['gestao'] || $papel === 'gestor');
}

/**
 * Lê um aceite vindo do cliente ({documento, versao, hash_sha256}).
 * Função pura.
 *
 * @return array{0: ?array{documento: string, versao: string, hash_sha256: string}, 1: ?string, 2: int} [aceite, erro, status]
 */
function lerAceite($item, string $papel): array {
    if (!is_array($item)) {
        return [null, 'Informe o documento, a versão e o hash do texto aceito.', 422];
    }
    $documento = $item['documento'] ?? null;
    $versao = $item['versao'] ?? null;
    $hash = is_string($item['hash_sha256'] ?? null) ? strtolower(trim($item['hash_sha256'])) : '';
    $documentos = documentosDoPapel($papel);
    if (!is_string($documento) || !isset($documentos[$documento])) {
        return [null, 'Documento desconhecido.', 422];
    }
    if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
        return [null, 'Hash do documento inválido.', 422];
    }
    $atual = $documentos[$documento];
    if ($versao !== $atual['versao'] || ($atual['hash'] !== null && !hash_equals($atual['hash'], $hash))) {
        return [null, "O documento \"{$atual['titulo']}\" mudou. Recarregue a página para ler a versão atual.", 409];
    }
    return [['documento' => $documento, 'versao' => $atual['versao'], 'hash_sha256' => $hash], null, 200];
}

/**
 * Os documentos que faltam aceitar, dadas as versões já aceitas
 * ([documento => [versao => true]]). "novo_aceite": já aceitou uma versão
 * anterior (o site mostra o resumo do que mudou). Função pura.
 */
function aceitesPendentes(string $papel, array $versoesAceitas): array {
    $pendentes = [];
    foreach (documentosDoPapel($papel) as $documento => $atual) {
        if (isset($versoesAceitas[$documento][$atual['versao']])) {
            continue;
        }
        $pendentes[] = [
            'documento' => $documento,
            'titulo' => $atual['titulo'],
            'versao' => $atual['versao'],
            'resumo' => $atual['resumo'],
            'novo_aceite' => !empty($versoesAceitas[$documento]),
        ];
    }
    return $pendentes;
}

/** [documento => [versao => true]] já aceitos por esta conta. */
function versoesAceitas(PDO $conexao, int $idCoordenacao): array {
    $stmt = $conexao->prepare("SELECT DISTINCT documento, versao FROM tb_aceite_documento WHERE id_coordenacao = ?");
    $stmt->execute([$idCoordenacao]);
    $versoes = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        $versoes[$linha['documento']][$linha['versao']] = true;
    }
    return $versoes;
}

/** O que falta aceitar - vazio enquanto TERMOS_ATIVOS estiver desligado. */
function pendenciasDeAceite(PDO $conexao, int $idCoordenacao, string $papel): array {
    return termosAtivos() ? aceitesPendentes($papel, versoesAceitas($conexao, $idCoordenacao)) : [];
}

function registrarAceite(PDO $conexao, int $idCoordenacao, int $idEscola, array $aceite, ?string $ip, ?string $userAgent): void {
    $conexao->prepare("
        INSERT INTO tb_aceite_documento (id_coordenacao, id_escola, documento, versao, hash_sha256, ip, user_agent)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ")->execute([
        $idCoordenacao, $idEscola, $aceite['documento'], $aceite['versao'], $aceite['hash_sha256'],
        $ip !== null ? mb_substr($ip, 0, 45) : null,
        $userAgent !== null && $userAgent !== '' ? mb_substr($userAgent, 0, 300) : null,
    ]);
}

/** Link da política de privacidade no site (rodapés das mensagens). */
function urlDaPoliticaDePrivacidade(): string {
    require_once __DIR__ . '/emailConta.php';
    return urlDoSite() . '/politica-de-privacidade';
}
