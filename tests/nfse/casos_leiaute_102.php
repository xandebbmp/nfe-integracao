<?php
declare(strict_types=1);

/**
 * Leiaute 1.02 da NFS-e Nacional (NT 009): DPS, chave com letras, cancelamento
 * e troca de versao na producao sem perder nota em andamento.
 * Incluido por executar.php (usa $cfg, $raiz e as funcoes de la).
 */

use Xande\NfeIntegracao\Nfse\Dominio\StatusNfse;
use Xande\NfeIntegracao\Nfse\Infra\ValidadorXsd;
use Xande\NfeIntegracao\Nfse\Infra\Xml;
use Xande\NfeIntegracao\Nfse\Nacional\DpsXmlBuilder;
use Xande\NfeIntegracao\Nfse\Nacional\SefinNacionalCliente;
use Xande\NfeIntegracao\Nfse\Servico\ValidadorPayload;

echo "\n[2c] Padrao Nacional - leiaute 1.02\n";

$xsd102 = "{$raiz}/schemas/nfse/nacional/1.02";
// 9 numeros + inscricao (14) + 22 numeros (com a serie) + 4 com letras + digito.
$chave102 = '292740822' . '41986662000160' . '0000000000123' . '2612' . '00001' . 'A7Z9' . '5';
$cfgProducao = static function (string $versao) use ($cfg): array {
    $cfg['tpAmb'] = 1;
    $cfg['nacional']['leiaute_por_ambiente'][1] = DpsXmlBuilder::LEIAUTES_PRODUCAO[$versao];
    return $cfg;
};
$xmlEnviado = static fn(TransporteFalso $http, int $i, string $campo): string =>
    (string)SefinNacionalCliente::descompactar(json_decode((string)$http->requisicoes[$i]['corpo'], true)[$campo] ?? null);
$filhosInfDps = static function (string $xml): array {
    $nomes = [];
    foreach ((new DOMXPath(Xml::carregar($xml)))->query('//*[local-name()="infDPS"]/*') as $no) {
        $nomes[] = $no->localName;
    }
    return $nomes;
};

Apoio::igual(50, strlen($chave102), 'chave de teste tem 50 posicoes');

// ---- Enderecos ----
Apoio::igual('https://sefin.nfse.gov.br/v2', DpsXmlBuilder::urlSefin($cfgProducao('1.02'), '1.02'), 'producao 1.02 fala com o /v2');
Apoio::igual('https://sefin.nfse.gov.br/SefinNacional', DpsXmlBuilder::urlSefin($cfgProducao('1.01'), '1.01'), 'producao 1.01 continua no endereco de sempre');
Apoio::igual('https://sefin.producaorestrita.nfse.gov.br/SefinNacional', DpsXmlBuilder::urlSefin($cfg, '1.02'), 'homologacao 1.02 usa o endereco unico');
Apoio::igual('1.01', DpsXmlBuilder::leiaute(['tpAmb' => 1] + $cfg)['versao'], 'config de fabrica: producao NAO usa a 1.02');

// ---- DPS ----
$http = new TransporteFalso();
$http->responder(201, respostaSefinAutorizada($chave102));
$retorno = provedorNacional($cfgProducao('1.02'), $http)->emitir(Apoio::documentoNacional());
$dps102 = $xmlEnviado($http, 0, 'dpsXmlGZipB64');
Apoio::igual([StatusNfse::AUTORIZADO, $chave102], [$retorno->status, $retorno->dados['chave_acesso'] ?? null], '1.02: autorizada, chave com letras preservada');
Apoio::verificar(str_contains($dps102, ' versao="1.02"') && !str_contains($dps102, '1.01"'), '1.02: versao da DPS');
Apoio::igual(['toma', 'indDest', 'serv', 'valores'], array_slice($filhosInfDps($dps102), -4), '1.02: indDest em infDPS mesmo sem IBS/CBS');
Apoio::igual([], ValidadorXsd::validar($dps102, "{$xsd102}/DPS_v1.02.xsd"), '1.02: DPS passa no XSD oficial');
Apoio::verificar(assinaturaValida($dps102, 'infDPS', 'Id'), '1.02: assinatura confere');

