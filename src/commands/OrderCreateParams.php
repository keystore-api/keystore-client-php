<?php

namespace keystore\commands;

use keystore\helpers\Assert;

/**
 * Параметры создания товара
 *
 * Class OrderCreateParams
 * @package keystore\commands
 */
class OrderCreateParams extends AbstractRequestParams
{
    /**
     * @var int
     */
    protected $product;

    /**
     * @var int
     */
    protected $quantity;

    /**
     * @var string|null
     */
    protected $promoCode;

    /**
     * @var bool
     */
    protected $sendEmailCopy;

    /**
     * Уникальный идентификатор запроса, обычно номер заказа в вашей системе.
     * Если задан и вы уже создавали ранее заказ с таким идентификатором,
     * то новый заказ не будет создан, а вернется информация о существующем заказе.
     * @var string|null
     */
    protected $idempotenceId;

    /**
     * @param int $productId
     * @param int $quantity
     */
    public function __construct($productId, $quantity)
    {
        Assert::integer("Product ID", $productId);
        Assert::integer("Quantity", $productId);

        $this->product = $productId;
        $this->quantity = $quantity;
    }

    /**
     * Сохраняет допустимый идентификатор «0», который удаляет общий фильтр пустых значений.
     * @return array
     */
    public function toArray()
    {
        $params = parent::toArray();
        if ($this->idempotenceId === '0') {
            $params['idempotence_id'] = $this->idempotenceId;
        }

        return $params;
    }

    /**
     * @param string|null $promoCode
     * @return OrderCreateParams
     */
    public function setPromoCode($promoCode)
    {
        if ($promoCode !== null) {
            Assert::string("Promo Code", $promoCode);
        }
        $this->promoCode = $promoCode;

        return $this;
    }

    /**
     * @param bool|int $sendEmailCopy
     * @return OrderCreateParams
     */
    public function setSendEmailCopy($sendEmailCopy)
    {
        Assert::unStrictBoolean("Send Email Copy", $sendEmailCopy);
        $this->sendEmailCopy = (bool)$sendEmailCopy;

        return $this;
    }

    /**
     * @param string|null $idempotenceId
     * @return OrderCreateParams
     */
    public function setIdempotenceId($idempotenceId)
    {
        if ($idempotenceId !== null) {
            Assert::string("Idempotence ID", $idempotenceId);
        }
        $this->idempotenceId = $idempotenceId;
        return $this;
    }
}
