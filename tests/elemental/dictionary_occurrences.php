<?php

declare(strict_types=1);

require __DIR__ . '/../../includes/passwords.php';
require __DIR__ . '/../bootstrap.php';

$database = new PDO('sqlite::memory:');
$database->exec('CREATE TABLE text (id INTEGER PRIMARY KEY, date NUMERIC NULL)');
$database->exec('INSERT INTO text (id, date) VALUES (1, 1870.5), (2, 1870.0), (3, 1870.5), (4, NULL), (5, NULL), (192, 1830.5), (9001, 1700.0), (9002, NULL)');
$statement = $database->prepare('INSERT INTO text (id, date) VALUES (?, 1865.0)');
foreach (range(1000, 1059) as $textId) {
    $statement->execute([$textId]);
}
$projection = (new \models\searchchronology($database))->projection();
$chronology = implode(',', $projection['chronology']);
$undated = implode(',', $projection['undated']);

$module = file_get_contents(__DIR__ . '/../../elemental/meanma.xqm');
$main = str_replace('module namespace ma =', 'declare namespace ma =', $module);
$main = str_replace('at "http-status-codes.xqm"', 'at "xmldb:exist:///db/apps/meanma/modules/http-status-codes.xqm"', $main);
$main = str_replace(['fn:collection($ma:data-collection-path)', 'collection($ma:data-collection-path)'], '$fixture', $main);
$fixture = <<<'XQUERY'
declare variable $fixture := document {
  <corpus xmlns="https://dasg.ac.uk/corpus/">
    <text ref="_5"><p><w wid="_5_d1" lemma="facal" pos="n">facal</w></p></text>
    <text ref="_3"><p><w wid="_3_d9" lemma="facal" pos="n">facal</w><w wid="_3_d2" lemma="facal" pos="n">facal</w></p></text>
    <text ref="_4"><p><w wid="_4_d1" lemma="facal" pos="n">facal</w></p></text>
    <text ref="_1"><p><w wid="_1_d9" lemma="facal" pos="n">facal</w><w wid="_1_d2" lemma="facal" pos="n">facal</w><w wid="_1_d3" lemma="facal" pos="v">facal</w></p></text>
    <text ref="_2"><p><w wid="_2_d1" lemma="facal" pos="n">facal</w><w wid="_2_d2" lemma="other" pos="n">other</w></p></text>
    <text ref="_192-11a"><p><w wid="_192-11a_d1" lemma="facal" pos="n">facal</w></p></text>
    <text ref="_9002"><p>{for $position in 1 to 4005 return <w wid="_9002_d{$position}" lemma="frequent" pos="n">frequent</w>}</p></text>
    <text ref="_9001"><p>{for $position in 1 to 6000 return <w wid="_9001_d{$position}" lemma="frequent" pos="n">frequent</w>}</p></text>
  </corpus>
};
XQUERY;
$main = str_replace('declare %private variable $ma:api-version', $fixture . "\n" . 'declare %private variable $ma:api-version', $main);
$search = static function (string $lemma, int $start, int $limit, string $includeTotal = 'true', string $order = 'chronological', string $text = '') use ($chronology, $undated): string {
    return '{ma:search-word-json((), "' . $lemma . '", "n", "' . $text . '", "0", "false", "false", "' . $start . '", "' . $limit . '", "' . $includeTotal . '", "' . $order . '", "' . $chronology . '", "' . $undated . '")}';
};
$main .= "\n<checks>" .
    '<all>' . $search('facal', 1, 100) . '</all>' .
    '<page1>' . $search('facal', 1, 3) . '</page1>' .
    '<page2>' . $search('facal', 4, 3, 'false') . '</page2>' .
    '<page3>' . $search('facal', 7, 3, 'false') . '</page3>' .
    '<boundary>' . $search('facal', 6, 3) . '</boundary>' .
    '<repeated>' . $search('facal', 1, 100) . '</repeated>' .
    '<native>' . $search('facal', 1, 100, 'true', 'native') . '</native>' .
    '<restricted>' . $search('facal', 1, 100, 'true', 'chronological', '_3,_4') . '</restricted>' .
    '<highboundary>' . $search('frequent', 5999, 10) . '</highboundary>' .
    '<hightail>' . $search('frequent', 10001, 10, 'false') . '</hightail>' .
    '</checks>';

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
    throw new RuntimeException('Elemental occurrence fixture failed: ' . curl_error($curl) . ' ' . $body);
}
$xml = simplexml_load_string((string)$body);
if ($xml === false) {
    throw new RuntimeException('Invalid fixture response');
}
$xml->registerXPathNamespace('c', 'https://dasg.ac.uk/corpus/');
$ids = static fn(string $section): array => array_map('strval', $xml->xpath('//' . $section . '//c:w[@match="true"]/@wid'));
$expected = ['_192-11a_d1', '_2_d1', '_1_d9', '_1_d2', '_3_d9', '_3_d2', '_4_d1', '_5_d1'];
$pages = array_merge($ids('page1'), $ids('page2'), $ids('page3'));
$checks = [
    'fractional dates, equal-date IDs, natural order, NULL-last and split parents' => $ids('all') === $expected,
    'sorting precedes pagination across batches' => $ids('page1') === array_slice($expected, 0, 3),
    'complete pagination without duplicates or omissions' => $pages === $expected && count(array_unique($pages)) === 8,
    'dated/undated page boundary' => $ids('boundary') === ['_3_d2', '_4_d1', '_5_d1'],
    'exact total includes undated occurrences' => (string)($xml->xpath('//all/results/@total')[0] ?? '') === '8',
    'optional total omitted on later pages' => count($xml->xpath('//page2/results/@total')) === 0,
    'page-only contexts' => count($xml->xpath('//page1/results/result')) === 3,
    'repeated searches deterministic' => $ids('repeated') === $expected,
    'native corpus order unchanged' => $ids('native') === ['_5_d1', '_3_d9', '_3_d2', '_4_d1', '_1_d9', '_1_d2', '_2_d1', '_192-11a_d1'],
    'lemma/POS/text restrictions preserved' => $ids('restricted') === ['_3_d9', '_3_d2', '_4_d1'],
    'high-frequency dated/undated boundary and exact total' => (string)($xml->xpath('//highboundary/results/@total')[0] ?? '') === '10005' && $ids('highboundary') === array_merge(['_9001_d5999', '_9001_d6000'], array_map(static fn(int $position): string => '_9002_d' . $position, range(1, 8))),
    'high-frequency final page without a total request' => $ids('hightail') === array_map(static fn(int $position): string => '_9002_d' . $position, range(4001, 4005)),
];
foreach ($checks as $name => $passed) {
    echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}
if (in_array(false, $checks, true)) {
    echo substr((string)$body, 0, 8000), PHP_EOL;
}
exit(in_array(false, $checks, true) ? 1 : 0);
