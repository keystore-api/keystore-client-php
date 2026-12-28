<?php


use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use keystore\AuthApiKey;
use keystore\AuthHmac;
use keystore\clients\HttpGuzzleClient;
use keystore\commands\OrderCreateParams;
use keystore\contracts\HttpClientInterface;
use keystore\contracts\OrderCreatedInterface;
use keystore\contracts\OrderDetailInterface;
use keystore\contracts\OrderStatusInterface;
use keystore\exceptions\ApiHttpException;
use keystore\exceptions\InvalidDataException;
use keystore\KeystoreClientFactory;
use PHPUnit\Framework\TestCase;

/**
 * Заказ
 *
 * Class OrderTest
 */
class OrderTest extends TestCase
{
    /**
     * @return void
     */
    public function testCreateSuccess()
    {
        $json = '{
          "success": true,
          "data":     {
              "status": "ok",
              "id" : 1458,
              "link" : "http://mock/storage/f2024b14e467833028fc1d198637c015f457de113a45e7e9c867a46c59ad1cfe.txt"
            }
        }';
        $mockClient = $this
            ->getMockBuilder(HttpClientInterface::class)
            ->getMock();
        $mockClient
            ->method('sendGet')
            ->willReturn(json_decode($json, true));

        $params = new OrderCreateParams(1, 5);
        $service = KeystoreClientFactory::http($mockClient, new AuthApiKey(""));
        $result = $service->orderCreate($params);

