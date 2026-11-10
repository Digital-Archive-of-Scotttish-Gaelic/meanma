<?php

namespace models;

use PDO;
use RuntimeException;

class xsearch
{
    private ?PDO $database = null;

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

        $response = $this->_getCurlResponse($params, $func);   //query eXist/Elemental and get the results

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
                if ($order === 'chronological' && $forms !== []) {
                    $database = $this->database ?? (new database())->getDatabaseHandle();
                    if (!$database instanceof PDO) {
                        throw new RuntimeException('Dictionary chronology could not read text metadata');
                    }
                    $projection = (new searchchronology($database))->projection($params['text'] ?? '');
                }
                $data['form'] = dictionaryorder::sort($forms, $order, $projection);
            } catch (RuntimeException $exception) {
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

                        if (preg_match('/_(\d+(?:-\d+)?)_/', $word['wid'], $matches)) {
                            $rows[$i]['textid'] = $matches[1];
                        }

                        if (($word['match'] ?? '') === 'true') {
                            // This is the matched word.
                            $match = true;

                            $rows[$i]['match'] =
                            $rows[$i]['wordform'] = $word['#text'] ?? '';

                            $rows[$i]['pos']   = $word['pos'] ?? '';
                            $rows[$i]['lemma'] = $word['lemma'] ?? '';
                            $rows[$i]['id']    = $word['wid'];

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

    private function _getCurlResponse($params, $func) {

        $baseUrl = 'http://localhost:8080/exist/restxq/' . $func;          // !! Note the change to 'wordx' here for non-context search !!
        $mode = ($params['mode'] != 'head-form') ? 'word-form' : 'head-form';
        $texts = (isset($params['text'])) ? $params['text'] : '';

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

        if ($func === 'word' && $order === 'chronological') {
            try {
                $database = $this->database ?? (new database())->getDatabaseHandle();
                if (!$database instanceof PDO) {
                    throw new RuntimeException('Chronological ordering could not read text metadata');
                }
                $projection = (new searchchronology($database))->projection($texts);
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

        [$response, $status, $error] = $this->sendRequest($url);

        if ($error !== '') {
            return json_encode(['error' => $error]);
        }

        if ($status !== 200) {
            return json_encode(['error' => "HTTP error $status"]);
        }

        return $response;
    }

    protected function sendRequest(string $url): array
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        // Optional: handle authentication
        curl_setopt($ch, CURLOPT_USERPWD, EXIST_USER . ":" . EXIST_PASSWORD);


        $response = curl_exec($ch);
        $error = curl_error($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return [(string)$response, (int)$status, $error];
    }
}
