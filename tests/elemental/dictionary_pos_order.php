<?php

declare(strict_types=1);

require __DIR__ . '/../../includes/passwords.php';
require __DIR__ . '/../bootstrap.php';

$collectionName = 'meanma_dictionary_pos_test_' . bin2hex(random_bytes(6));
if (!preg_match('/^meanma_dictionary_pos_test_[a-f0-9]{12}$/', $collectionName)) {
    throw new RuntimeException('Invalid isolated fixture collection');
}
$collection = '/db/' . $collectionName;
$request = static function (string $query): SimpleXMLElement {
    $handle = curl_init('http://localhost:8080/exist/rest/db');
    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD => EXIST_USER . ':' . EXIST_PASSWORD,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/xml'],
        CURLOPT_POSTFIELDS => '<query xmlns="http://exist.sourceforge.net/NS/exist"><text><![CDATA[' . $query . ']]></text></query>',
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 15,
    ]);
    $body = curl_exec($handle);
    if ($body === false || curl_getinfo($handle, CURLINFO_HTTP_CODE) !== 200) {
        throw new RuntimeException('Isolated POS fixture failed: ' . curl_error($handle) . ' ' . substr((string)$body, 0, 1200));
    }
    $xml = simplexml_load_string($body);
    if ($xml === false) {
        throw new RuntimeException('Invalid POS fixture response');
    }
    return $xml;
};
$created = false;

try {
    $request('if (xmldb:collection-available("' . $collection . '")) then error((), "Refusing to reuse a fixture collection") else xmldb:create-collection("/db", "' . $collectionName . '")');
    $created = true;
    $request('xmldb:store("' . $collection . '", "fixture.xml", ' . <<<'XQUERY'
<corpus xmlns="https://dasg.ac.uk/corpus/">
  <text ref="_5"><p><w wid="_5_d1" lemma="facal" pos="n">facal</w></p></text>
  <text ref="_3"><p><w wid="_3_d9" lemma="facal" pos="n">facal</w><w wid="_3_d2" lemma="facal" pos="n">facal</w><w wid="_3_d8" lemma="facal" pos="v">facal</w></p></text>
  <text ref="_4"><p><w wid="_4_d1" lemma="facal" pos="n">facal</w></p></text>
  <text ref="_1"><p><w wid="_1_d9" lemma="facal" pos="n">facal</w><w wid="_1_d2" lemma="facal" pos="n">facal</w></p></text>
  <text ref="_2"><p><w wid="_2_d1" lemma="facal" pos="n">facal</w></p></text>
  <text ref="_192-11a"><p><w wid="_192-11a_d1" lemma="facal" pos="n">facal</w></p></text>
</corpus>
XQUERY
        . ')');

    $database = new PDO('sqlite::memory:');
    $database->exec('CREATE TABLE text (id INTEGER PRIMARY KEY, date NUMERIC NULL)');
    $database->exec('INSERT INTO text (id,date) VALUES (1,1870.5),(2,1870.0),(3,1870.5),(4,NULL),(5,NULL),(192,1830.5)');
    $projection = (new \models\searchchronology($database))->projection();
    $module = file_get_contents(__DIR__ . '/../../elemental/meanma.xqm');
    $main = str_replace('module namespace ma =', 'declare namespace ma =', $module);
    $main = str_replace('at "http-status-codes.xqm"', 'at "xmldb:exist:///db/apps/meanma/modules/http-status-codes.xqm"', $main);
    $main = str_replace(['fn:collection($ma:data-collection-path)', 'collection($ma:data-collection-path)'], '$fixture', $main);
    $main = str_replace('declare %private variable $ma:api-version', 'declare variable $fixture := doc("' . $collection . '/fixture.xml");' . "\n" . 'declare %private variable $ma:api-version', $main);
    $search = static function (int $start, int $limit, string $order = 'chronological', string $total = 'true', string $text = '', string $pos = 'n') use ($projection): string {
        return '{ma:search-word-json((), "facal", "' . $pos . '", "' . $text . '", "0", "false", "false", "' . $start . '", "' . $limit . '", "' . $total . '", "' . $order . '", "' . implode(',', $projection['chronology']) . '", "' . implode(',', $projection['undated']) . '")}';
    };
    $query = $main . "\n<checks>" .
        '<all>' . $search(1, 20) . '</all>' .
        '<page1>' . $search(1, 3) . '</page1>' .
        '<page2>' . $search(4, 3, 'chronological', 'false') . '</page2>' .
        '<page3>' . $search(7, 3, 'chronological', 'false') . '</page3>' .
        '<native>' . $search(1, 20, 'native') . '</native>' .
        '<nativepage2>' . $search(4, 3, 'native', 'false') . '</nativepage2>' .
        '<repeated>' . $search(1, 20) . '</repeated>' .
        '<restricted>' . $search(1, 20, 'chronological', 'true', '_3,_4') . '</restricted>' .
        '<multiplepos>' . $search(1, 20, 'chronological', 'true', '', 'n,v') . '</multiplepos>' .
        '</checks>';
    $xml = $request($query);
    $xml->registerXPathNamespace('c', 'https://dasg.ac.uk/corpus/');
    $ids = static fn(string $section): array => array_map('strval', $xml->xpath('//' . $section . '//c:w[@match="true"]/@wid'));
    $expected = ['_192-11a_d1', '_2_d1', '_1_d9', '_1_d2', '_3_d9', '_3_d2', '_4_d1', '_5_d1'];
    $native = ['_5_d1', '_3_d9', '_3_d2', '_4_d1', '_1_d9', '_1_d2', '_2_d1', '_192-11a_d1'];
    $pages = array_merge($ids('page1'), $ids('page2'), $ids('page3'));
    $checks = [
        'persistent POS-filtered matches retain full chronological order' => $ids('all') === $expected,
        'fractional dates and equal-date text IDs precede undated texts' => $ids('page1') === array_slice($expected, 0, 3),
        'natural occurrence order is not numeric occurrence-ID sorting' => array_slice($ids('all'), 2, 4) === ['_1_d9', '_1_d2', '_3_d9', '_3_d2'],
        'ordering precedes lazy group pagination' => $pages === $expected,
        'complete pagination has no duplicates or omissions' => count(array_unique($pages)) === 8 && $pages === $expected,
        'NULL-dated final page is preserved' => $ids('page3') === ['_4_d1', '_5_d1'],
        'exact count includes all dated and undated matches' => (string)($xml->xpath('//all/results/@total')[0] ?? '') === '8',
        'later-page total remains optional' => count($xml->xpath('//page2/results/@total')) === 0,
        'native POS-filtered order remains available' => $ids('native') === $native,
        'native pagination preserves native order' => $ids('nativepage2') === array_slice($native, 3, 3),
        'switching modes and repeating chronology is deterministic' => $ids('repeated') === $expected,
        'head-form POS and text restrictions remain active' => $ids('restricted') === ['_3_d9', '_3_d2', '_4_d1'],
        'multiple POS values preserve chronology and natural order' => $ids('multiplepos') === array_merge(array_slice($expected, 0, 6), ['_3_d8'], array_slice($expected, 6)),
        'split-document parent mapping is retained' => $ids('all')[0] === '_192-11a_d1',
    ];
    foreach ($checks as $name => $passed) {
        echo ($passed ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    }
    $passed = !in_array(false, $checks, true);
} finally {
    if ($created) {
        $request('xmldb:remove("' . $collection . '")');
        echo 'CLEANED isolated fixture collection ' . $collection . PHP_EOL;
    }
}
exit($passed ? 0 : 1);