        $this->assertInstanceOf(OrderCreatedInterface::class, $result);
        $this->assertEquals(1458, $result->getId());
        $this->assertEquals("ok", $result->getStatus());
        $this->assertFalse($result->isIdempotence());
    }

    public function testSerializesZeroIdempotenceId()
    {
        $params = new OrderCreateParams(1, 5);
        $params->setIdempotenceId('0');

        $this->assertSame('0', $params->toArray()['idempotence_id']);
    }

    /** @dataProvider temporaryHttpErrorProvider */
    public function testSignedOrderPreservesTemporaryHttpError($status, $body, $expectedMessage, $httpErrors)
    {
        $responses = new MockHandler([new Response($status, [], $body)]);
        $transport = new HttpGuzzleClient('https://api.example.test', [
            'handler' => HandlerStack::create($responses),
            'http_errors' => $httpErrors,
        ]);
        $client = KeystoreClientFactory::http($transport, new AuthHmac('example-key', 'example-secret'));

        try {
            $client->orderCreate(new OrderCreateParams(1, 5));
            $this->fail('Expected an API HTTP exception.');
        } catch (ApiHttpException $exception) {
            $this->assertSame($status, $exception->getStatus());
            $this->assertSame($expectedMessage, $exception->getMessage());
        }
    }

    public static function temporaryHttpErrorProvider()
    {
        return [
            'busy order' => [429, '{"success":false,"data":{"message":"Retry with the same order ID"}}', 'Retry with the same order ID', true],
            'temporary outage' => [503, '{"success":false,"data":{"message":"Try again later"}}', 'Try again later', false],
            'empty response' => [503, '', 'Service Unavailable', true],
        ];
    }

    /** @dataProvider httpErrorsProvider */
    public function testSignedOrderPreservesValidationErrors($httpErrors)
    {
        $errors = [['field' => 'quantity', 'message' => 'Enter a positive quantity.']];
        $response = new Response(422, [], json_encode(['success' => false, 'data' => $errors]));
        $transport = new HttpGuzzleClient('https://api.example.test', [
            'handler' => HandlerStack::create(new MockHandler([$response])),
            'http_errors' => $httpErrors,
        ]);
        $client = KeystoreClientFactory::http($transport, new AuthHmac('example-key', 'example-secret'));

        try {
            $client->orderCreate(new OrderCreateParams(1, 5));
            $this->fail('Expected a validation exception.');
        } catch (InvalidDataException $exception) {
            $this->assertSame(422, $exception->getStatus());
            $this->assertSame($errors, $exception->getErrors());
        }
    }

    /** @dataProvider httpErrorsProvider */
    public function testSignedDownloadPreservesServerError($httpErrors)
    {
        $response = new Response(500, [], '{"success":false,"data":{"message":"Server error"}}');
        $transport = new HttpGuzzleClient('https://api.example.test', [
            'handler' => HandlerStack::create(new MockHandler([$response])),
            'http_errors' => $httpErrors,
        ]);
        $client = KeystoreClientFactory::http($transport, new AuthHmac('example-key', 'example-secret'));

        try {
            $client->orderDownload(1);
            $this->fail('Expected an API HTTP exception.');
        } catch (ApiHttpException $exception) {
            $this->assertSame(500, $exception->getStatus());
            $this->assertSame('Server error', $exception->getMessage());
        }
    }

    public static function httpErrorsProvider()
    {
        return ['enabled' => [true], 'disabled' => [false]];
    }

    public function testSignedOrderReportsRedirectWithoutFollowingIt()
    {
        $responses = new MockHandler([
            new Response(307, ['Location' => 'https://api.example.test/another-url']),
            new Response(200, [], '{"success":true,"data":{"id":1,"status":"ok"}}'),
        ]);
        $transport = new HttpGuzzleClient('https://api.example.test', ['handler' => HandlerStack::create($responses)]);
        $client = KeystoreClientFactory::http($transport, new AuthHmac('example-key', 'example-secret'));

        try {
            $client->orderCreate(new OrderCreateParams(1, 5));
            $this->fail('Expected an API HTTP exception.');
        } catch (ApiHttpException $exception) {
            $this->assertSame(307, $exception->getStatus());
            $this->assertSame('API returned a redirect. Configure the final API URL.', $exception->getMessage());
            $this->assertCount(1, $responses);
        }
    }

    public function testLegacyRequestStillFollowsRedirect()
    {
        $responses = new MockHandler([
            new Response(307, ['Location' => 'https://api.example.test/another-url']),
            new Response(200, [], '{"success":true}'),
        ]);
        $transport = new HttpGuzzleClient('https://api.example.test', ['handler' => HandlerStack::create($responses)]);
        $transport->setAuth(new AuthApiKey('example-key'));

        $this->assertSame(['success' => true], $transport->sendGet('/api/v1/user/balance'));
        $this->assertCount(0, $responses);
    }

    public function testSignedOrderUsesFreshNonceOnEachSend()
    {
        $created = '{"success":true,"data":{"id":1,"status":"ok"}}';
        $responses = new MockHandler([
            new Response(200, [], $created),
            new Response(200, [], $created),
            new Response(200, [], '{"success":true,"data":{"link":"https://api.example.test/file"}}'),
        ]);
        $history = [];
        $recordRequest = Middleware::history($history);
        $stack = HandlerStack::create($recordRequest($responses));
        $transport = new HttpGuzzleClient('https://api.example.test', ['handler' => $stack]);
        $client = KeystoreClientFactory::http($transport, new AuthHmac('example-key', 'example-secret'));

        $params = (new OrderCreateParams(1, 5))->setIdempotenceId('0');
        $client->orderCreate($params);
        $client->orderCreate($params);
        $client->orderDownload(1);

        $nonces = [];
        foreach ($history as $entry) {
            $nonce = $entry['request']->getHeaderLine('X-API-Nonce');
            $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/D', $nonce));
            $nonces[] = $nonce;
        }
        $this->assertCount(3, array_unique($nonces));
        $this->assertSame($history[0]['request']->getUri()->getQuery(), $history[1]['request']->getUri()->getQuery());
        parse_str($history[1]['request']->getUri()->getQuery(), $query);
        $this->assertSame('0', $query['idempotence_id']);
    }

    public function testCreateWithIdempotence()
    {
        $json = '{
          "success": true,
          "data":     {
              "status": "ok",
              "id" : 1458,
              "link" : "http://mock/storage/f2024b14e467833028fc1d198637c015f457de113a45e7e9c867a46c59ad1cfe.txt",
              "idempotence": true
            }
        }';
        $mockClient = $this
            ->getMockBuilder(HttpClientInterface::class)
            ->getMock();
        $mockClient
            ->method('sendGet')
            ->willReturn(json_decode($json, true));

        $params = new OrderCreateParams(1, 5);
        $params->setIdempotenceId('test');
        $service = KeystoreClientFactory::http($mockClient, new AuthApiKey(""));
        $result = $service->orderCreate($params);

        $this->assertInstanceOf(OrderCreatedInterface::class, $result);
        $this->assertEquals(1458, $result->getId());
        $this->assertEquals("ok", $result->getStatus());
        $this->assertTrue($result->isIdempotence());
    }

    /**
     * @return void
     */
    public function testViewSuccess()
    {
        $json = '{
          "success": true,
          "data": {
              "link": "http://mock/storage/f2024b14e467833028fc1d198637c015f457de113a45e7e9c867a46c59ad1cfe.txt"
            }
        }';
        $mockClient = $this
            ->getMockBuilder(HttpClientInterface::class)
            ->getMock();
        $mockClient
            ->method('sendGet')
            ->willReturn(json_decode($json, true));

        $service = KeystoreClientFactory::http($mockClient, new AuthApiKey(""));
        $result = $service->orderDownload(1458);

        $this->assertInstanceOf(OrderDetailInterface::class, $result);
        $this->assertEquals('http://mock/storage/f2024b14e467833028fc1d198637c015f457de113a45e7e9c867a46c59ad1cfe.txt', $result->getLink());
    }

    /**
     * @return void
     */
    public function testStatusSuccess()
    {
        $json = '{
            "success": true,
            "data": {
                "status": "completed"
            }
        }';
        $mockClient = $this
            ->getMockBuilder(HttpClientInterface::class)
            ->getMock();
        $mockClient
            ->method('sendGet')
            ->willReturn(json_decode($json, true));

        $service = KeystoreClientFactory::http($mockClient, new AuthApiKey(""));
        $result = $service->orderStatus(1458);

        $this->assertInstanceOf(OrderStatusInterface::class, $result);
        $this->assertEquals(OrderStatusInterface::STATUS_COMPLETED, $result->getStatus());
    }
}
