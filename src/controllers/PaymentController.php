<?php

declare(strict_types=1);

namespace Stapleport\Collect\controllers;

use craft\web\Controller;
use craft\web\Response;
use Stapleport\Collect\Gateway;
use Throwable;

final class PaymentController extends Controller
{
    protected array|bool|int $allowAnonymous = ['notify', 'back'];

    public function actionNotify(): Response
    {
        try {
            if ($this->request->getIsGet() && $this->request->getIsSecureConnection()
                && Gateway::notify($_SERVER['QUERY_STRING'] ?? '')) {
                return $this->asRaw('success');
            }
        } catch (Throwable) {
        }
        return $this->asRaw('fail')->setStatusCode(409);
    }

    public function actionBack(): Response
    {
        return $this->asRaw('Check your order with the store. Payment confirmation is sent separately. Please do not pay twice.');
    }
}
