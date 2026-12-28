<?php

namespace keystore;

use keystore\contracts\AuthCredentialsInterface;
use Psr\Http\Message\RequestInterface;

/** Подписывает сформированные HTTP-запросы к API v1. */
final class AuthHmac implements AuthCredentialsInterface
{
    /** @var string Публичный идентификатор ключа. */
    private $keyId;

    /** @var string Секрет подписи в том виде, в котором его выдал API. */
    private $secret;

    /**
     * @param string $keyId
     * @param string $secret
     */
    public function __construct($keyId, $secret)
    {
        $this->keyId = $keyId;
        $this->secret = $secret;
    }

    /** @return string Публичный идентификатор ключа. */
    public function getAuthKey()
    {
        return $this->keyId;
    }

    /**
     * @param RequestInterface $request Запрос после подстановки URL и сериализации тела.
     * @param int $timestamp Unix-время в секундах.
     * @param string|null $nonce Одноразовое значение для операции, которая его требует.
     * @return RequestInterface
     */
    public function sign(RequestInterface $request, $timestamp, $nonce = null)
    {
        parse_str($request->getUri()->getQuery(), $query);
        $body = $request->getBody();
        if (!$body->isSeekable()) {
            throw new \InvalidArgumentException('HMAC signing requires a seekable request body.');
        }

        $body->rewind();
        $bodyHash = hash('sha256', $body->getContents());
        $body->rewind();
        $contentType = explode(';', $request->getHeaderLine('Content-Type'), 2)[0];
        $fields = [
            strtoupper($request->getMethod()),
            $request->getUri()->getPath(),
            http_build_query($this->sortQuery($query), '', '&', PHP_QUERY_RFC3986),
            $bodyHash,
            $contentType,
            (string) $timestamp,
        ];

        if ($nonce !== null) {
            $fields[] = $nonce;
            $request = $request->withHeader('X-API-Nonce', $nonce);
        } else {
            $request = $request->withoutHeader('X-API-Nonce');
        }

        $signature = base64_encode(hash_hmac('sha256', implode("\n", $fields), $this->secret, true));

        return $request
            ->withHeader('X-API-Key', $this->keyId)
            ->withHeader('X-API-Timestamp', (string) $timestamp)
            ->withHeader('X-API-Signature', $signature);
    }

    /**
     * Сортирует ключи на каждом уровне по строковому представлению, как на сервере.
     *
     * @param array $query
     * @return array
     */
    private function sortQuery(array $query)
    {
        ksort($query, SORT_STRING);
        foreach ($query as $key => $value) {
            if (is_array($value)) {
                $query[$key] = $this->sortQuery($value);
            }
        }

        return $query;
    }
}
