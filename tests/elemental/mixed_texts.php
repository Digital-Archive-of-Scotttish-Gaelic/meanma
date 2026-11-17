<?php

declare(strict_types=1);

require __DIR__ . '/fixture.php';
require __DIR__ . '/../bootstrap.php';

$elemental = new ElementalFixture();
$version = $elemental->request('GET', '/restxq/version');
if ($version['status'] !== 200 || json_decode($version['body']) !== '1.4.0') {
    throw new RuntimeException('Install the 1.4.0 candidate on the marked disposable service.');
}

$checkCount = 0;
$check = static function (bool $passed, string $name) use (&$checkCount): void {
    ++$checkCount;
    if (!$passed) {
        throw new RuntimeException('FAIL ' . $name);
    }
    echo 'PASS ', $name, PHP_EOL;
};

$config = '/db/system/config/db/apps/meanma/data';
$data = '/db/apps/meanma/data';
if (trim((string)$elemental->query('exists(collection("' . $data . '")/*) or doc-available("' . $config . '/collection.xconf")')) !== 'false') {
    throw new RuntimeException('The candidate data and index collections must start empty.');
}

$testDatabase = new Tests\Support\TestDatabase();
$prior = getenv('MEANMA_EXACT_TEXT_SEARCH');
putenv('MEANMA_EXACT_TEXT_SEARCH=1');
$configCreated = false;
$fixtureStored = false;
try {
    $elemental->query('
        let $parents := fold-left(("db", "apps", "meanma", "data"), "/db/system/config",
            function($path, $name) {
                if (xmldb:collection-available($path || "/" || $name)) then $path || "/" || $name
                else xmldb:create-collection($path, $name)
            })
        return xmldb:store($parents, "collection.xconf",
            <collection xmlns="http://exist-db.org/collection-config/1.0">
                <index xmlns:c="https://dasg.ac.uk/corpus/"><lucene><text qname="c:w"/></lucene></index>
            </collection>)');
    $configCreated = true;

    $db = $testDatabase->connection();
    $db->exec('CREATE TABLE text (
        id VARCHAR(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin PRIMARY KEY, partOf VARCHAR(255),
        date DECIMAL(5,1), filepath VARCHAR(255)
    )');
    $insert = $db->prepare('INSERT INTO text (id, partOf, date) VALUES (?, ?, ?)');
    foreach ([
        ['192', null, '1550.5'], ['192-1', '192', null],
        ['9', null, '1800.5'], ['10', null, '1800.5'], ['268', null, '1800.5'],
        ['268-1', '268', '1800.5'], ['268-2', '268', '1799.5'], ['268-10', '268', null],
    ] as $row) {
        $insert->execute($row);
    }
    $mediumIds = range(1000, 1055);
    foreach (array_reverse($mediumIds) as $id) {
        $insert->execute([(string)$id, null, '1850.0']);
    }
    $db->exec("UPDATE text SET filepath=CONCAT(id,'.xml') WHERE id IN ('192','268')");
    $elemental->query('xmldb:store("' . $data . '", "mixed.xml", ' . <<<'XQUERY'
        <corpus xmlns="https://dasg.ac.uk/corpus/">
          <text ref="_367"><p><w wid="_367_d1" lemma="facal" pos="n">facal</w></p></text>
          <text ref="_268-10"><p><w wid="_268-10_d1" lemma="facal" pos="n">facal</w></p></text>
          <text ref="_268"><p><w wid="_268_d1" lemma="facal" pos="n">facal</w></p>
            <text ref="_268-2"><p><w wid="_268-2_d1" lemma="facal" pos="n">facal</w></p></text>
          </text>
          <text ref="_268-3"><p><w wid="_268-3_d1" lemma="facal" pos="n">facal</w></p></text>
          <text ref="_192-1"><p><w wid="_192_d76" lemma="facal" pos="n">facal</w></p></text>
          <text ref="_268-1"><p><w wid="_268-1_d9" lemma="facal" pos="n">facal</w>
            <w wid="_268-1_d2" lemma="facal" pos="v">facal</w>
            <w wid="_268-1_d1" lemma="facal" pos="n">facal</w></p></text>
          <text ref="_10"><p><w wid="_10_d1" lemma="facal" pos="n">facal</w></p></text>
          <text ref="_9"><p><w wid="_9_d1" lemma="facal" pos="n">facal</w></p></text>
          <text ref="_192-11a"><p><w wid="_192_d77" lemma="facal" pos="n">facal</w></p></text>
          {for $id in reverse(1000 to 1055) return <text ref="_{$id}"><p>{
            for $number in (9, 2, 1, 6, 3, 4, 7)
            return <w wid="_{$id}_d{$number}" lemma="teacsa" pos="{if ($number = 7) then "v" else "n"}">teacsa</w>
          }</p></text>}
        </corpus>
        XQUERY
        . ')');
    $fixtureStored = true;

    $projectionStart = hrtime(true);
    $projection = (new models\searchchronology($db, stringMetadataIds: true))->projection();
    $projectionMs = round((hrtime(true) - $projectionStart) / 1e6, 2);
    $chronology = implode(',', $projection['chronology']);
    $undated = implode(',', $projection['undated']);
    $scope = new models\corpussearchscope($db, stringMetadataIds: true);

    $client = new class($db, $elemental) extends models\xsearch {
        public array $lastRequest;
        public function __construct(PDO $db, private ElementalFixture $fixture)
        {
            parent::__construct($db);
        }
        protected function sendRequest(string $url, ?string $body = null): array
        {
            $path = substr($url, strlen('http://localhost:8080/exist'));
            $this->lastRequest = $this->fixture->request($body === null ? 'GET' : 'POST', $path, $body);
            return [$this->lastRequest['body'], $this->lastRequest['status'], ''];
        }
    };
    $search = static function (array $extra = []) use ($client): array {
        $response = json_decode($client->getResults($extra + [
            'q' => 'facal', 'mode' => 'word-form', 'head-form' => 'facal', 'pos' => 'n',
            'start' => 1, 'limit' => 20, 'include-total' => 'true',
        ]), true, flags: JSON_THROW_ON_ERROR);
        if (isset($response['error'])) {
            throw new RuntimeException($response['error'] . ' ' . substr($client->lastRequest['body'] ?? '', 0, 1000));
        }
        return $response;
    };
    $low = $search();
    $lowRequest = $client->lastRequest;
    $expected = ['_192_d77', '_268-2_d1', '_9_d1', '_10_d1', '_268_d1', '_268-1_d9', '_268-1_d1',
        '_192_d76', '_268-3_d1', '_268-10_d1', '_367_d1'];
    $check(array_column($low['rows'], 'id') === $expected, 'mixed exact chronology with indexed POS filtering');
    $check($low['total'] === 11, 'exact total includes NULL and missing sources');
    $check($low['rows'][0]['textid'] === '192-11a' && $low['rows'][7]['textid'] === '192-1',
        'legacy WID prefixes do not determine source and exact NULL takes priority');
    $check(array_column($search(['text' => '_268-2'])['rows'], 'id') === ['_268-2_d1'], 'child filter is exact');
    foreach (['native', 'chronological'] as $order) {
        $check(array_column($search(['text' => '_268', 'order' => $order])['rows'], 'id') === ['_268_d1'],
            $order . ' exact parent excludes nested texts outside the filter');
    }
    $family = implode(',', $scope->resolve('268', null));
    $check(array_column($search(['text' => $family])['rows'], 'id') === ['_268-2_d1', '_268_d1', '_268-1_d9', '_268-1_d1', '_268-10_d1'],
        'partOf scope includes independent children and transitional parent once');
    $check($scope->resolve('268', '1799-1800') === ['_268-2'], 'MySQL fractional date and family intersection');
    $check($scope->resolve('268-2', '1800-1801') === [], 'empty child date intersection');
    $check($scope->resolve('192-11a', '1550-1551') === ['_192-11a'], 'approved legacy date association in exact scope');

    $db->exec("UPDATE text SET filepath=NULL WHERE id='268'");
    $container = implode(',', $scope->resolve('268', null));
    $check(
        $container === '_268-1,_268-2,_268-10'
        && array_column($search(['text' => $container])['rows'], 'id') ===
            ['_268-2_d1', '_268-1_d9', '_268-1_d1', '_268-10_d1'],
        'metadata-only parent searches exact dated and NULL-dated children'
    );
    $db->exec("UPDATE text SET filepath='268.xml' WHERE id='268'");

    $summary = $client->getResults(['q' => 'facal', 'mode' => 'head-form', 'dictionary-order' => 'chronological'], 'xforms');
    $check(!isset($summary['error']) && (int)$summary['count'] === 12, 'dictionary group totals include all POS values');
    $noun = array_values(array_filter($summary['form'], static fn(array $form): bool => $form['pos'] === 'n'))[0];
    $check($noun['text-ids'] === '_9,_10,_192-1,_192-11a,_268,_268-1,_268-2,_268-3,_268-10,_367',
        'dictionary summary carries all distinct exact source references');

    $params = ['q' => 'teacsa', 'head-form' => 'teacsa', 'limit' => 3];
    $wanted = [];
    foreach ($mediumIds as $id) {
        foreach ([9, 2, 1, 6, 3, 4] as $number) {
            $wanted[] = '_' . $id . '_d' . $number;
        }
    }
    $medium = $search(['start' => 259, 'limit' => 12] + $params);
    $mediumRequest = $client->lastRequest;
    $check($medium['total'] === count($wanted) && array_column($medium['rows'], 'id') === array_slice($wanted, 258, 12),
        'deep indexed POS page crosses the 50-text batch boundary');
    $tail = $search(['start' => count($wanted)] + $params);
    $check($tail['count'] === 1 && $tail['rows'][0]['id'] === end($wanted) && $tail['total'] === count($wanted),
        'final singleton page survives actual Elemental JSON decoding');

    $large = implode(',', array_merge(explode(',', $family), array_map(static fn(int $id): string => '_3000-' . $id, range(1, 1000))));
    $oversized = $search(['text' => $large]);
    $postRequest = $client->lastRequest;
    $check($oversized['rows'] === $search(['text' => $family])['rows'] && $oversized['total'] === 5 && $postRequest['bodyBytes'] > 8192,
        'oversized chronological search uses the POST contract and preserves results');
    $bodySummary = $client->getResults(['q' => 'facal', 'mode' => 'head-form', 'text' => $large, 'dictionary-order' => 'chronological'], 'xforms');
    $check(!isset($bodySummary['error']) && (int)$bodySummary['count'] === 6 && $client->lastRequest['bodyBytes'] > 8192,
        'oversized dictionary summary uses POST and preserves exact scope');

    foreach (['_268-01', '_268-2,_268-2', '_268-2-1', '_268-2,'] as $invalid) {
        $bad = $elemental->request('GET', '/restxq/word?' . http_build_query([
            'head-form' => 'facal', 'order' => 'chronological', 'chronology' => $invalid,
        ]));
        $check($bad['status'] === 400, 'projection rejects ' . $invalid);
    }
    $numeric = $elemental->request('GET', '/restxq/word?' . http_build_query([
        'head-form' => 'facal', 'order' => 'chronological', 'chronology' => '_9,_10', 'text' => '_9,_10',
    ]));
    $numericResults = json_decode($numeric['body'], true, flags: JSON_THROW_ON_ERROR);
    $check($numeric['status'] === 200 && array_column($numericResults['result'], 'text-ref') === ['_9', '_10'],
        'numeric-only GET chronology remains compatible');
    $badSummary = $elemental->request('GET', '/restxq/xforms?head-form=facal&text=%2C');
    $check($badSummary['status'] === 400, 'malformed summary filter cannot become an unrestricted search');
    $empty = $elemental->request('POST', '/restxq/word',
        '<search head-form="facal" text="_268-3" order="chronological" chronology="" include-total="true"/>');
    $emptyResult = json_decode($empty['body'], true, flags: JSON_THROW_ON_ERROR);
    $check($empty['status'] === 200 && (int)$emptyResult['total'] === 1 && $emptyResult['result']['text-ref'] === '_268-3',
        'an explicit empty projection retains matching sources in the missing-metadata tail');

    $measure = static function (array $request): array {
        $response = json_decode($request['body'], true);
        unset($request['body'], $request['status']);
        foreach (['pre-processing-time', 'count-time', 'search-time', 'add-context-time', 'total', 'start', 'count'] as $key) {
            $request[$key] = $response[$key] ?? null;
        }
        return $request;
    };
    echo 'Metrics ', json_encode([
        'mysqlProjectionMs' => $projectionMs, 'projectionIds' => count($projection['chronology']),
        'projectionBytes' => strlen($chronology), 'undatedBytes' => strlen($undated),
        'low' => $measure($lowRequest), 'mediumDeep' => $measure($mediumRequest), 'oversized' => $measure($postRequest),
        'phpPeakMiB' => round(memory_get_peak_usage(true) / 1048576, 1),
    ], JSON_THROW_ON_ERROR), PHP_EOL;
    echo 'Mixed Elemental contract checks: ', $checkCount, PHP_EOL;
} finally {
    putenv($prior === false ? 'MEANMA_EXACT_TEXT_SEARCH' : 'MEANMA_EXACT_TEXT_SEARCH=' . $prior);
    $testDatabase->drop();
    if ($fixtureStored) {
        $elemental->query('xmldb:remove("' . $data . '", "mixed.xml")');
    }
    if ($configCreated) {
        $elemental->query('xmldb:remove("' . $config . '", "collection.xconf")');
    }
}
