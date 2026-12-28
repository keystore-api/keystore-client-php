Keystore API Client
=======================================================

Установка
------------
Для установки версии `1.1.x` выполните команду Composer.

    composer require keystore-api/keystore-client-php "~1.1.0"

Использование
-----

### Аутентификация HMAC

Начиная с версии `1.1.0` клиент поддерживает подписанные запросы с ключом HMAC.

Для выпуска ключа HMAC нужен активный доступ к API. В личном кабинете откройте «Настройки API» (`/customer/settings/api`) и нажмите «Выпустить ключ HMAC». Сохраните идентификатор ключа и секрет. Если ключ уже выпущен, используйте показанный идентификатор и ранее сохранённый секрет. Секрет показывается один раз. Если он потерян, нажмите «Перевыпустить ключ HMAC» и обновите оба значения в интеграции. Прежний ключ HMAC перестаёт работать сразу после перевыпуска.

### Начало работы

Подставьте адрес API по HTTPS и свои реквизиты вместо тестовых значений.

```php
use keystore\KeystoreClientFactory;

$baseUrl = 'https://api.example.test';
$keyId = '0123456789abcdef';
$secret = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
$service = KeystoreClientFactory::create($baseUrl, $keyId, $secret);
```

Чтобы настроить транспорт, создайте его отдельно и передайте в фабрику.

```php
use keystore\AuthHmac;
use keystore\clients\HttpGuzzleClient;

$auth = new AuthHmac($keyId, $secret);
$httpClient = new HttpGuzzleClient($baseUrl);
$service = KeystoreClientFactory::http($httpClient, $auth);
```

Клиент проверяет TLS-сертификат по умолчанию. Если API использует частный центр сертификации, укажите путь к его CA-файлу в опции `verify` при создании `HttpGuzzleClient`.

Для существующих интеграций доступен вызов `KeystoreClientFactory::create($baseUrl, $apiKey)`. Он передаёт `key` в параметрах GET или в JSON-теле POST.

Функция `signedApiRequest()` для прямых запросов приведена на странице `/developer#auth` вашего сайта API. Для неё нужен PHP 7.3 или новее с cURL. Сам PHP-клиент поддерживает PHP 5.6 и новее.

### Список атрибутов

```php
...

$result = $service->attributeList();
```

### Список категорий

```php
...

$result = $service->categoryList();
```

### Список групп

```php
...

$result = $service->groupList();
```

#### С использованием параметров поиска

```php
...

$params = new GroupSearchParams();
$params
    ->setCategoryId(1)
    ->setPerPage(100);

$result = $service->groupList($params);
```

### Список товаров

```php
...

$result = $service->productList();
```

#### С использованием параметров поиска

⚠️ Для большинства сценариев использования, рекомендуем получать только активные товары, используя
метод `setOnlyInStock(true)`.

```php
...

$params = new ProductSearchParams();
$params
    ->setCategoryId(1)
    ->setOnlyInStock(true) // Только товары в наличие
    ->setPage(2) // Установка страницы (пагинация)
    ->setPerPage(100);

$result = $service->productList($params);
```

#### Следующая страница

В обоих примерах замените `7` на ID категории, для которой запрос возвращает хотя бы три товара. Сохраните фильтры и размер страницы. Если `data._links.next.href` отсутствует, для выбранного фильтра второй страницы нет.

```php
use keystore\commands\ProductSearchParams;

$params = (new ProductSearchParams())->setCategoryId(7)->setPerPage(2)->setPage(1);
$first = $service->productList($params);
if ($first->getMeta()->getCurrentPage() < $first->getMeta()->getPageCount()) {
    $second = $service->productList($params->setPage(2));
}
```

Для прямого запроса на PHP 7.3 или новее используйте `signedApiRequest()` из `/developer#auth`. Возьмите путь и параметры из `data._links.next.href` и подпишите новый GET-запрос.

```php
$first = signedApiRequest($baseUrl, $keyId, $secret, 'GET', '/api/v1/product/list', [
    'category_id' => 7,
    'per-page' => 2,
]);
$next = $first['data']['_links']['next']['href'] ?? null;
if ($next !== null) {
    $url = parse_url($next);
    parse_str($url['query'] ?? '', $query);
    $second = signedApiRequest($baseUrl, $keyId, $secret, 'GET', $url['path'], $query);
}
```

#### Пример получения всех товаров
```php
...

$params = new ProductSearchParams();
$params
    ->setOnlyInStock(true)
    ->setOnlyExclusive(true)
    ->setPerPage(500);

$currentPage = 1;
$allItems = [];

do {
    $params->setPage($currentPage);
    $result = $service->productList($params);
    $meta = $result->getMeta();

    // Добавляем продукты с текущей страницы в общий список
    $allItems = array_merge($allItems, $result->getItems());
    $currentPage++;

    // Если это не последний запрос, добавляем задержку в 0.5 секунды перед следующим запросом
    if ($currentPage <= $meta->getPageCount()) {
        usleep(500000);
    }
} while ($currentPage <= $meta->getPageCount());
```

