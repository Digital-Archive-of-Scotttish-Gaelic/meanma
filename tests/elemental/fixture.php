<?php

declare(strict_types=1);

final class ElementalFixture
{
    private string $base;

    public function __construct()
    {
        $base = getenv('MEANMA_TEST_ELEMENTAL_URL');
        $token = getenv('MEANMA_TEST_ELEMENTAL_TOKEN');
        if (!is_string($base) || !preg_match('~\Ahttp://127\.0\.0\.1:([1-9][0-9]{3,4})/exist\z~', $base, $matches)
            || (int)$matches[1] > 65535 || in_array($matches[1], ['8080', '8443'], true) || !$token) {
            throw new RuntimeException('A marked disposable Elemental service on a nondefault loopback port is required.');
        }
        $this->base = $base;
        $response = $this->request('GET', '/rest/db/meanma-disposable-fixture.xml', accept: 'application/xml');
        $marker = $response['status'] === 200 ? @simplexml_load_string($response['body'], options: LIBXML_NONET) : false;
        if ($marker === false || $marker->getName() !== 'meanma-disposable' || !hash_equals($token, (string)$marker['token'])) {
            throw new RuntimeException('The disposable Elemental marker did not match. No fixture changes were made.');
        }
    }

    public function request(string $method, string $path, ?string $body = null, string $accept = 'application/json'): array
    {
        $headers = ['Accept: ' . $accept];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/xml';
        }
        $handle = curl_init($this->base . $path);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => getenv('MEANMA_TEST_ELEMENTAL_AUTH') ?: 'admin:',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROXY => '',
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $response = curl_exec($handle);
        if ($response === false) {
            throw new RuntimeException('Disposable Elemental request failed: ' . curl_error($handle));
        }
        return [
            'status' => curl_getinfo($handle, CURLINFO_HTTP_CODE),
            'body' => $response,
            'ms' => round(curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000, 2),
            'targetBytes' => strlen('/exist' . $path),
            'bodyBytes' => strlen($body ?? ''),
        ];
    }

    public function query(string $xquery): SimpleXMLElement
    {
        $body = '<query xmlns="http://exist.sourceforge.net/NS/exist"><text><![CDATA['
            . str_replace(']]>', ']]]]><![CDATA[>', $xquery) . ']]></text></query>';
        $response = $this->request('POST', '/rest/db', $body, 'application/xml');
        if ($response['status'] !== 200) {
            throw new RuntimeException('Elemental fixture query failed: ' . substr($response['body'], 0, 1600));
        }
        $xml = simplexml_load_string($response['body'], options: LIBXML_NONET);
        if ($xml === false) {
            throw new RuntimeException('Invalid Elemental fixture response.');
        }
        return $xml;
    }
}
