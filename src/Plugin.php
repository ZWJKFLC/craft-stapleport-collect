<?php

declare(strict_types=1);

namespace Stapleport\Collect;

use craft\commerce\services\Gateways;
use craft\events\RegisterComponentTypesEvent;
use yii\base\Event;

final class Plugin extends \craft\base\Plugin
{
    public function init(): void
    {
        parent::init();
        Event::on(Gateways::class, Gateways::EVENT_REGISTER_GATEWAY_TYPES,
            static function (RegisterComponentTypesEvent $event): void {
                $event->types[] = Gateway::class;
            }
        );
    }
}
