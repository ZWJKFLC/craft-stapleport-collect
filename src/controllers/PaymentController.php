<?php

declare(strict_types=1);

namespace Stapleport\Collect\controllers;

use craft\web\Controller;
use craft\web\Response;
use Stapleport\Collect\Gateway;
use Throwable;

final class PaymentController extends Controller
{
    protected array|bool|int $allowAnonymous = ['notify', 'back', 'checkout'];

    public function beforeAction($action): bool
    {
        if ($action->id === 'checkout') {
            $this->enableCsrfValidation = false;
        }
        return parent::beforeAction($action);
    }

    public function actionCheckout(): Response
    {
        $this->response->getHeaders()->set('Content-Type', 'text/plain; charset=UTF-8');
        $this->response->getHeaders()->set('Cache-Control', 'private, no-store');
        try {
            if ($this->request->getIsPost() && $this->request->getIsSecureConnection()
                && $this->request->getHeaders()->get('X-Collect-Checkout') === '1') {
                return $this->asRaw(Gateway::payable($this->request->getRawBody()) ? 'payable' : 'blocked');
            }
        } catch (Throwable) {
        }
        return $this->asRaw('unavailable')->setStatusCode(503);
    }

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
