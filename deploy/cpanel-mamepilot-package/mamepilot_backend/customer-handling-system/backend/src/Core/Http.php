<?php
declare(strict_types=1);

/** Tiny cURL JSON helper (no external deps). */
final class Http
{
    /** Execute independent JSON POSTs concurrently; failures remain isolated by key. */
    public static function postJsonConcurrent(array $requests): array
    {
        if (!function_exists('curl_multi_init')) {
            $results = [];
            foreach ($requests as $key => $request) {
                try { $results[$key] = ['data' => self::postJson($request['url'], $request['body'], $request['headers'] ?? [], (int) ($request['timeout'] ?? 45))]; }
                catch (Throwable $e) { $results[$key] = ['error' => $e->getMessage()]; }
            }
            return $results;
        }
        $multi = curl_multi_init();
        $handles = [];
        foreach ($requests as $key => $request) {
            $handle = curl_init((string) $request['url']);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_TIMEOUT => (int) ($request['timeout'] ?? 45),
                CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], (array) ($request['headers'] ?? [])),
                CURLOPT_POSTFIELDS => json_encode($request['body'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $handles[(string) $key] = $handle;
            curl_multi_add_handle($multi, $handle);
        }
        do {
            $status = curl_multi_exec($multi, $active);
            if ($active && $status === CURLM_OK) curl_multi_select($multi, 1.0);
        } while ($active && $status === CURLM_OK);
        $results = [];
        foreach ($handles as $key => $handle) {
            $raw = curl_multi_getcontent($handle);
            $error = curl_error($handle);
            $httpStatus = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            if ($raw === false || $error !== '') $results[$key] = ['error' => 'HTTP request failed: ' . $error];
            else {
                $data = json_decode((string) $raw, true);
                if (!is_array($data)) $results[$key] = ['error' => "HTTP {$httpStatus}: invalid JSON response"];
                elseif ($httpStatus >= 400) $results[$key] = ['error' => (string) ($data['error']['message'] ?? $data['message'] ?? "HTTP {$httpStatus}")];
                else $results[$key] = ['data' => $data];
            }
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        curl_multi_close($multi);
        return $results;
    }

    public static function postJson(string $url, array $body, array $headers = [], int $timeout = 45): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false) throw new RuntimeException("HTTP request failed: $err");
        $data = json_decode((string) $res, true);
        if (!is_array($data)) throw new RuntimeException("HTTP $status: invalid JSON response");
        if ($status >= 400) {
            $msg = $data['error']['message'] ?? $data['message'] ?? ("HTTP $status");
            throw new RuntimeException((string) $msg);
        }
        return $data;
    }

    public static function getJson(string $url, array $headers = [], int $timeout = 30): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res === false) throw new RuntimeException("HTTP request failed: $err");
        $data = json_decode((string) $res, true);
        if (!is_array($data)) throw new RuntimeException("HTTP $status: invalid JSON response");
        if ($status >= 400) throw new RuntimeException("HTTP $status error");
        return $data;
    }
}
