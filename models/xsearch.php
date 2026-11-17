<?php

namespace models;

use InvalidArgumentException;
use PDO;
use RuntimeException;

class xsearch
{
    private const GET_TARGET_LIMIT = 6000;
    private ?PDO $database = null;

    public static function exactTextSearchEnabled(): bool
    {
        return getenv('MEANMA_EXACT_TEXT_SEARCH') === '1';
    }

    public function __construct($database = null, ...$legacyArguments)
    {
        $candidates = array_merge([$database], $legacyArguments);
        foreach ($candidates as $candidate) {
            if ($candidate instanceof PDO) {
                $this->database = $candidate;
                return;
            }

            if (is_object($candidate) && method_exists($candidate, 'getDatabaseHandle')) {
                $handle = $candidate->getDatabaseHandle();
                if ($handle instanceof PDO) {
                    $this->database = $handle;
                    return;
                }
            }
        }
    }

    public function getResults($params, $func='word') {
        $rows = [];
        $count = 0;
        $total = null;

        try {
            $filter = $params['text'] ?? '';
            if (!is_string($filter)) {
                throw new InvalidArgumentException('Invalid corpus text identifier.');
            }
            $textIds = textidentifier::filterIds($filter);
            $exact = self::exactTextSearchEnabled();
            $legacySingleChild = !$exact && count($textIds) === 1 && str_contains($textIds[0], '-');
            $response = $this->_getCurlResponse($params, $func, $textIds, $legacySingleChild, $exact);
        } catch (InvalidArgumentException $exception) {
            $error = ['error' => $exception->getMessage()];
            return $func === 'xforms' ? $error : json_encode($error);
        }

        $data = json_decode($response, true);

        if (!is_array($data)) {
            $error = ['error' => 'Invalid response from the corpus search service'];
            return $func === 'xforms' ? $error : json_encode($error);
        }

        if (isset($data['error'])) {
            return $func === 'xforms' ? ['error' => $data['error']] : json_encode(['error' => $data['error']]);
        }

        if (isset($data['total'])) {
            $total = (int)$data['total'];
        }

        // Dictionary view
        if ($func == 'xforms') {
            $order = dictionaryorder::normalize($params['dictionary-order'] ?? 'desc');
            $forms = $data['form'] ?? [];
            if (isset($forms['word-form'])) {
                $forms = [$forms];
            }
            try {
                $projection = [];
                if ($order === 'chronological' && $forms !== [] && !$legacySingleChild) {
                    $database = $this->database ?? (new database())->getDatabaseHandle();
                    if (!$database instanceof PDO) {
                        throw new RuntimeException('Dictionary chronology could not read text metadata');
                    }
                    $projection = (new searchchronology($database, stringMetadataIds: $exact))->projection($filter);
                }
                $data['form'] = dictionaryorder::sort($forms, $order, $projection);
            } catch (RuntimeException | InvalidArgumentException $exception) {
                return ['error' => $exception->getMessage()];
            }
            return $data;
        }

        //check for server errors
        // Decode, restructure, and return

        //This code for new wordx without context
        /*
                foreach ($data['result'] as $i => $result) {

                    $word = $result['w'];

                    preg_match('/_(\d+(?:-\d+)?)_/', $word['wid'], $matches);
                    $textId = $matches[1];;

                    $rows[$i]['tid'] = $textId;
                    $rows[$i]['filename'] = $textId . ".xml";

                    $rows[$i]['match'] = $rows[$i]['wordform'] = $word['#text'];
                    $rows[$i]['pos'] = $word['pos'];
                    $rows[$i]['lemma'] = $word['lemma'];
                    $rows[$i]['id'] = $word['wid'];
                }
        */

        //The following code for EB API with pre and post context
        /*if (is_array($data['result'])) {

            $count = count($data['result']);

            foreach ($data['result'] as $i => $result) {

                $match = false;
                foreach ($result['w'] as $word) {

                    preg_match('/_(\d+(?:-\d+)?)_/', $word['wid'], $matches);
                    $textId = $matches[1];;

                    $rows[$i]['textid'] = $textId;

                    if ($word['match'] === 'true') {        //this is the matched word
                        $match = true;
                        $rows[$i]['match'] = $rows[$i]['wordform'] = $word['#text'];
                        $rows[$i]['pos'] = $word['pos'];
                        $rows[$i]['lemma'] = $word['lemma'];
                        $rows[$i]['id'] = $word['wid'];
                        continue;
                    }
                    if ($match) {   // word has been matched so assemble post context
                        $rows[$i]['post'] .= $word['#text'] . ' ';
                    } else {
                        $rows[$i]['pre'] .= $word['#text'] . '  ';  //assemble pre context
                    }
                }
            }
        }
        */

        if (isset($data['result']) && is_array($data['result'])) {

            $results = isset($data['result']['lg']) ? [$data['result']] : $data['result'];
            $count = count($results);

            foreach ($results as $i => $result) {

                $match = false;

                // A result can contain one or more line groups.
                $lineGroups = $result['lg'] ?? [];

                // Normalise a single <lg> into an array of <lg>s.
                if (isset($lineGroups['w'])) {
                    $lineGroups = [$lineGroups];
                }

                foreach ($lineGroups as $lineGroup) {

                    if (!isset($lineGroup['w'])) {
                        continue;
                    }

                    $words = $lineGroup['w'];

                    // Normalise a single <w> into an array of <w>s.
                    if (isset($words['#text'])) {
                        $words = [$words];
                    }

                    foreach ($words as $word) {

                        if (!isset($word['wid'])) {
                            continue;
                        }

                        if (($word['match'] ?? '') === 'true') {
                            // This is the matched word.
                            $match = true;

                            $rows[$i]['match'] =
                            $rows[$i]['wordform'] = $word['#text'] ?? '';

                            $rows[$i]['pos']   = $word['pos'] ?? '';
                            $rows[$i]['lemma'] = $word['lemma'] ?? '';
                            $rows[$i]['id']    = $word['wid'];
                            if (array_key_exists('text-ref', $result)) {
                                try {
                                    if (!is_string($result['text-ref']) || !str_starts_with($result['text-ref'], '_')) {
                                        throw new InvalidArgumentException();
                                    }
                                    $rows[$i]['textid'] = textidentifier::fromCorpusRef($result['text-ref']);
                                } catch (InvalidArgumentException) {
                                    return json_encode(['error' => 'Invalid source text reference from the corpus search service']);
                                }
                            } elseif ($exact) {
                                return json_encode(['error' => 'The corpus search service did not supply a source text reference']);
                            } elseif ($legacySingleChild) {
                                $rows[$i]['textid'] = $textIds[0]; // The requested document is exact.
                            } elseif (preg_match('/\A_([^_]+)_/', $word['wid'], $matches)) {
                                try {
                                    $rows[$i]['textid'] = textidentifier::fromCorpusRef($matches[1]);
                                } catch (InvalidArgumentException) {
                                    // Some legacy WIDs carry no usable text identifier.
                                }
                            }

                            continue;
                        }

                        if ($match) {
                            $rows[$i]['post'] =
                                ($rows[$i]['post'] ?? '') .
                                ($word['#text'] ?? '') . ' ';
                        } else {
                            $rows[$i]['pre'] =
                                ($rows[$i]['pre'] ?? '') .
                                ($word['#text'] ?? '') . ' ';
                        }
                    }
                }
            }
        }


        return json_encode([
            'total' => $total ?? $count,
            'count' => $count,
            'rows' => $rows
        ]);
    }