### Просмотр товара

```php
...

$result = $service->productView(1);
```

### Топ-100 товаров

```php
...

$result = $service->productTopList();
```

### Просмотр баланса

```php
...

$result = $service->userBalance();
```

### Создание заказа

Задайте и сохраните уникальный `idempotence_id` при первом запросе, например номер заказа в вашей системе. Если ответ потерялся, повторите вызов с теми же данными заказа и идентификатором, даже если меняете способ вызова. Для новой покупки задайте другой идентификатор. PHP-клиент и `signedApiRequest()` создают свежие подпись и `X-API-Nonce` при каждой отправке.

```php
use keystore\commands\OrderCreateParams;

$order = (new OrderCreateParams(1542, 1))->setIdempotenceId('test-order-42');
$result = $service->orderCreate($order);
```

Та же покупка прямым запросом с функцией из `/developer#auth`.

```php
$order = ['product' => 1542, 'quantity' => 1, 'idempotence_id' => 'test-order-42'];
$result = signedApiRequest($baseUrl, $keyId, $secret, 'POST', '/api/v1/order/create', [], $order, true);
```

### Получение статуса заказа

```php
...

$result = $service->orderStatus(1);
```

**Возможные статусы заказа:**

| Статус     | Описание                                    |
|------------|---------------------------------------------|
| unpaid     | Заказ создан, но не оплачен                 |
| in_process | Заказ в процессе обработки                  |
| completed  | Заказ завершен                              |
| canceled   | Заказ отменен                               |
| error      | Произошла ошибка во время выполнения заказа |
| refund     | По заказу совершен возврат средств          |

### Просмотр заказа

```php
...

$result = $service->orderDownload(1);
```

### Создание и получение информации по заказу

Если ID заказа уже известен, повторите только `$service->orderDownload($id)`.
Если `awaitOrderCreate()` завершился ошибкой до получения ID, повторите вызов с исходным `idempotence_id`.

```php
...

$params = (new OrderCreateParams(1542, 1))->setIdempotenceId('test-order-42');

// Создание заказа и получение информации о нем
// В ответ возвращается один из объектов:
// OrderCreatedInterface - если заказ создан, но не обработан (имеет статус PENDING)
// OrderDetailInterface - если заказ создан и обработан (имеет статус OK)
$result = $service->awaitOrderCreate($params);
```

Данные ответа
-----

| Модель                                    | Экземпляр класса                                                  | 
|-------------------------------------------|-------------------------------------------------------------------|
| Список категорий                          | CategoryListInterface                                             |
| Список групп                              | GroupListInterface                                                |
| Список товаров                            | ProductListInterface                                              |
| Просмотр товара                           | ProductDetailInterface                                            |
| Топ-100 товаров                           | ProductListInterface                                              |
| Просмотр баланса                          | UserBalanceInterface                                              |
| Создание заказа                           | OrderCreatedInterface                                             |
| Статус заказа                             | OrderStatusInterface                                              |
| Просмотр заказа                           | OrderDetailInterface                                              |
| Создание и получение информации по заказу | OrderDetailInterface OrderCreatedInterface OrderDownloadInterface |

Обработка ошибок
-----

### Исключения

| Модель                    | Экземпляр класса           | 
|---------------------------|----------------------------|
| Интерфейс всех исключений | KeystoreExceptionInterface |
| Ошибка передаваемых данных | InvalidDataException       |
| Ошибка авторизации        | UnauthorizedException      |
| Ошибка запроса            | BadRequestException        |
| Ресурс не найден   | NotFoundException        |
| Перенаправление, HTTP 429 или 5xx в режиме HMAC | ApiHttpException |

У `ApiHttpException` метод `getStatus()` возвращает исходный HTTP-статус, а `getMessage()` — сообщение ошибки.
При `429` или `503` повторите исходную операцию позже с теми же параметрами. При создании заказа сохраните прежний `idempotence_id`.
При перенаправлении на другой хост, схему или порт обновите адрес API в настройках клиента. Если сервер перенаправляет на другой путь, попросите администратора API настроить прямой доступ к маршруту.

HTTP клиент
-----

### Использование своего HTTP клиента

По умолчанию запросы отправляет и подписывает `HttpGuzzleClient`. Фабрика только передаёт реквизиты в транспорт. Собственный HTTP-клиент должен сам поддерживать `AuthHmac` и подписывать подготовленные запросы. Транспорт, который передаёт `getAuthKey()` как параметр `key`, работает с прежним ключом API через `AuthApiKey`.

```php
// Создание своего HTTP клиента
class MyHTTPClient implements HttpClientInterface
{
    ...
}
$httpClient = new MyHTTPClient();
// Создание сервиса
$service = KeystoreClientFactory::http($httpClient, $auth);
```

### Использование своего провайдера данных

По умолчанию запросы отправляются через HTTP. Для подключения своего провайдера:

```php
// Создание своего провайдера
class MyProvider implements ApiProviderInterface
{
    ...
}

$provider = new MyProvider();
// Создание сервиса
$service = new KeystoreClient($provider);
```
