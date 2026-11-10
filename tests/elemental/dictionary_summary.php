<?php

declare(strict_types=1);

require __DIR__ . '/../../includes/passwords.php';

$module = file_get_contents(__DIR__ . '/../../elemental/meanma.xqm');
$main = str_replace('module namespace ma =', 'declare namespace ma =', $module);
$main = str_replace('at "http-status-codes.xqm"', 'at "xmldb:exist:///db/apps/meanma/modules/http-status-codes.xqm"', $main);
$main = str_replace(['fn:collection($ma:data-collection-path)', 'collection($ma:data-collection-path)'], '$fixture', $main);
$fixture = <<<'XQUERY'
declare variable $fixture := document {
  <corpus xmlns="https://dasg.ac.uk/corpus/">
    <text ref="_1"><p><w wid="_1_d1" lemma="facal" pos="n">b</w><w wid="_1_d2" lemma="facal" pos="n">b</w></p></text>
    <text ref="_2"><p><w wid="_2_d1" lemma="facal" pos="n">a</w></p></text>
    <text ref="_3"><p><w wid="_3_d1" lemma="facal" pos="n">b</w></p></text>
    <text ref="_4"><p><w wid="_4_d1" lemma="facal" pos="v">c</w></p></text>
    <text ref="_192-11a"><p><w wid="_192-11a_d1" lemma="facal" pos="n">b</w></p></text>
  </corpus>
};
XQUERY;
$main = str_replace('declare %private variable $ma:api-version', $fixture . "\n" . 'declare %private variable $ma:api-version', $main);
$main .= <<<'XQUERY'

<checks>
  <summary>{ma:search-xforms-json("facal", (), "true")}</summary>
  <native>{ma:search-xforms-json("facal", (), "false")}</native>
  <restricted>{ma:search-xforms-json("facal", "_2,_4", "true")}</restricted>
</checks>
XQUERY;

$curl = curl_init('http://localhost:8080/exist/rest/db');
curl_setopt_array($curl, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_USERPWD => EXIST_USER . ':' . EXIST_PASSWORD,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/xml'],
    CURLOPT_POSTFIELDS => '<query xmlns="http://exist.sourceforge.net/NS/exist"><text><![CDATA[' . $main . ']]></text></query>',
    CURLOPT_TIMEOUT => 30,
]);
$body = curl_exec($curl);
if (curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
    throw new RuntimeException('Elemental fixture execution failed: ' . curl_error($curl) . ' ' . $body);
}
$xml = simplexml_load_string((string)$body);
if ($xml === false) {
    throw new RuntimeException('Invalid fixture response');
}
$checks = [
    'summary preserves all occurrences' => (string)($xml->xpath('//summary/forms/@count')[0] ?? '') === '6',
    'grouping uses form and POS' => count($xml->xpath('//summary/forms/form')) === 3,
    'all distinct attestations and split parent retained' => (string)($xml->xpath('//summary/forms/form[@word-form="b"]/@text-ids')[0] ?? '') === '_1,_192,_3',
    'frequency mode has no text summary overhead' => count($xml->xpath('//native/forms/form/@text-ids')) === 0,
    'frequency counts unchanged' => (string)($xml->xpath('//native/forms/form[@word-form="b"]/@count')[0] ?? '') === '4',
    'text filter retained' => (string)($xml->xpath('//restricted/forms/@count')[0] ?? '') === '2',
    'restricted attestations retained' => (string)($xml->xpath('//restricted/forms/form[@word-form="a"]/@text-ids')[0] ?? '') === '_2',
    'no individual occurrences returned' => count($xml->xpath('//checks//result | //checks//w')) === 0,
];
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}
exit(in_array(false, $checks, true) ? 1 : 0);
