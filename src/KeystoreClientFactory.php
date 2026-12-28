<?php

namespace keystore;

use keystore\clients\HttpGuzzleClient;
use keystore\contracts\AuthCredentialsInterface;
use keystore\contracts\HttpClientInterface;
use keystore\providers\HttpApiProvider;

/**
 * Создание клиента
 *
 * Class KeystoreClientFactory
 * @package \keystore
 */
class KeystoreClientFactory
{
    /**
     * KeyStoreClientFactory constructor.
     */
    private function __construct()
    {
    }

    /**
     * Упрощенное создание клиента на основе HTTP поставщика данных
     *
     * @param string $baseUrl
     * @param string $key Старый API-ключ или публичный идентификатор ключа HMAC.
     * @param string|null $secret Секрет HMAC для публичного идентификатора.
     * @return KeystoreClient
     */
    public static function create($baseUrl, $key, $secret = null)
    {
        $auth = $secret === null ? new AuthApiKey($key) : new AuthHmac($key, $secret);
        $client = new HttpGuzzleClient($baseUrl);

        return self::http($client, $auth);
    }

    /**
     * Создание клиента на основе HTTP поставщика данных
     *
     * @param HttpClientInterface $httpClient
     * @param AuthCredentialsInterface $auth
     * @return KeystoreClient
     */
    public static function http(
        HttpClientInterface      $httpClient,
        AuthCredentialsInterface $auth
    )
    {
        $provider = new HttpApiProvider($httpClient, $auth);

        return new KeystoreClient($provider);
    }
}