$http = new TransporteFalso();
$http->responder(201, respostaSefinAutorizada($chave102));
$semTomador = Apoio::documentoNacional();
unset($semTomador['payload']['tomador']);
$semTomador['payload']['substituicao'] = ['chave_substituida' => $chave102, 'codigo_motivo' => '01', 'motivo' => 'Troca de dados do servico'];
provedorNacional($cfgProducao('1.02'), $http)->emitir($semTomador);
$dps = $xmlEnviado($http, 0, 'dpsXmlGZipB64');
Apoio::igual(['subst', 'prest', 'indDest', 'serv', 'valores'], array_slice($filhosInfDps($dps), -5), '1.02: sem tomador, indDest vem depois do prestador');
Apoio::igual([], ValidadorXsd::validar($dps, "{$xsd102}/DPS_v1.02.xsd"), '1.02: substituicao de chave com letras passa no XSD');

$http = new TransporteFalso();
$http->responder(201, respostaSefinAutorizada($chave102));
provedorNacional($cfgProducao('1.01'), $http)->emitir(Apoio::documentoNacional());
$dps101 = $xmlEnviado($http, 0, 'dpsXmlGZipB64');
Apoio::verificar(str_contains($dps101, ' versao="1.01"') && !str_contains($dps101, 'indDest'), '1.01: DPS sem IBS/CBS continua sem indDest');

// ---- Chave informada pelo consumidor ----
$errosChave = static function (string $valor) use ($semTomador): array {
    $semTomador['payload']['substituicao']['chave_substituida'] = $valor;
    return array_values(array_filter(
        array_column(ValidadorPayload::validar($semTomador['payload'], 'NACIONAL'), 'campo'),
        static fn(string $campo): bool => $campo === 'substituicao.chave_substituida'
    ));
};
Apoio::igual([], $errosChave($chave102), 'substituicao: aceita chave com letras');
Apoio::igual([], $errosChave(str_repeat('1', 50)), 'substituicao: aceita chave so com numeros');
foreach (['minusculas' => strtolower($chave102), '49 posicoes' => substr($chave102, 1), 'letra no comeco' => 'A' . substr($chave102, 1), 'quebra de linha' => $chave102 . "\n"] as $caso => $valor) {
    Apoio::igual(['substituicao.chave_substituida'], $errosChave($valor), "substituicao: recusa chave com {$caso}");
}

// ---- Consulta e cancelamento seguem a versao da nota ----
$cancelamento = ['tipo_evento' => '101101', 'motivo_codigo' => '1', 'motivo_texto' => 'Erro na emissao da nota fiscal'];
$xmlDaNota = static fn(string $versao, string $chave): string => str_replace('versao="1.01"', "versao=\"{$versao}\"", nfseNacionalXml($chave));
$casos = [
    // [versao ligada na producao, versao da nota, chave, endereco esperado]
    ['1.02', '1.02', $chave102, 'https://sefin.teste'],
    ['1.02', '1.01', str_repeat('1', 50), 'https://sefin.nfse.gov.br/SefinNacional'],
    ['1.01', '1.02', $chave102, 'https://sefin.nfse.gov.br/v2'],
    ['1.01', '1.01', str_repeat('1', 50), 'https://sefin.teste'],
];
foreach ($casos as [$ligada, $versao, $chaveNota, $endereco]) {
    $nome = "producao em {$ligada}, nota {$versao}";
    $nota = Apoio::documentoNacional(['chave_acesso' => $chaveNota, 'xml_autorizado' => $xmlDaNota($versao, $chaveNota)]);
    $http = new TransporteFalso();
    $http->responder(201, (string)json_encode(['eventoXmlGZipB64' => SefinNacionalCliente::compactar('<evento/>')]));
    $retorno = provedorNacional($cfgProducao($ligada), $http)->registrarEvento($nota, $cancelamento);
    $pedido = $xmlEnviado($http, 0, 'pedidoRegistroEventoXmlGZipB64');
    $pasta = DpsXmlBuilder::LEIAUTES_PRODUCAO[$versao]['xsd'];
    Apoio::igual("{$endereco}/nfse/{$chaveNota}/eventos", $http->requisicoes[0]['url'], "{$nome}: cancela no endereco da nota");
    Apoio::verificar(str_contains($pedido, " versao=\"{$versao}\"")
        && ValidadorXsd::validar($pedido, "{$raiz}/schemas/nfse/nacional/{$pasta}/pedRegEvento_v{$versao}.xsd") === [], "{$nome}: pedido passa no XSD da versao da nota");

    $http = new TransporteFalso();
    $http->responder(200, respostaSefinAutorizada($chaveNota));
    foreach (range(1, 4) as $_) {
        $http->responder(404, '');
    }
    $retorno = provedorNacional($cfgProducao($ligada), $http)->consultar($nota);
    Apoio::verificar($retorno->status === StatusNfse::AUTORIZADO && count($http->requisicoes) === 5
        && array_filter($http->requisicoes, static fn(array $r): bool => !str_starts_with($r['url'], "{$endereco}/nfse/{$chaveNota}")) === [],
        "{$nome}: consulta a nota e os eventos no endereco dela");
}

