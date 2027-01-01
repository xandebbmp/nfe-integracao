<?php
declare(strict_types=1);

/**
 * IBS/CBS na NFS-e Nacional: DPS nos dois leiautes e validacao da entrada.
 * Incluido por executar.php (usa $cfg, $chave, $raiz e as funcoes de la).
 */

use Xande\NfeIntegracao\Nfse\Infra\ValidadorXsd;
use Xande\NfeIntegracao\Nfse\Infra\Xml;
use Xande\NfeIntegracao\Nfse\Nacional\SefinNacionalCliente;
use Xande\NfeIntegracao\Nfse\Servico\ValidadorPayload;

echo "\n[2b] Padrao Nacional - IBS/CBS\n";

$ibsCbs = ['cst' => '200', 'classificacao_tributaria' => '200029', 'codigo_indicador_operacao' => '030101', 'consumo_pessoal' => true];
$comIbsCbs = static function (mixed $grupo): array {
    $doc = Apoio::documentoNacional();
    $doc['payload']['ibs_cbs'] = $grupo;
    $doc['payload']['servico']['codigo_nbs'] = '113021000'; // muda de lugar entre os leiautes: o XSD confere
    return $doc;
};
$dpsEnviada = static function (int $tpAmb, array $documento) use ($cfg, $chave): string {
    $cfgAmbiente = ['tpAmb' => $tpAmb] + $cfg;
    $http = new TransporteFalso();
    $http->responder(201, respostaSefinAutorizada($chave));
    provedorNacional($cfgAmbiente, $http)->emitir($documento);
    return (string)SefinNacionalCliente::descompactar(json_decode((string)($http->requisicoes[0]['corpo'] ?? ''), true)['dpsXmlGZipB64'] ?? null);
};
/** Caminho dos filhos de IBSCBS, na ordem: prova o lugar de cada campo. */
$campos = static function (string $xml): array {
    $lista = [];
    foreach ((new DOMXPath(Xml::carregar($xml)))->query('//*[local-name()="IBSCBS"]//*[not(*)]') as $no) {
        $lista[] = $no->parentNode->localName . '/' . $no->localName . '=' . $no->textContent;
    }
    return $lista;
};

$producao = $dpsEnviada(1, $comIbsCbs($ibsCbs));
Apoio::igual(['IBSCBS/finNFSe=0', 'IBSCBS/indFinal=1', 'IBSCBS/cIndOp=030101', 'IBSCBS/indDest=0', 'gIBSCBS/CST=200', 'gIBSCBS/cClassTrib=200029'],
    $campos($producao), 'producao: campos do IBS/CBS no lugar do leiaute 1.01');
Apoio::igual([], ValidadorXsd::validar($producao, "{$raiz}/schemas/nfse/nacional/1.01-producao/DPS_v1.01.xsd"), 'producao: DPS com IBS/CBS passa no XSD');
Apoio::verificar(assinaturaValida($producao, 'infDPS', 'Id'), 'producao: assinatura confere com o IBS/CBS dentro');

$homologacao = $dpsEnviada(2, $comIbsCbs($ibsCbs));
Apoio::igual(['IBSCBS/indFinal=1', 'IBSCBS/cIndOp=030101', 'trib/CST=200', 'trib/cClassTrib=200029'],
    $campos($homologacao), 'homologacao: CST e cClassTrib direto em trib; finNFSe e indDest fora do grupo');
Apoio::igual([], ValidadorXsd::validar($homologacao, "{$raiz}/schemas/nfse/nacional/1.02/DPS_v1.02.xsd"), 'homologacao: DPS com IBS/CBS passa no XSD');

$semConsumo = array_diff_key($ibsCbs, ['consumo_pessoal' => 0]);
Apoio::verificar(!str_contains($dpsEnviada(1, $comIbsCbs($semConsumo)), 'indFinal'), 'sem consumo_pessoal: DPS nao inventa indFinal');
foreach ([1 => 'producao', 2 => 'homologacao'] as $tpAmb => $nome) {
    $sem = $dpsEnviada($tpAmb, Apoio::documentoNacional());
    Apoio::verificar($sem !== '' && !str_contains($sem, 'IBSCBS'), "{$nome}: nota sem ibs_cbs continua sem o grupo");
}

$erros = static fn(mixed $grupo, string $padrao = 'NACIONAL'): array => array_map(
    static fn(array $e): string => $e['codigo'] . ' ' . $e['campo'],
    ValidadorPayload::validar($comIbsCbs($grupo)['payload'], $padrao)
);
Apoio::igual([], $erros($ibsCbs), 'ibs_cbs completo e valido');
Apoio::igual([], $erros(null), 'ibs_cbs nulo e o mesmo que nao enviar');
Apoio::igual(['NAO_SUPORTADO_PELO_PADRAO ibs_cbs'], $erros($ibsCbs, 'SALVADOR'), 'Salvador recusa ibs_cbs');
Apoio::igual(['FORMATO_INVALIDO ibs_cbs'], $erros([]), 'ibs_cbs vazio e recusado');
Apoio::igual(['FORMATO_INVALIDO ibs_cbs'], $erros('200'), 'ibs_cbs que nao e objeto e recusado');
Apoio::igual(['CAMPO_OBRIGATORIO ibs_cbs.classificacao_tributaria', 'CAMPO_OBRIGATORIO ibs_cbs.codigo_indicador_operacao'], $erros(['cst' => '000']), 'os tres codigos sao obrigatorios');
Apoio::igual(['FORMATO_INVALIDO ibs_cbs.cst'], $erros(['cst' => 200] + $ibsCbs), 'codigo como numero e recusado (perderia o zero a esquerda)');
Apoio::igual(['FORMATO_INVALIDO ibs_cbs.cst'], $erros(['cst' => "200\n"] + $ibsCbs), 'quebra de linha no codigo e recusada');
Apoio::igual(['VALOR_INVALIDO ibs_cbs.classificacao_tributaria'], $erros(['cst' => '000'] + $ibsCbs), 'classificacao de outro CST e recusada');
Apoio::igual(['FORMATO_INVALIDO ibs_cbs.consumo_pessoal'], $erros(['consumo_pessoal' => 'sim'] + $ibsCbs), 'consumo_pessoal precisa ser true ou false');
Apoio::igual(['NAO_SUPORTADO_PELO_PADRAO ibs_cbs.destinatario'], $erros($ibsCbs + ['destinatario' => []]), 'campo nao suportado e recusado, nao ignorado');
