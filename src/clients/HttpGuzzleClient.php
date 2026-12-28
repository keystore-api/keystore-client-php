<?php

namespace keystore\clients;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\RequestOptions;
use keystore\AuthHmac;
use keystore\commands\AbstractRequestParams;
use keystore\contracts\AuthCredentialsInterface;
use keystore\contracts\HttpClientInterface;
use keystore\exceptions\ApiHttpException;
use keystore\exceptions\InvalidDataException;
use Psr\Http\Message\RequestInterface;

/**
 * HTTP клиент на основе Guzzle
 *
 * Class HttpGuzzleClient
 * @package keystore\clients
 */
class HttpGuzzleClient extends Client implements HttpClientInterface
{
    /**
     * @var string
     */
    private $authKey;

    /** @var AuthHmac|null */
    private $hmacAuth;

    /**
     * @param $baseUrl
     * @inheritDoc
     */
    public function __construct($baseUrl, array $config = [])
    {
        $config = array_merge(['verify' => true], $config, [
            'base_uri' => $baseUrl,
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36'
            ],
        ]);
        parent::__construct($config);
    }

    /**
     * @inheritDoc
     */
    public function setAuth(AuthCredentialsInterface $credentials)
    {
        $this->hmacAuth = $credentials instanceof AuthHmac ? $credentials : null;
        $this->authKey = $this->hmacAuth === null ? $credentials->getAuthKey() : null;
    }

    /**
     * @inheritDoc
     */
    public function sendPost($uri, $params = null)
    {
        return $this->sendJson('POST', $uri, [RequestOptions::JSON => $this->prepareParams($params)]);
    }

    /**
     * @inheritDoc
     */
    public function sendGet($uri, $params = null)
    {
        $options = $this->hmacAuth !== null && $params === null
            ? []
            : [RequestOptions::QUERY => $this->prepareParams($params)];

        return $this->sendJson('GET', $uri, $options);
    }

    /**
     * Обработка параметров
     *
     * @param AbstractRequestParams|array|null $params
     * @return array
     */
    private function prepareParams($params = null)
    {
        if ($params instanceof AbstractRequestParams) {
            $params = $params->toArray();
        }
        $params = is_array($params) ? $params : [];

        if ($this->hmacAuth === null) {
            return array_merge($params, ['key' => $this->authKey]);
        }
        unset($params['key']);

        return $params;
    }

    private function sendJson($method, $uri, array $options)
    {
        if ($this->hmacAuth !== null) {
            $handler = $this->getConfig('handler');
            $stack = $handler instanceof HandlerStack ? clone $handler : new HandlerStack($handler);
            // Последний слой получает подготовленный запрос и подписывает каждую отправку отдельно.
            $stack->push(Middleware::mapRequest(function (RequestInterface $request) {
                return $this->signRequest($request);
            }));
            $options['handler'] = $stack;
            $options[RequestOptions::ALLOW_REDIRECTS] = false;
        }

        $httpError = null;
        try {
            $response = $this->request($method, $uri, $options);
        } catch (BadResponseException $exception) {
            if ($this->hmacAuth === null) {
                throw $exception;
            }

            $httpError = $exception;
            $response = $exception->getResponse();
        }

        $status = $response->getStatusCode();
        $reason = $response->getReasonPhrase();
        if ($this->hmacAuth !== null && $status >= 300 && $status < 400) {
            throw new ApiHttpException($reason, 'API returned a redirect. Configure the final API URL.', 0, $status);
        }

        $body = $response->getBody();
        $isSignedValidationError = $this->hmacAuth !== null && $status === 422;
        $preserveHttpStatus = $this->hmacAuth !== null && ($status === 429 || ($status >= 500 && $status < 600));
        if ($httpError === null && !$isSignedValidationError && !$preserveHttpStatus) {
            return json_decode($body->getContents(), true);
        }

        $data = json_decode((string) $body, true);
        if ($body->isSeekable()) {
            $body->rewind();
        }
        if ($preserveHttpStatus) {
            $message = isset($data['data']['message']) && is_string($data['data']['message']) && $data['data']['message'] !== ''
                ? $data['data']['message']
                : ($reason !== '' ? $reason : 'HTTP ' . $status);
            throw new ApiHttpException($reason, $message, 0, $status, $httpError);
        }

        if (!isset($data['success'], $data['data']) || $data['success'] !== false || !is_array($data['data'])) {
            if ($httpError !== null) {
                throw $httpError;
            }

            return $data;
        }

        if ($isSignedValidationError) {
            throw new InvalidDataException($data['data'], 0, $httpError);
        }

        $data['data'] += ['status' => $status, 'message' => $reason];

        return $data;
    }

    private function signRequest(RequestInterface $request)
    {
        $uri = $request->getUri();
        $baseUri = $this->getConfig('base_uri');
        if ($uri->getScheme() !== $baseUri->getScheme() || $uri->getHost() !== $baseUri->getHost()
            || $uri->getPort() !== $baseUri->getPort()) {
            throw new \InvalidArgumentException('HMAC requests must use the configured API origin.');
        }

        $request = $request->withUri(Uri::withoutQueryValue($uri, 'key'));
        $needsNonce = in_array($uri->getPath(), ['/api/v1/order/create', '/api/v1/order/download'], true);
        $nonce = $needsNonce ? bin2hex(random_bytes(16)) : null;

        return $this->hmacAuth->sign($request, time(), $nonce);
    }
}