// Envio caiu na 1.01 e a producao passou para a 1.02 antes da nova tentativa:
// a pergunta "ja virou nota?" tem de ir ao endereco antigo, senao duplica.
// Vai sem o prefixo "DPS": o Sefin da 1.02 recusa com E2400.
$emAndamento = Apoio::documentoNacional(['id_dps' => 'DPS292740824198666200016000001000000000000015', 'xml_enviado' => $dps101]);
$http = new TransporteFalso();
$http->responder(200, (string)json_encode(['chaveAcesso' => str_repeat('1', 50)]));
$http->responder(200, respostaSefinAutorizada(str_repeat('1', 50)));
$retorno = provedorNacional($cfgProducao('1.02'), $http)->emitir($emAndamento);
Apoio::igual([StatusNfse::AUTORIZADO, 2, 'https://sefin.nfse.gov.br/SefinNacional/dps/292740824198666200016000001000000000000015'],
    [$retorno->status, count($http->requisicoes), $http->requisicoes[0]['url']], 'troca com envio pendente: acha a nota na 1.01 e nao emite de novo');

$http = new TransporteFalso();
$http->responder(404, '');
$http->responder(201, respostaSefinAutorizada($chave102));
$retorno = provedorNacional($cfgProducao('1.02'), $http)->emitir($emAndamento);
Apoio::igual([StatusNfse::AUTORIZADO, 'https://sefin.teste/nfse', true],
    [$retorno->status, $http->requisicoes[1]['url'], str_contains($xmlEnviado($http, 1, 'dpsXmlGZipB64'), ' versao="1.02"')], 'troca com envio pendente: se nao existe, reenvia na 1.02');

// Homologacao tem um endereco so: nota antiga tambem e cancelada na versao atual.
$http = new TransporteFalso();
$http->responder(201, (string)json_encode(['eventoXmlGZipB64' => SefinNacionalCliente::compactar('<evento/>')]));
provedorNacional($cfg, $http)->registrarEvento(Apoio::documentoNacional(['chave_acesso' => str_repeat('1', 50), 'xml_autorizado' => $xmlDaNota('1.01', str_repeat('1', 50))]), $cancelamento);
Apoio::verificar($http->requisicoes[0]['url'] === 'https://sefin.teste/nfse/' . str_repeat('1', 50) . '/eventos'
    && str_contains($xmlEnviado($http, 0, 'pedidoRegistroEventoXmlGZipB64'), ' versao="1.02"'), 'homologacao: cancela nota antiga na versao atual');

// ---- PDF ----
$nfse102 = str_replace(
    ['versao="1.01"', 'NFS29274082211222333000181000000000000126113982540293', '<serv>'],
    ['versao="1.02"', 'NFS' . $chave102, '<indDest>1</indDest><dest><CNPJ>99888777000166</CNPJ><xNome>DESTINATARIO DE TESTE</xNome></dest><serv>'],
    (string)file_get_contents(__DIR__ . '/fixtures/nfse_nacional_autorizada.xml')
);
$pdf102 = provedorNacional($cfg, new TransporteFalso())->gerarPdf(['xml_autorizado' => $nfse102, 'status' => StatusNfse::AUTORIZADO]);
Apoio::verificar(str_starts_with($pdf102, '%PDF'), '1.02: DANFSe gerado com chave de letras');
