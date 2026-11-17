<?php

namespace models;

use DomainException;
use RuntimeException;

class frequency
{
    private string $apiOrigin;

    public function __construct(?string $apiOrigin = null)
    {
        $configuredOrigin = $apiOrigin ?? getenv('MEANMA_FREQUENCY_API_ORIGIN');
        $this->apiOrigin = rtrim($configuredOrigin ?: 'http://localhost:8080/exist/restxq', '/');
    }

    /** @return array{type:string,pos:string,min:int,max:?int,order:string} */
    public static function normalizeFilters(array $params): array
    {
        foreach (['type', 'pos', 'min', 'max', 'order'] as $name) {
            if (isset($params[$name]) && !is_scalar($params[$name])) {
                throw new DomainException('Invalid frequency filters.');
            }
        }

        $type = (string) ($params['type'] ?? 'lemma');
        if (!in_array($type, ['lemma', 'word-form'], true)) {
            throw new DomainException('Invalid frequency type.');
        }
        $order = (string) ($params['order'] ?? 'desc');
        if (!in_array($order, ['asc', 'desc'], true)) {
            throw new DomainException('Invalid frequency order.');
        }
        $pos = trim((string) ($params['pos'] ?? ''));
        if ($pos !== '' && !preg_match('/\A[\p{L}\p{N}_.-]{1,32}\z/u', $pos)) {
            throw new DomainException('Invalid part-of-speech filter.');
        }
        $min = self::positiveInteger($params['min'] ?? 1, 'minimum frequency');
        $max = ($params['max'] ?? '') === ''
            ? null
            : self::positiveInteger($params['max'], 'maximum frequency');
        if ($max !== null && $max < $min) {
            throw new DomainException('Maximum frequency must be greater than or equal to minimum frequency.');
        }

        return compact('type', 'pos', 'min', 'max', 'order');
    }

    private static function positiveInteger(mixed $value, string $label): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($number === false || !preg_match('/\A[1-9][0-9]*\z/', (string) $value)) {
            throw new DomainException('Invalid ' . $label . '.');
        }
        return $number;
    }

    /** @return array{type:string,query:array<string,int|string>} */
    public static function normalizeRequestParameters(array $params = []): array
    {
        // An omitted or blank minimum on the list uses Elemental's default of one.
        if (($params['min'] ?? null) === '') {
            unset($params['min']);
        }
        $filters = self::normalizeFilters($params);
        $page = [];
        foreach (['start' => 1, 'limit' => 50] as $name => $default) {
            $value = filter_var($params[$name] ?? $default, FILTER_VALIDATE_INT);
            if ($value === false) {
                throw new DomainException("Invalid frequency $name.");
            }
            $page[$name] = max(1, $value);
        }

        $query = [];
        if ($filters['pos'] !== '') {
            $query['pos'] = $filters['pos'];
        }
        if (isset($params['min'])) {
            $query['min'] = $filters['min'];
        }
        if ($filters['max'] !== null) {
            $query['max'] = $filters['max'];
        }
        $query['start'] = $page['start'];
        $query['limit'] = min(500, $page['limit']);
        $query['order'] = $filters['order'];

        return ['type' => $filters['type'], 'query' => $query];
    }

    public static function requestDeadline(): ?float
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit <= 0) {
            return null;
        }
        $elapsed = microtime(true) - ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));

        // Leave time to finish the HTTP response and clean up temporary files.
        return hrtime(true) / 1e9 + max(0, $limit - $elapsed - 2);
    }

    public function getResults(array $params = [], ?float $deadline = null): array
    {
        $request = self::normalizeRequestParameters($params);
        $type = $request['type'];
        $timeout = $deadline === null ? 20000 : min(20000, (int) (($deadline - hrtime(true) / 1e9) * 1000));
        if ($timeout <= 0) {
            throw new RuntimeException('The frequency request timed out.', 504);
        }

        $url = $this->apiOrigin . '/frequency/' . $type . '?' . http_build_query($request['query']);
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => EXIST_USER . ':' . EXIST_PASSWORD,
            CURLOPT_CONNECTTIMEOUT_MS => min(3000, $timeout),
            CURLOPT_TIMEOUT_MS => $timeout,
        ]);
        $response = curl_exec($curl);
        if ($response === false) {
            if (curl_errno($curl) === CURLE_OPERATION_TIMEDOUT) {
                throw new RuntimeException('The frequency request timed out.', 504);
            }
            throw new RuntimeException('Unable to contact the frequency service.', 502);
        }
        if (curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new RuntimeException('The frequency service returned an error.', 502);
        }

        $xml = @simplexml_load_string($response, options: LIBXML_NONET);
        if ($xml === false || $xml->getName() !== 'frequency-results' || !isset($xml['total'], $xml['start'], $xml['limit'])) {
            throw new RuntimeException('The frequency service returned an invalid response.', 502);
        }

        $rows = [];
        foreach ($xml->entry as $entry) {
            $row = [
                'term' => (string) $entry[$type],
                'frequency' => (int) $entry['frequency'],
            ];
            if (!empty($params['include_pos_counts'])) {
                $row['pos_counts'] = [];
                foreach ($entry->pos as $pos) {
                    $row['pos_counts'][(string) $pos['value']] = (int) $pos['count'];
                }
            }
            $rows[] = $row;
        }

        return [
            'error' => null,
            'type' => $type,
            'total' => (int) $xml['total'],
            'start' => (int) $xml['start'],
            'limit' => (int) $xml['limit'],
            'order' => (string) $xml['order'],
            'min' => (int) $xml['min'],
            'max' => isset($xml['max']) ? (int) $xml['max'] : null,
            'pos' => (string) $xml['pos'],
            'generated' => (string) $xml['generated'],
            'rows' => $rows,
        ];
    }
}
