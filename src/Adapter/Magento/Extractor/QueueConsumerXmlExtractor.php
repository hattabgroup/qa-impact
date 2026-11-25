<?php

declare(strict_types=1);

namespace QaImpact\Adapter\Magento\Extractor;

use QaImpact\Index\Extraction\ConfigFact;

/**
 * queue_consumer.xml: `<consumer name queue handler consumerInstance>`.
 */
final class QueueConsumerXmlExtractor extends XmlConfigExtractor
{
    protected function fileName(): string
    {
        return 'queue_consumer.xml';
    }

    protected function kind(): string
    {
        return 'queue-consumer';
    }

    protected function version(): string
    {
        return '1';
    }

    protected function areaScoped(): bool
    {
        return false;
    }

    protected function read(\DOMElement $root, string $area): array
    {
        $facts = [];
        foreach (self::children($root, 'consumer') as $consumer) {
            $name = self::attribute($consumer, 'name');
            if ('' === $name) {
                continue;
            }
            $data = array_filter([
                'queue' => self::attribute($consumer, 'queue'),
                'consumerInstance' => self::className($consumer->getAttribute('consumerInstance')),
                'connection' => self::attribute($consumer, 'connection'),
            ], static fn(string $v): bool => '' !== $v);
            $facts[] = new ConfigFact('consumer', $area, $name, '', self::className($consumer->getAttribute('handler')), $data, self::line($consumer));
        }

        return $facts;
    }
}