    private function _getCurlResponse($params, $func, array $textIds, bool $legacySingleChild, bool $exact) {

        $baseUrl = 'http://localhost:8080/exist/restxq/' . $func;          // !! Note the change to 'wordx' here for non-context search !!
        $mode = ($params['mode'] ?? '') !== 'head-form' ? 'word-form' : 'head-form';
        $texts = implode(',', array_map(static fn(string $id): string => '_' . $id, $textIds));

        $start = isset($params['start'])
            ? max(1, (int)$params['start'])
            : 1;

        $limit = isset($params['limit'])
            ? max(1, min(100, (int)$params['limit']))
            : 10;

        $includeTotal =
            !empty($params['include-total']) &&
            $params['include-total'] === 'true';

        $order = (string)($params['order'] ?? ($func === 'word' ? 'chronological' : 'native'));
        if (!in_array($order, ['native', 'chronological'], true)) {
            return json_encode(['error' => 'Unsupported search order']);
        }

        $curlData = [
            $mode => $params['q'],
            'text' => $texts,
            'start' => $start,
            'limit' => $limit,
            'include-total' => $includeTotal ? 'true' : 'false',
            'order' => $order
        ];

        if ($func === 'xforms' && dictionaryorder::normalize($params['dictionary-order'] ?? 'desc') === 'chronological') {
            $curlData['include-texts'] = 'true';
        }

        if ($func === 'word' && $order === 'chronological' && $legacySingleChild) {
            // A single exact document already has its natural occurrence order.
            // The installed chronological endpoint would substitute the parent.
            $curlData['order'] = 'native';
        } elseif ($func === 'word' && $order === 'chronological') {
            try {
                $database = $this->database ?? (new database())->getDatabaseHandle();
                if (!$database instanceof PDO) {
                    throw new RuntimeException('Chronological ordering could not read text metadata');
                }
                $projection = (new searchchronology($database, stringMetadataIds: $exact))->projection($texts);
                $curlData['chronology'] = implode(',', $projection['chronology']);
                $curlData['undated'] = implode(',', $projection['undated']);
            } catch (RuntimeException $exception) {
                return json_encode(['error' => $exception->getMessage()]);
            }
        }

        // Dictionary-view citation requests need to retain both the
        // head-form and POS restriction in addition to the surface form.
        if (!empty($params['head-form'])) {
            $curlData['head-form'] = $params['head-form'];
        }

        if (isset($params['pos']) && $params['pos'] !== '') {
            $curlData['pos'] = $params['pos'];
        }

        $curlParams = str_replace('%2C', ',', http_build_query($curlData));

        $url = $baseUrl . '?' . $curlParams;
        $body = null;
        if ($exact && strlen($url) > self::GET_TARGET_LIMIT) {
            $writer = new \XMLWriter();
            $writer->openMemory();
            $writer->startElement('search');
            foreach ($curlData as $name => $value) {
                if (!is_scalar($value)) {
                    throw new InvalidArgumentException('Invalid corpus search parameter.');
                }
                $writer->writeAttribute($name, (string)$value);
            }
            $writer->endElement();
            $body = $writer->outputMemory();
            $url = $baseUrl;
        }

        [$response, $status, $error] = $this->sendRequest($url, $body);

        if ($error !== '') {
            return json_encode(['error' => $error]);
        }

        if ($status !== 200) {
            return json_encode(['error' => "HTTP error $status"]);
        }

        return $response;
    }

    protected function sendRequest(string $url, ?string $body = null): array
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $headers = ['Accept: application/json'];
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            $headers[] = 'Content-Type: application/xml';
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        // Optional: handle authentication
        curl_setopt($ch, CURLOPT_USERPWD, EXIST_USER . ":" . EXIST_PASSWORD);


        $response = curl_exec($ch);
        $error = curl_error($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return [(string)$response, (int)$status, $error];
    }
}
