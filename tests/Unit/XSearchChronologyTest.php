<?php

declare(strict_types=1);

namespace Tests\Unit;

use models\xsearch;
use PDO;
use PHPUnit\Framework\TestCase;

final class XSearchChronologyTest extends TestCase
{
    public function testWordSearchDefaultsToChronologicalOrder(): void
    {
        $database = new PDO('sqlite::memory:');
        $database->exec('CREATE TABLE text (id INTEGER PRIMARY KEY, date NUMERIC NULL)');
        $database->exec('INSERT INTO text (id, date) VALUES (2, NULL), (1, 1800.5)');
        $search = $this->capturingSearch($database);

        $search->getResults(['q' => 'facal', 'mode' => 'word-form']);
        parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);

        self::assertSame('chronological', $query['order']);
        self::assertSame('_1,_2', $query['chronology']);
        self::assertSame('_2', $query['undated']);
        self::assertSame('1', $query['start']);
    }

    public function testDictionaryFormLookupDoesNotRequireChronology(): void
    {
        $search = $this->capturingSearch();
        $search->getResults(['q' => 'facal', 'mode' => 'head-form', 'order' => 'chronological'], 'xforms');
        parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);

        self::assertArrayNotHasKey('chronology', $query);
        self::assertArrayNotHasKey('include-texts', $query);
    }

    public function testDictionaryChronologyRequestsOnlyTextSummariesAndOrdersAllForms(): void
    {
        $database = new PDO('sqlite::memory:');
        $database->exec('CREATE TABLE text (id INTEGER PRIMARY KEY, date NUMERIC NULL)');
        $database->exec('INSERT INTO text (id, date) VALUES (1, 1800.5), (2, 1800.0), (3, NULL)');
        $search = $this->capturingSearch($database);
        $search->response = '{"form":[{"word-form":"late","count":5,"text-ids":"_1,_3"},{"word-form":"early","count":2,"text-ids":"_2"}]}';
        $result = $search->getResults(['q' => 'facal', 'mode' => 'head-form', 'dictionary-order' => 'chronological'], 'xforms');
        parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);

        self::assertSame('true', $query['include-texts']);
        self::assertArrayNotHasKey('chronology', $query);
        self::assertSame(['early', 'late'], array_column($result['form'], 'word-form'));
    }

    public function testDictionaryDefaultsToMostFrequentWithoutMetadata(): void
    {
        $search = $this->capturingSearch();
        $search->response = '{"form":[{"word-form":"low","count":1},{"word-form":"high","count":5}]}';
        $params = ['q' => 'facal', 'mode' => 'head-form'];

        self::assertSame(['high', 'low'], array_column($search->getResults($params, 'xforms')['form'], 'word-form'));
        self::assertSame(['low', 'high'], array_column($search->getResults($params + ['dictionary-order' => 'asc'], 'xforms')['form'], 'word-form'));
    }

    public function testNativeOrderDoesNotSendChronologyProjection(): void
    {
        $search = $this->capturingSearch();
        $search->getResults(['q' => 'facal', 'mode' => 'word-form', 'order' => 'native']);

        parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);

        self::assertSame('native', $query['order']);
        self::assertArrayNotHasKey('chronology', $query);
    }

    public function testNativeOrderIsPreservedOnLaterPages(): void
    {
        $search = $this->capturingSearch();
        $search->getResults(['q' => 'facal', 'mode' => 'word-form', 'order' => 'native', 'start' => 21]);
        parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);

        self::assertSame('native', $query['order']);
        self::assertSame('21', $query['start']);
    }

    public function testChronologicalOrderSendsMysqlProjectionAndExistingFilters(): void
    {
        $database = new PDO('sqlite::memory:');
        $database->exec(
            "CREATE TABLE text (id INTEGER PRIMARY KEY, date NUMERIC NULL, add_to_corpus TEXT NOT NULL DEFAULT 'y')"
        );
        $database->exec("INSERT INTO text (id, date) VALUES (20, NULL), (10, 1800.0)");

        $search = $this->capturingSearch($database);
        $search->getResults([
            'q' => 'facal',
            'mode' => 'head-form',
            'head-form' => 'facal',
            'pos' => 'noun',
            'text' => '_20,_10',
            'start' => 11,
            'limit' => 25,
            'include-total' => 'true',
            'order' => 'chronological',
        ]);

        parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);

        self::assertSame('chronological', $query['order']);
        self::assertSame('_10,_20', $query['chronology']);
        self::assertSame('_20', $query['undated']);
        self::assertStringNotContainsString('%2C', $search->requestedUrl);
        self::assertSame('_20,_10', $query['text']);
        self::assertSame('facal', $query['head-form']);
        self::assertSame('noun', $query['pos']);
        self::assertSame('11', $query['start']);
        self::assertSame('25', $query['limit']);
        self::assertSame('true', $query['include-total']);
    }

    public function testDictionaryOccurrencePagesReuseChronologyAndPreserveFiltersAndCounts(): void
    {
        $database = new PDO('sqlite::memory:');
        $database->exec('CREATE TABLE text (id INTEGER PRIMARY KEY, date NUMERIC NULL)');
        $database->exec('INSERT INTO text (id, date) VALUES (3, 1870.5), (1, 1870.5), (2, 1870.0), (4, NULL)');
        $search = $this->capturingSearch($database);
        $search->response = '{"count":1,"total":10005,"result":[{"lg":{"w":{"wid":"_4_d1","match":"true","#text":"facal","lemma":"facal","pos":"n"}}}]}';

        $result = json_decode($search->getResults([
            'q' => 'facal', 'mode' => 'word-form', 'head-form' => 'facal', 'pos' => 'n',
            'text' => '_4,_3,_2,_1', 'order' => 'chronological',
            'start' => 10001, 'limit' => 10, 'include-total' => 'false',
        ]), true);
        parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);

        self::assertSame('chronological', $query['order']);
        self::assertSame('_2,_1,_3,_4', $query['chronology']);
        self::assertSame('_4', $query['undated']);
        self::assertSame('facal', $query['word-form']);
        self::assertSame('facal', $query['head-form']);
        self::assertSame('n', $query['pos']);
        self::assertSame('_4,_3,_2,_1', $query['text']);
        self::assertSame('10001', $query['start']);
        self::assertSame('false', $query['include-total']);
        self::assertSame(10005, $result['total']);
        self::assertSame('_4_d1', $result['rows'][0]['id']);
        self::assertSame('facal', $result['rows'][0]['lemma']);
    }

    public function testSingleOccurrenceOnFinalPageIsNotDropped(): void
    {
        $search = $this->capturingSearch();
        $search->response = '{"count":1,"total":5,"result":{"lg":{"w":{"wid":"_401015_d30236","match":"true","#text":"adhaill","lemma":"adhall","pos":"n"}}}}';
        $result = json_decode($search->getResults([
            'q' => 'adhaill', 'mode' => 'word-form', 'head-form' => 'adhall', 'pos' => 'n',
            'order' => 'native', 'start' => 5, 'limit' => 2, 'include-total' => 'false',
        ]), true);

        self::assertSame(1, $result['count']);
        self::assertSame(5, $result['total']);
        self::assertCount(1, $result['rows']);
        self::assertSame('_401015_d30236', $result['rows'][0]['id']);
        self::assertSame('adhaill', $result['rows'][0]['match']);
    }

    public function testDictionaryModeSwitchesAndPagesPreserveRequestedOrderAndReturnedSequence(): void
    {
        $database = new PDO('sqlite::memory:');
        $database->exec('CREATE TABLE text (id INTEGER PRIMARY KEY, date NUMERIC NULL)');
        $database->exec('INSERT INTO text (id,date) VALUES (1,1870.5),(2,1870.0),(3,1870.5),(4,NULL)');
        $search = $this->capturingSearch($database);
        $cases = [
            ['chronological', 1, ['_2_d1', '_1_d9']],
            ['chronological', 3, ['_3_d1', '_4_d1']],
            ['native', 1, ['_4_d1', '_1_d9']],
            ['native', 3, ['_3_d1', '_2_d1']],
            ['chronological', 1, ['_2_d1', '_1_d9']],
        ];

        foreach ($cases as [$order, $start, $ids]) {
            $search->response = json_encode([
                'count' => 2,
                'total' => 4,
                'result' => array_map(static fn(string $id): array => ['lg' => ['w' => [
                    'wid' => $id, 'match' => 'true', '#text' => 'craoibhe', 'lemma' => 'craobh', 'pos' => 'n',
                ]]], $ids),
            ]);
            $result = json_decode($search->getResults([
                'q' => 'craoibhe', 'mode' => 'word-form', 'head-form' => 'craobh', 'pos' => 'n',
                'text' => '_4,_3,_2,_1', 'order' => $order, 'start' => $start, 'limit' => 2,
            ]), true);
            parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);

            self::assertSame($order, $query['order']);
            self::assertSame((string)$start, $query['start']);
            self::assertSame('2', $query['limit']);
            self::assertSame('craoibhe', $query['word-form']);
            self::assertSame('craobh', $query['head-form']);
            self::assertSame('n', $query['pos']);
            self::assertSame('_4,_3,_2,_1', $query['text']);
            self::assertSame($ids, array_column($result['rows'], 'id'));
            self::assertSame(4, $result['total']);
            if ($order === 'chronological') {
                self::assertSame('_2,_1,_3,_4', $query['chronology']);
                self::assertSame('_4', $query['undated']);
            } else {
                self::assertArrayNotHasKey('chronology', $query);
                self::assertArrayNotHasKey('undated', $query);
            }
        }
    }

    public function testExactChildUsesExistingElementalProtocolAcrossPages(): void
    {
        // There is deliberately no MySQL connection for this child request.
        $search = $this->capturingSearch();
        $search->response = '{"total":4,"result":{"lg":{"w":[{"wid":"_268-2_d9","match":"true","#text":"facal"},{"wid":"_268_d10","#text":"eile"}]}}}';

        foreach (['chronological', 'native'] as $order) {
            $result = json_decode($search->getResults([
                'q' => 'facal', 'mode' => 'head-form', 'text' => '_268-2', 'order' => $order,
                'start' => 4, 'limit' => 1, 'include-total' => 'true',
            ]), true);
            parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);
            self::assertSame('_268-2', $query['text']);
            self::assertSame('native', $query['order']);
            self::assertSame('4', $query['start']);
            self::assertSame('1', $query['limit']);
            self::assertArrayNotHasKey('chronology', $query);
            self::assertSame('268-2', $result['rows'][0]['textid']);
            self::assertSame('_268-2_d9', $result['rows'][0]['id']);
            self::assertSame(4, $result['total']);
        }
    }

    public function testMixedChronologicalRequestFailsBeforeElementalTransport(): void
    {
        $search = $this->capturingSearch(new PDO('sqlite::memory:'));
        $result = json_decode($search->getResults([
            'q' => 'facal', 'mode' => 'head-form', 'text' => '_268,_268-2',
        ]), true);
        self::assertStringContainsString('until the text ID migration', $result['error']);
        self::assertSame('', $search->requestedUrl);
    }

    public function testMetadataSourceOnlyUsesMatchedWord(): void
    {
        $search = $this->capturingSearch();
        $search->response = '{"result":{"lg":{"w":[{"wid":"_9_d1","match":"true","#text":"facal"},{"wid":"_10_d1","#text":"eile"}]}}}';
        $result = json_decode($search->getResults(['q' => 'facal', 'mode' => 'head-form', 'order' => 'native']), true);
        self::assertSame('9', $result['rows'][0]['textid']);
    }

    public function testExplicitSourceOverridesTheLegacyWidPrefixOnASingletonPage(): void
    {
        $search = $this->capturingSearch();
        $search->response = '{"total":3,"result":{"text-ref":"_192-11a","lg":{"w":{"wid":"_192_d40","match":"true","#text":"facal"}}}}';
        $result = json_decode($search->getResults(['q' => 'facal', 'mode' => 'head-form', 'order' => 'native']), true);
        self::assertSame(3, $result['total']);
        self::assertSame(1, $result['count']);
        self::assertSame('192-11a', $result['rows'][0]['textid']);
        self::assertSame('_192_d40', $result['rows'][0]['id']);
    }

    public function testPairedContractSendsTheChildrenAndTheirOwnDates(): void
    {
        $prior = getenv('MEANMA_EXACT_TEXT_SEARCH');
        putenv('MEANMA_EXACT_TEXT_SEARCH=1');
        try {
            $db = new PDO('sqlite::memory:');
            $db->exec('CREATE TABLE text (id TEXT PRIMARY KEY, date NUMERIC NULL)');
            $db->exec("INSERT INTO text VALUES ('268',1800),('268-1',1799.5),('268-2',NULL),('268-10',1800)");
            $search = $this->capturingSearch($db);
            $search->response = '{"total":4,"result":{"text-ref":"_268-2","lg":{"w":{"wid":"_268_d4","match":"true","#text":"facal"}}}}';
            $result = json_decode($search->getResults([
                'q' => 'facal', 'mode' => 'head-form', 'text' => '_268,_268-1,_268-2,_268-10',
                'start' => 4, 'limit' => 1, 'include-total' => 'true',
            ]), true);
            parse_str((string)parse_url($search->requestedUrl, PHP_URL_QUERY), $query);
            self::assertSame('_268,_268-1,_268-2,_268-10', $query['text']);
            self::assertSame('_268-1,_268,_268-10,_268-2', $query['chronology']);
            self::assertSame('_268-2', $query['undated']);
            self::assertSame('chronological', $query['order']);
            self::assertSame('4', $query['start']);
            self::assertSame('268-2', $result['rows'][0]['textid']);
            self::assertSame(4, $result['total']);
            self::assertNull($search->requestedBody);
        } finally {
            putenv($prior === false ? 'MEANMA_EXACT_TEXT_SEARCH' : 'MEANMA_EXACT_TEXT_SEARCH=' . $prior);
        }
    }

    public function testOversizedRequestsUseTheSameParametersInAnXmlBody(): void
    {
        $prior = getenv('MEANMA_EXACT_TEXT_SEARCH');
        putenv('MEANMA_EXACT_TEXT_SEARCH=1');
        try {
            $search = $this->capturingSearch();
            $ids = array_map(static fn(int $id): string => '_268-' . $id, range(1, 1000));
            foreach (['word', 'xforms'] as $endpoint) {
                $search->getResults([
                    'q' => 'a&b', 'mode' => 'head-form', 'text' => implode(',', $ids), 'order' => 'native',
                ], $endpoint);
                self::assertStringEndsWith('/' . $endpoint, $search->requestedUrl);
                $body = simplexml_load_string($search->requestedBody);
                self::assertSame(implode(',', $ids), (string)$body['text']);
                self::assertSame('a&b', (string)$body['head-form']);
                self::assertSame('native', (string)$body['order']);
            }
        } finally {
            putenv($prior === false ? 'MEANMA_EXACT_TEXT_SEARCH' : 'MEANMA_EXACT_TEXT_SEARCH=' . $prior);
        }
    }

    public function testLegacyTransportKeepsTheExistingGetContract(): void
    {
        $prior = getenv('MEANMA_EXACT_TEXT_SEARCH');
        putenv('MEANMA_EXACT_TEXT_SEARCH');
        try {
            $search = $this->capturingSearch();
            $ids = array_map(static fn(int $id): string => '_' . $id, range(1000, 2050));
            $search->getResults(['q' => 'facal', 'mode' => 'head-form', 'text' => implode(',', $ids), 'order' => 'native']);
            self::assertGreaterThan(6000, strlen($search->requestedUrl));
            self::assertNull($search->requestedBody);
        } finally {
            putenv($prior === false ? 'MEANMA_EXACT_TEXT_SEARCH' : 'MEANMA_EXACT_TEXT_SEARCH=' . $prior);
        }
    }

    private function capturingSearch(?PDO $database = null): xsearch
    {
        return new class($database) extends xsearch {
            public string $requestedUrl = '';
            public ?string $requestedBody = null;
            public string $response = '{"result":[]}';

            protected function sendRequest(string $url, ?string $body = null): array
            {
                $this->requestedUrl = $url;
                $this->requestedBody = $body;

                return [$this->response, 200, ''];
            }
        };
    }
}
